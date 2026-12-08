<?php

namespace Tests\Feature;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\UseCases\ManageFinancialLifecycle;
use App\Modules\Financial\Infrastructure\Persistence\FinancialPersistenceFailure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class FinancialCorrectionsTest extends FinancialTestCase
{
    use FinancialRecords,LifecycleFixtures;

    private function postOperation(string $url, array $body, ?string $key = null): TestResponse
    {
        return $this->browserRequest('POST', $url, $body, ['HTTP_IDEMPOTENCY_KEY' => $key ?? (string) Str::uuid()]);
    }

    public function test_adjustment_preserves_original_economic_value_and_recognized_cash(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $c = $e->commitments[0];
        $this->persistRealization($ctx, $c->identity->publicId, $a->identity->publicId, '40');
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/financial-commitments/{$c->identity->publicId}/adjustments";
        $this->postOperation($url, ['version' => 2, 'valid_amount' => '39.99', 'reason' => 'Invalid discount'])->assertConflict()->assertJsonPath('code', 'financial.realized_floor');
        $key = (string) Str::uuid();
        $p = ['version' => 2, 'valid_amount' => '80', 'due_date' => '2026-03-15', 'reason' => 'Explicit discount'];
        $r = $this->postOperation($url, $p, $key)->assertOk()->assertJsonPath('data.expected_amount', '100.00')->assertJsonPath('data.valid_amount', '80.00')->assertJsonPath('data.realized_amount', '40.00')->assertJsonPath('data.pending_amount', '40.00')->json();
        $this->assertEquals($r, $this->postOperation($url, $p, $key)->assertOk()->json());
        $this->assertSame('100.00', DB::table('economic_events')->value('amount'));
        $this->assertSame('40.00', DB::table('financial_realizations')->value('amount'));
        $this->assertDatabaseCount('financial_movements', 1);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $history = $this->browserRequest('GET', str_replace('/adjustments', '/history', $url))->assertOk()->json('data');
        $this->assertSame('Explicit discount', end($history)['after']['reason']);
        $this->assertArrayNotHasKey('organization_id', end($history)['after']);
    }

    public function test_partial_cancellation_preserves_cash_and_blocks_new_realization(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $c = $e->commitments[0];
        $this->persistRealization($ctx, $c->identity->publicId, $a->identity->publicId, '40');
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/financial-commitments/{$c->identity->publicId}";
        $this->postOperation("$base/cancellation", ['version' => 2, 'reason' => 'Cancel remainder'])->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.realized_amount', '40.00')->assertJsonPath('data.pending_amount', '0.00');
        $this->browserRequest('GET', $base)->assertOk()->assertJsonPath('data.temporal_status', null);
        $this->postOperation("$base/receipts", ['account_public_id' => $a->identity->publicId, 'amount' => '1', 'effective_date' => '2026-02-15', 'version' => 3])->assertConflict()->assertJsonPath('code', 'financial.commitment_cancelled');
        $this->assertDatabaseCount('financial_movements', 1);
    }

    public function test_reversal_is_compensating_immutable_and_once_only(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $r = $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $a->identity->publicId, '40');
        $original = (array) DB::table('financial_movements')->first();
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/financial-movements/{$r['movement_public_id']}/reversal";
        $key = (string) Str::uuid();
        $p = ['effective_date' => '2026-03-01', 'reason' => 'Wrong receipt'];
        $result = $this->postOperation($url, $p, $key)->assertCreated()->assertJsonPath('data.direction', 'out')->assertJsonPath('data.commitment.realized_amount', '0.00')->assertJsonPath('data.commitment.pending_amount', '100.00')->json();
        $this->assertEquals($result, $this->postOperation($url, $p, $key)->assertCreated()->json());
        $this->postOperation($url, $p)->assertConflict()->assertJsonPath('code', 'financial.already_reversed');
        $this->assertEquals($original, (array) DB::table('financial_movements')->where('public_id', $r['movement_public_id'])->first());
        $this->assertDatabaseCount('financial_movements', 2);
        $this->browserRequest('GET', "/api/v1/organizations/{$o->public_id}/financial-realizations/{$r['public_id']}")->assertOk()->assertJsonPath('data.reversed', true);
        $this->assertNotNull(DB::table('economic_events')->value('locked_at'));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_event_cancellation_requires_explicit_reversal_then_cancels_all_dependencies(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $r = $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $a->identity->publicId, '40');
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}";
        $p = ['version' => 2, 'reason' => 'Wrong event'];
        $this->postOperation("$base/economic-events/{$e->event->identity->publicId}/cancellation", $p)->assertConflict()->assertJsonPath('code', 'financial.realizations_require_reversal');
        $this->assertNull(DB::table('financial_commitments')->value('cancelled_at'));
        $this->postOperation("$base/financial-movements/{$r['movement_public_id']}/reversal", ['effective_date' => '2026-03-01', 'reason' => 'Undo before cancel'])->assertCreated();
        $this->postOperation("$base/economic-events/{$e->event->identity->publicId}/cancellation", $p)->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->browserRequest('GET', "$base/economic-events/{$e->event->identity->publicId}")->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.editable', false)->assertJsonPath('data.commitments.0.status', 'cancelled');
    }

    public function test_unrealized_event_cancellation_cancels_multiple_commitments_atomically(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx, parts: [['amount' => '40', 'due_date' => '2026-02-01'], ['amount' => '60', 'due_date' => '2026-03-01']]);
        $this->loginAs($u);
        $this->postOperation("/api/v1/organizations/{$o->public_id}/economic-events/{$e->event->identity->publicId}/cancellation", ['version' => 1, 'reason' => 'Cancelled sale'])->assertOk();
        $this->assertSame(0, DB::table('financial_commitments')->whereNull('cancelled_at')->count());
        $this->assertDatabaseCount('financial_commitments', 2);
        $this->assertDatabaseCount('financial_movements', 0);
    }

    public function test_reversal_failure_rolls_back_compensation_and_commitment_version(): void
    {
        [,, $ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $r = $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $a->identity->publicId);
        DB::statement("ALTER TABLE financial_revisions ADD CONSTRAINT reject_reversal_audit CHECK(resource_type<>'movement')");
        try {
            app(ManageFinancialLifecycle::class)->reverse($ctx, $r['movement_public_id'], '2026-03-01', 'Wrong receipt', (string) Str::uuid());
            $this->fail('Expected rollback');
        } catch (FinancialPersistenceFailure $f) {
            $this->assertNull($f->getPrevious());
        }
        $this->assertDatabaseCount('financial_movements', 1);
        $this->assertSame(2, DB::table('financial_commitments')->value('version'));
        $this->assertDatabaseCount('financial_operations', 0);
    }

    public function test_calendar_uses_trusted_organization_timezone_and_returns_reference_date(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx, parts: [['amount' => '100', 'due_date' => '2026-01-31']]);
        $this->loginAs($u);
        $this->app->instance(FinancialClock::class, new class implements FinancialClock
        {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-02-01T01:00:00Z');
            }
        });
        config(['financial.organization_timezones.'.$o->public_id => 'America/Fortaleza']);
        $url = "/api/v1/organizations/{$o->public_id}/financial-commitments/{$e->commitments[0]->identity->publicId}";
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.reference_date', '2026-01-31')->assertJsonPath('data.temporal_status', 'upcoming');
        config(['financial.organization_timezones.'.$o->public_id => 'UTC']);
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.reference_date', '2026-02-01')->assertJsonPath('data.temporal_status', 'overdue');
    }
}
