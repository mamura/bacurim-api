<?php

namespace Tests\Feature;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Data\CreateEconomicEventInput;
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\UseCases\ManageEconomicEvents;
use App\Modules\Financial\Application\UseCases\ManageFinancialCash;
use App\Modules\Financial\Application\UseCases\ManageFinancialLifecycle;
use App\Modules\Financial\Application\UseCases\ManageOwnerDistributions;
use App\Modules\Financial\Application\UseCases\RegisterFinancialRealization;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\MovementDirection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class FinancialReportsTest extends FinancialTestCase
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

    private function settle($ctx, $event, $a, string $amount, string $date): array
    {
        $c = $event->commitments[0];

        return app(RegisterFinancialRealization::class)->execute($ctx, $c->identity->publicId, new RealizationInput($a->identity->publicId, $amount, $date, 1, (string) Str::uuid()), $c->nature);
    }

    public function test_accrual_cash_transfer_reversal_and_owner_totals_reconcile(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $b = $this->cashAccount($ctx);
        $cash = app(ManageFinancialCash::class);
        $cash->initialize($ctx, $a->identity->publicId, '1000', MovementDirection::In, '2026-01-01', 'Verified opening', (string) Str::uuid());
        $cash->initialize($ctx, $b->identity->publicId, '0', MovementDirection::In, '2026-01-01', 'Verified zero', (string) Str::uuid());
        $income = $this->economicRecord($ctx, EconomicNature::Income, '1000');
        $cost = $this->economicRecord($ctx, EconomicNature::Cost, '300');
        $expense = $this->economicRecord($ctx, EconomicNature::Expense, '200');
        $cancelled = $this->economicRecord($ctx, EconomicNature::Income, '999');
        app(ManageFinancialLifecycle::class)->cancelEvent($ctx, $cancelled->event->identity->publicId, 1, 'Invalid event', (string) Str::uuid());
        $this->settle($ctx, $income, $a, '1000', '2026-02-01');
        $this->settle($ctx, $cost, $a, '300', '2026-02-02');
        $paid = $this->settle($ctx, $expense, $a, '200', '2026-01-20');
        app(ManageFinancialLifecycle::class)->reverse($ctx, $paid['movement_public_id'], '2026-02-03', 'Wrong payment', (string) Str::uuid());
        $cash->transfer($ctx, $a->identity->publicId, $b->identity->publicId, '100', '2026-02-04', (string) Str::uuid());
        app(ManageOwnerDistributions::class)->create($ctx, ['account_public_id' => $a->identity->publicId, 'amount' => '100', 'effective_date' => '2026-01-25', 'recipient' => 'Owner', 'reason' => 'Distribution'], (string) Str::uuid());
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/reports";
        $jan = 'from=2026-01-01&through=2026-01-31';
        $feb = 'from=2026-02-01&through=2026-02-28';
        $this->browserRequest('GET', "$base/financial-result?$jan")->assertOk()->assertJsonPath('data.income', '1000.00')->assertJsonPath('data.cost', '300.00')->assertJsonPath('data.expense', '200.00')->assertJsonPath('data.result', '500.00')->assertJsonPath('data.owner_view.owner_distributions_cash', '100.00')->assertJsonPath('data.owner_view.retained_result_indicator', '400.00')->assertJsonCount(3, 'data.composition');
        $this->browserRequest('GET', "$base/cash-flow?$jan")->assertOk()->assertJsonPath('data.initial_balance', '1000.00')->assertJsonPath('data.final_balance', '700.00')->assertJsonPath('data.external_inflows', '0.00')->assertJsonPath('data.external_outflows', '300.00')->assertJsonPath('data.reconciled', true);
        $this->browserRequest('GET', "$base/cash-flow?$feb")->assertOk()->assertJsonPath('data.initial_balance', '700.00')->assertJsonPath('data.final_balance', '1600.00')->assertJsonPath('data.external_inflows', '1200.00')->assertJsonPath('data.external_outflows', '300.00')->assertJsonPath('data.internal_net', '0.00')->assertJsonPath('data.reconciled', true);
        $this->browserRequest('GET', "$base/cash-flow?$feb&account_public_id={$a->identity->publicId}")->assertOk()->assertJsonPath('data.final_balance', '1500.00')->assertJsonPath('data.internal_net', '-100.00')->assertJsonPath('data.reconciled', true);
        $this->browserRequest('GET', "$base/financial-result/sources?$jan&per_page=1")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 3)->assertJsonMissingPath('data.0.organization_id');
        $this->browserRequest('GET', "$base/financial-result?$jan&category_public_id={$income->event->category->identity->publicId}")->assertOk()->assertJsonPath('data.result', '1000.00')->assertJsonPath('data.owner_view', null);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_no_data_differs_from_balanced_zero_and_unknown_opening(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/reports";
        $p = 'from=2026-01-01&through=2026-01-31';
        $this->browserRequest('GET', "$url/financial-result?$p")->assertOk()->assertJsonPath('data.result', null)->assertJsonPath('data.quality.availability', 'no_data');
        $this->browserRequest('GET', "$url/cash-flow?$p")->assertOk()->assertJsonPath('data.final_balance', null)->assertJsonPath('data.quality.availability', 'no_data');
        $a = $this->cashAccount($ctx);
        $this->economicRecord($ctx, EconomicNature::Income, '40');
        $this->economicRecord($ctx, EconomicNature::Cost, '10');
        $this->economicRecord($ctx, EconomicNature::Expense, '30');
        $this->browserRequest('GET', "$url/financial-result?$p")->assertOk()->assertJsonPath('data.result', '0.00')->assertJsonPath('data.quality.availability', 'available');
        $this->browserRequest('GET', "$url/cash-flow?$p")->assertOk()->assertJsonPath('data.final_balance', null)->assertJsonPath('data.quality.availability', 'partial');
    }

    public function test_period_comparison_current_month_cutoff_and_origin_details(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx, amount: '100');
        app(ManageEconomicEvents::class)->create($ctx, new CreateEconomicEventInput('Previous', EconomicNature::Income, '25', '2025-12-15', $e->event->category->identity->publicId, '2026-01-15'));
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/reports";
        $this->browserRequest('GET', "$base/financial-result?from=2026-01-01&through=2026-01-31&compare_from=2025-12-01&compare_through=2025-12-31")->assertOk()->assertJsonPath('data.comparison.result', '25.00')->assertJsonPath('data.comparison.result_delta', '75.00');
        $this->browserRequest('GET', "$base/financial-result?from=2026-12-01&through=2026-12-31")->assertOk()->assertJsonPath('data.period.observed_through', '2026-12-09')->assertJsonPath('data.quality.reasons.1', 'period_not_finished');
    }

    public function test_reporting_is_tenant_scoped_and_viewers_can_read(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        [,, $other] = $this->tenant();
        $local = $this->economicRecord($ctx, amount: '10');
        $foreign = $this->economicRecord($other, amount: '9000');
        $foreignAccount = $this->cashAccount($other);
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/reports";
        $p = 'from=2026-01-01&through=2026-01-31';
        DB::table('organization_memberships')->where('public_id', $ctx->membershipPublicId)->update(['role' => 'viewer']);
        $this->browserRequest('GET', "$base/financial-result?$p")->assertOk()->assertJsonPath('data.result', '10.00');
        $this->browserRequest('GET', "$base/financial-result?$p&category_public_id={$foreign->event->category->identity->publicId}")->assertNotFound();
        $this->browserRequest('GET', "$base/cash-flow?$p&account_public_id={$foreignAccount->identity->publicId}")->assertNotFound();
    }

    public static function invalid(): array
    {
        return [['from=2026-02-01&through=2026-01-01'], ['from=0000-01-01&through=2026-01-01'], ['from=2026-01-01&through=2026-01-31&compare_from=2025-12-01'], ['from=2026-01-01&through=2026-01-31&organization_id=1'], ['from=2027-01-01&through=2027-01-31']];
    }

    #[DataProvider('invalid')]
    public function test_invalid_periods_are_problem_details(string $query): void
    {
        [$u,$o] = $this->tenant();
        $this->loginAs($u);
        $this->browserRequest('GET', "/api/v1/organizations/{$o->public_id}/reports/financial-result?$query")->assertUnprocessable()->assertJsonPath('status', 422);
    }

    public function test_distribution_return_preserves_original_and_never_creates_expense(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        app(ManageFinancialCash::class)->initialize($ctx, $a->identity->publicId, '100', MovementDirection::In, '2026-01-01', 'Verified opening', (string) Str::uuid());
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}";
        $headers = ['HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid()];
        $r = $this->browserRequest('POST', "$base/financial-distributions", ['account_public_id' => $a->identity->publicId, 'amount' => '30', 'effective_date' => '2026-01-02', 'recipient' => 'Owner', 'reason' => 'Distribution'], $headers)->assertCreated()->json('data');
        $key = (string) Str::uuid();
        $p = ['effective_date' => '2026-01-03', 'reason' => 'Wrong distribution'];
        $first = $this->browserRequest('POST', "$base/financial-distributions/{$r['public_id']}/reversal", $p, ['HTTP_IDEMPOTENCY_KEY' => $key])->assertCreated()->json();
        $this->assertEquals($first, $this->browserRequest('POST', "$base/financial-distributions/{$r['public_id']}/reversal", $p, ['HTTP_IDEMPOTENCY_KEY' => $key])->assertCreated()->json());
        $this->assertDatabaseCount('economic_events', 0);
        $this->assertDatabaseCount('financial_owner_distributions', 2);
        $this->browserRequest('GET', "$base/reports/cash-flow?from=2026-01-01&through=2026-01-31")->assertOk()->assertJsonPath('data.owner_distributions', '0.00')->assertJsonPath('data.final_balance', '100.00');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }
}
