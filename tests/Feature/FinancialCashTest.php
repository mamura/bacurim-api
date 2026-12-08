<?php

namespace Tests\Feature;

use App\Modules\Financial\Application\Data\AccountChanges;
use App\Modules\Financial\Application\UseCases\GetFinancialAccountPosition;
use App\Modules\Financial\Application\UseCases\ManageFinancialAccounts;
use App\Modules\Financial\Application\UseCases\ManageFinancialCash;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\FinancialStatus;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Infrastructure\Persistence\FinancialPersistenceFailure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class FinancialCashTest extends FinancialTestCase
{
    use FinancialRecords,LifecycleFixtures;

    private function postCash(string $url, array $body, ?string $key = null): TestResponse
    {
        return $this->browserRequest('POST', $url, $body, ['HTTP_IDEMPOTENCY_KEY' => $key ?? (string) Str::uuid()]);
    }

    public function test_opening_receipt_payment_transfer_reversal_and_inactive_history_balance_exactly(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $b = $this->cashAccount($ctx);
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}";
        $this->browserRequest('GET', "$base/financial-accounts/{$a->identity->publicId}/balance")->assertOk()->assertJsonPath('data.balance', null)->assertJsonPath('data.source', 'unavailable');
        $key = (string) Str::uuid();
        $opening = ['amount' => '100', 'direction' => 'in', 'effective_date' => '2026-01-01', 'reason' => 'Opening from verified statement'];
        $r = $this->postCash("$base/financial-accounts/{$a->identity->publicId}/opening-balance", $opening, $key)->assertCreated()->json();
        $this->assertEquals($r, $this->postCash("$base/financial-accounts/{$a->identity->publicId}/opening-balance", $opening, $key)->assertCreated()->json());
        $this->postCash("$base/financial-accounts/{$a->identity->publicId}/opening-balance", $opening)->assertConflict()->assertJsonPath('code', 'financial.opening_exists');
        $this->postCash("$base/financial-accounts/{$b->identity->publicId}/opening-balance", [...$opening, 'amount' => '0'])->assertCreated();
        $income = $this->economicRecord($ctx);
        $expense = $this->economicRecord($ctx, EconomicNature::Expense, '40');
        $receipt = $this->persistRealization($ctx, $income->commitments[0]->identity->publicId, $a->identity->publicId, '100');
        $this->persistRealization($ctx, $expense->commitments[0]->identity->publicId, $a->identity->publicId, '40');
        $key = (string) Str::uuid();
        $p = ['source_account_public_id' => $a->identity->publicId, 'destination_account_public_id' => $b->identity->publicId, 'amount' => '30', 'effective_date' => '2026-03-01'];
        $transfer = $this->postCash("$base/financial-transfers", $p, $key)->assertCreated()->json('data');
        $this->assertEquals($transfer, $this->postCash("$base/financial-transfers", $p, $key)->assertCreated()->json('data'));
        $this->assertDatabaseCount('financial_transfers', 1);
        $this->browserRequest('GET', "$base/financial-accounts/{$a->identity->publicId}/balance")->assertOk()->assertJsonPath('data.balance', '130.00');
        $this->browserRequest('GET', "$base/financial-accounts/{$b->identity->publicId}/balance")->assertOk()->assertJsonPath('data.balance', '30.00');
        $this->postCash("$base/financial-movements/{$receipt['movement_public_id']}/reversal", ['effective_date' => '2026-03-02', 'reason' => 'Wrong receipt'])->assertCreated();
        $this->browserRequest('GET', "$base/financial-accounts/{$a->identity->publicId}/balance")->assertOk()->assertJsonPath('data.balance', '30.00');
        app(ManageFinancialAccounts::class)->update($ctx, $a->identity->publicId, new AccountChanges(status: FinancialStatus::Inactive), 1);
        $this->browserRequest('GET', "$base/financial-accounts/{$a->identity->publicId}/movements?filter[origin]=transfer")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.direction', 'out')->assertJsonPath('data.0.source_public_id', $transfer['public_id']);
        $this->browserRequest('GET', "$base/financial-transfers/{$transfer['public_id']}")->assertOk()->assertJsonPath('data.amount', '30.00');
        $this->assertDatabaseCount('economic_events', 2);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_transfer_rejects_same_or_foreign_accounts_and_zero(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        [,, $other] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $b = $this->cashAccount($other);
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/financial-transfers";
        $p = ['source_account_public_id' => $a->identity->publicId, 'destination_account_public_id' => $b->identity->publicId, 'amount' => '1', 'effective_date' => '2026-01-01'];
        $this->postCash($url, $p)->assertNotFound();
        $this->postCash($url, [...$p, 'destination_account_public_id' => $a->identity->publicId])->assertUnprocessable();
        $local = $this->cashAccount($ctx);
        $this->postCash($url, [...$p, 'destination_account_public_id' => $local->identity->publicId, 'amount' => '0'])->assertUnprocessable();
        $this->assertDatabaseCount('financial_movements', 0);
    }

    public function test_second_leg_failure_rolls_back_transfer_first_leg_audit_and_key(): void
    {
        [,, $ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $b = $this->cashAccount($ctx);
        $audit = DB::table('financial_revisions')->count();
        DB::statement("ALTER TABLE financial_movements ADD CONSTRAINT reject_transfer_credit CHECK(direction<>'in')");
        try {
            app(ManageFinancialCash::class)->transfer($ctx, $a->identity->publicId, $b->identity->publicId, '10', '2026-01-01', (string) Str::uuid());
            $this->fail('Expected second-leg failure');
        } catch (FinancialPersistenceFailure $f) {
            $this->assertNull($f->getPrevious());
        }
        $this->assertDatabaseCount('financial_transfers', 0);
        $this->assertDatabaseCount('financial_movements', 0);
        $this->assertDatabaseCount('financial_operations', 0);
        $this->assertSame($audit, DB::table('financial_revisions')->count());
    }

    public function test_negative_and_large_signed_balances_never_use_float(): void
    {
        [,, $ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        app(ManageFinancialCash::class)->initialize($ctx, $a->identity->publicId, '0', MovementDirection::In, '2026-01-01', 'Verified empty opening', (string) Str::uuid());
        foreach ([1, 2] as $unused) {
            $e = $this->economicRecord($ctx, amount: '9999999999999999.99');
            $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $a->identity->publicId, '9999999999999999.99');
        }
        $this->assertSame('19999999999999999.98', app(GetFinancialAccountPosition::class)->execute($ctx, $a->identity->publicId)->balance->amount);
        $b = $this->cashAccount($ctx);
        app(ManageFinancialCash::class)->initialize($ctx, $b->identity->publicId, '500', MovementDirection::Out, '2026-01-01', 'Verified overdraft', (string) Str::uuid());
        $this->assertSame('-500.00', app(GetFinancialAccountPosition::class)->execute($ctx, $b->identity->publicId)->balance->amount);
    }

    public function test_opening_cannot_start_after_existing_cash_and_future_cash_is_not_current_balance(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $e = $this->economicRecord($ctx);
        $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $a->identity->publicId, '40');
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}";
        $p = ['amount' => '0', 'direction' => 'in', 'effective_date' => '2026-03-01', 'reason' => 'Verified statement'];
        $this->postCash("$base/financial-accounts/{$a->identity->publicId}/opening-balance", $p)->assertConflict()->assertJsonPath('code', 'financial.opening_date');
        $this->postCash("$base/financial-accounts/{$a->identity->publicId}/opening-balance", [...$p, 'effective_date' => '2026-01-01'])->assertCreated();
        $b = $this->cashAccount($ctx);
        $this->postCash("$base/financial-transfers", ['source_account_public_id' => $a->identity->publicId, 'destination_account_public_id' => $b->identity->publicId, 'amount' => '10', 'effective_date' => '9999-01-01'])->assertCreated();
        $this->browserRequest('GET', "$base/financial-accounts/{$a->identity->publicId}/balance")->assertOk()->assertJsonPath('data.balance', '40.00');
        $this->browserRequest('GET', "$base/financial-accounts/{$a->identity->publicId}/movements?filter[effective_from]=9999-01-01")->assertOk()->assertJsonPath('meta.total', 1);
    }
}
