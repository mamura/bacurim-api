<?php

namespace Tests\Feature;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\UseCases\ManageFutureCommitments;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class FutureCommitmentsTest extends FinancialTestCase
{
    use FinancialRecords,LifecycleFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(FinancialClock::class, new class implements FinancialClock
        {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-09T12:00:00Z');
            }
        });
    }

    private function postFuture(string $url, array $p, ?string $key = null): TestResponse
    {
        return $this->browserRequest('POST', $url, $p, ['HTTP_IDEMPOTENCY_KEY' => $key ?? (string) Str::uuid()]);
    }

    public function test_exact_installments_retain_one_economic_event_and_retry_identity(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx, amount: '1000');
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/economic-events/{$e->event->identity->publicId}/installment-schedule";
        $key = (string) Str::uuid();
        $p = ['version' => 1, 'count' => 3, 'first_due_date' => '2027-01-31'];
        $r = $this->postFuture($url, $p, $key)->assertCreated()->assertJsonPath('data.parts.0.expected_amount', '333.33')->assertJsonPath('data.parts.1.due_date', '2027-02-28')->assertJsonPath('data.parts.2.expected_amount', '333.34')->assertJsonPath('data.parts.2.due_date', '2027-03-31')->json();
        $this->assertEquals($r, $this->postFuture($url, $p, $key)->assertCreated()->json());
        $this->assertDatabaseCount('economic_events', 1);
        $this->assertDatabaseCount('financial_commitments', 3);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_custom_distribution_and_invalid_total_roll_back(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/economic-events/{$e->event->identity->publicId}/installment-schedule";
        $this->postFuture($url, ['version' => 1, 'parts' => [['amount' => '40', 'due_date' => '2027-01-01'], ['amount' => '59.99', 'due_date' => '2027-02-10']]])->assertUnprocessable();
        $this->assertDatabaseCount('financial_installment_schedules', 0);
        $this->assertSame('100.00', DB::table('financial_commitments')->value('expected_amount'));
        $this->postFuture($url, ['version' => 1, 'parts' => [['amount' => '40', 'due_date' => '2027-01-01'], ['amount' => '60', 'due_date' => '2027-02-10']]])->assertCreated();
    }

    public function test_realized_installment_cannot_change_and_batch_changes_are_atomic(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $s = app(ManageFutureCommitments::class)->schedule($ctx, $e->event->identity->publicId, 1, [], (string) Str::uuid(), 2, '2027-01-01');
        $a = $this->cashAccount($ctx);
        $this->persistRealization($ctx, $s['parts'][1]['commitment_public_id'], $a->identity->publicId, '10');
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/installment-schedules/{$s['public_id']}/changes";
        $this->postFuture($url, ['reason' => 'Reschedule', 'parts' => [['commitment_public_id' => $s['parts'][0]['commitment_public_id'], 'version' => 2, 'valid_amount' => '60'], ['commitment_public_id' => $s['parts'][1]['commitment_public_id'], 'version' => 2, 'valid_amount' => '40']]])->assertConflict();
        $this->assertNull(DB::table('financial_commitments')->where('public_id', $s['parts'][0]['commitment_public_id'])->value('valid_amount'));
        $this->assertSame('10.00', DB::table('financial_realizations')->value('amount'));
    }

    private function template($e): array
    {
        return ['description' => 'Monthly fee', 'nature' => 'income', 'amount' => '25', 'category_public_id' => $e->event->category->identity->publicId, 'due_days' => 10];
    }

    public function test_recurrence_horizon_extension_is_repeatable_and_termination_keeps_history(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/recurrences";
        $key = (string) Str::uuid();
        $p = ['template' => $this->template($e), 'starts_on' => '2026-12-31', 'frequency' => 'monthly', 'interval' => 1];
        $r = $this->postFuture($base, $p, $key)->assertCreated()->assertJsonCount(12, 'data.occurrences')->json('data');
        $this->assertEquals($r, $this->postFuture($base, $p, $key)->assertCreated()->json('data'));
        $this->postFuture("$base/{$r['public_id']}/generation", [])->assertOk()->assertJsonPath('data.generated', 0);
        $this->postFuture("$base/{$r['public_id']}/termination", ['version' => 1])->assertOk()->assertJsonPath('data.status', 'terminated');
        $this->postFuture("$base/{$r['public_id']}/generation", [])->assertOk()->assertJsonPath('data.generated', 0);
        $this->assertDatabaseCount('economic_events', 13);
        $this->assertDatabaseCount('financial_recurrence_occurrences', 12);
    }

    public function test_future_changes_preserve_prior_and_realized_occurrences_and_reject_unsafe_rewrite(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $future = app(ManageFutureCommitments::class);
        $r = $future->createRecurrence($ctx, ['template' => $this->template($e), 'starts_on' => '2026-12-15', 'frequency' => 'monthly', 'interval' => 1], (string) Str::uuid());
        $a = $this->cashAccount($ctx);
        $c = DB::table('financial_commitments')->where('event_public_id', $r['occurrences'][0]['event_public_id'])->value('public_id');
        $this->persistRealization($ctx, $c, $a->identity->publicId, '25');
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/recurrences/{$r['public_id']}/changes";
        $t = [...$this->template($e), 'amount' => '30'];
        $this->postFuture($url, ['version' => 1, 'from_date' => '2026-12-01', 'reason' => 'Invalid history', 'template' => $t])->assertConflict();
        $this->postFuture($url, ['version' => 1, 'from_date' => '2027-01-01', 'reason' => 'New rate', 'template' => $t])->assertOk()->assertJsonPath('data.version', 2);
        $this->assertSame('25.00', DB::table('economic_events')->where('public_id', $r['occurrences'][0]['event_public_id'])->value('amount'));
        $this->assertSame('30.00', DB::table('economic_events')->where('public_id', $r['occurrences'][1]['event_public_id'])->value('amount'));
    }

    public function test_foreign_schedule_and_category_and_viewer_write_are_denied(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        [,, $other] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $foreign = $this->economicRecord($other);
        $s = app(ManageFutureCommitments::class)->schedule($other, $foreign->event->identity->publicId, 1, [], (string) Str::uuid(), 2, '2027-01-01');
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}";
        $this->browserRequest('GET', "$base/installment-schedules/{$s['public_id']}")->assertNotFound();
        $this->postFuture("$base/recurrences", ['template' => $this->template($foreign), 'starts_on' => '2026-12-15', 'frequency' => 'monthly', 'interval' => 1])->assertNotFound();
        DB::table('organization_memberships')->where('public_id', $ctx->membershipPublicId)->update(['role' => 'viewer']);
        $this->postFuture("$base/economic-events/{$e->event->identity->publicId}/installment-schedule", ['version' => 1, 'count' => 2, 'first_due_date' => '2027-01-01'])->assertForbidden();
    }
}
