<?php

namespace Tests\Feature;

use App\Modules\Financial\Application\Data\AccountChanges;
use App\Modules\Financial\Application\UseCases\ManageFinancialAccounts;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\FinancialStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class FinancialRealizationsTest extends FinancialTestCase
{
    use FinancialRecords,LifecycleFixtures;

    private string $cashKey;

    private function cashRequest(string $path, array $payload): TestResponse
    {
        return $this->browserRequest('POST', $path, $payload, ['HTTP_IDEMPOTENCY_KEY' => $this->cashKey]);
    }

    public static function natures(): array
    {
        return [[EconomicNature::Income, 'receipts', 'in'], [EconomicNature::Cost, 'payments', 'out'], [EconomicNature::Expense, 'payments', 'out']];
    }

    #[DataProvider('natures')]
    public function test_partial_then_integral_cash_effect_and_replay(EconomicNature $nature, string $action, string $direction): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx, $nature);
        $a = $this->cashAccount($ctx);
        $this->loginAs($u);
        $path = "/api/v1/organizations/{$o->public_id}/financial-commitments/{$e->commitments[0]->identity->publicId}/$action";
        $payload = ['account_public_id' => $a->identity->publicId, 'amount' => '40', 'effective_date' => '2026-02-15', 'version' => 1];
        $key = (string) Str::uuid();
        $this->cashKey = $key;
        $first = $this->cashRequest($path, $payload)->assertCreated()->assertJsonPath('data.commitment.pending_amount', '60.00')->json('data');
        $this->assertEquals($first, $this->cashRequest($path, $payload)->assertCreated()->json('data'));
        $this->cashRequest($path, [...$payload, 'amount' => '41'])->assertConflict()->assertJsonPath('code', 'financial.idempotency_conflict');
        $this->cashKey = (string) Str::uuid();
        $this->cashRequest($path, [...$payload, 'amount' => '60.01', 'version' => 2])->assertConflict()->assertJsonPath('code', 'financial.balance_exceeded');
        $this->cashRequest($path, [...$payload, 'amount' => '60', 'version' => 2])->assertCreated()->assertJsonPath('data.commitment.status', 'realized');
        $this->assertDatabaseCount('financial_movements', 2);
        $this->assertSame([$direction], DB::table('financial_movements')->distinct()->pluck('direction')->all());
        $base = "/api/v1/organizations/{$o->public_id}";
        $this->browserRequest('GET', "$base/financial-commitments/{$e->commitments[0]->identity->publicId}")->assertOk()->assertJsonPath('data.status', 'realized')->assertJsonPath('data.temporal_status', null)->assertJsonPath('data.pending_amount', '0.00');
        $this->browserRequest('GET', "$base/financial-realizations/{$first['public_id']}")->assertOk()->assertJsonPath('data.amount', '40.00');
        $this->browserRequest('GET', "$base/financial-commitments/{$e->commitments[0]->identity->publicId}/realizations")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
        $this->browserRequest('PATCH', "$base/economic-events/{$e->event->identity->publicId}", ['version' => 2, 'description' => 'Do not rewrite'])->assertConflict()->assertJsonPath('code', 'financial.history_locked');
        $this->assertSame('2026-01-15', DB::table('economic_events')->value('competence_date'));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public static function invalid(): array
    {
        return [[['amount' => '0']], [['amount' => 1.2]], [['amount' => '1.001']], [['effective_date' => '2026-02-30']], [['currency' => 'USD']], [['version' => []]]];
    }

    #[DataProvider('invalid')]
    public function test_invalid_requests_do_not_write(array $changes): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $this->loginAs($u);
        $this->cashKey = (string) Str::uuid();
        $this->cashRequest("/api/v1/organizations/{$o->public_id}/financial-commitments/{$e->commitments[0]->identity->publicId}/receipts", [...['account_public_id' => $a->identity->publicId, 'amount' => '1', 'effective_date' => '2026-01-01', 'version' => 1], ...$changes])->assertUnprocessable();
        $this->assertDatabaseCount('financial_realizations', 0);
        $this->assertDatabaseCount('financial_operations', 0);
    }

    public function test_foreign_account_wrong_direction_and_inactive_account_leave_no_cash(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        [,, $other] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $foreign = $this->cashAccount($other);
        $this->loginAs($u);
        $this->cashKey = (string) Str::uuid();
        $base = "/api/v1/organizations/{$o->public_id}/financial-commitments/{$e->commitments[0]->identity->publicId}";
        $p = ['account_public_id' => $a->identity->publicId, 'amount' => '10', 'effective_date' => '2026-01-01', 'version' => 1];
        $this->cashRequest("$base/payments", $p)->assertConflict()->assertJsonPath('code', 'financial.direction');
        $this->cashRequest("$base/receipts", [...$p, 'account_public_id' => $foreign->identity->publicId])->assertNotFound();
        app(ManageFinancialAccounts::class)->update($ctx, $a->identity->publicId, new AccountChanges(status: FinancialStatus::Inactive), 1);
        $this->cashRequest("$base/receipts", $p)->assertConflict()->assertJsonPath('code', 'financial.account_inactive');
        $this->assertDatabaseCount('financial_movements', 0);
    }

    public static function roles(): array
    {
        return [['owner', 201], ['admin', 201], ['member', 201], ['viewer', 403]];
    }

    #[DataProvider('roles')]
    public function test_writes_reuse_membership_roles(string $role, int $status): void
    {
        [$u,$o,$ctx] = $this->tenant($role);
        // Fixture creation uses the owner temporarily; the HTTP operation uses the requested role.
        $m = DB::table('organization_memberships')->where('organization_id', $o->id)->first();
        DB::table('organization_memberships')->where('id', $m->id)->update(['role' => 'owner']);
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        DB::table('organization_memberships')->where('id', $m->id)->update(['role' => $role]);
        $this->loginAs($u);
        $this->cashKey = (string) Str::uuid();
        $this->cashRequest("/api/v1/organizations/{$o->public_id}/financial-commitments/{$e->commitments[0]->identity->publicId}/receipts", ['account_public_id' => $a->identity->publicId, 'amount' => '1', 'effective_date' => '2026-01-01', 'version' => 1])->assertStatus($status);
    }

    public function test_immediate_event_is_atomic_traceable_and_idempotent(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $template = $this->economicRecord($ctx, EconomicNature::Expense);
        $a = $this->cashAccount($ctx);
        $this->loginAs($u);
        $this->cashKey = (string) Str::uuid();
        $p = ['description' => 'À vista', 'nature' => 'expense', 'amount' => '15.20', 'competence_date' => '2026-01-10', 'category_public_id' => $template->event->category->identity->publicId, 'commitment' => ['due_date' => '2026-02-01'], 'settlement' => ['account_public_id' => $a->identity->publicId, 'effective_date' => '2026-02-15']];
        $path = "/api/v1/organizations/{$o->public_id}/economic-events/immediate";
        $r = $this->cashRequest($path, $p)->assertCreated()->assertJsonPath('data.realization.commitment.status', 'realized')->json('data');
        $this->assertEquals($r, $this->cashRequest($path, $p)->assertCreated()->json('data'));
        $this->assertDatabaseCount('financial_realizations', 1);
        $this->cashKey = (string) Str::uuid();
        $this->cashRequest($path, [...$p, 'settlement' => ['account_public_id' => (string) Str::uuid(), 'effective_date' => '2026-02-15']])->assertNotFound();
        $this->assertDatabaseCount('economic_events', 2);
    }
}
