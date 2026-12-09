<?php

namespace Tests\Feature;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\UseCases\ManageFinancialCash;
use App\Modules\Financial\Application\UseCases\ManageFinancialLifecycle;
use App\Modules\Financial\Application\UseCases\ManageFutureCommitments;
use App\Modules\Financial\Application\UseCases\RegisterFinancialRealization;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Domain\MovementDirection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class FinancialForecastTest extends FinancialTestCase
{
    use FinancialRecords,LifecycleFixtures;

    private function clock(string $date): void
    {
        $this->app->instance(FinancialClock::class, new class($date) implements FinancialClock
        {
            public function __construct(private string $date) {}

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable($this->date);
            }
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock('2026-12-09T12:00:00Z');
    }

    private function opening($ctx, string $amount = '1000')
    {
        $a = $this->cashAccount($ctx);
        app(ManageFinancialCash::class)->initialize($ctx, $a->identity->publicId, $amount, MovementDirection::In, '2026-01-01', 'Verified opening', (string) Str::uuid());

        return $a;
    }

    public function test_twelve_months_chain_partial_overdue_cancelled_and_adjusted_pending(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->opening($ctx);
        $income = $this->economicRecord($ctx, EconomicNature::Income, '100');
        $c = $income->commitments[0];
        app(RegisterFinancialRealization::class)->execute($ctx, $c->identity->publicId, new RealizationInput($a->identity->publicId, '40', '2026-12-09', 1, (string) Str::uuid()), $c->nature);
        $cost = $this->economicRecord($ctx, EconomicNature::Cost, '20');
        $adjust = $this->economicRecord($ctx, EconomicNature::Income, '70');
        app(ManageFinancialLifecycle::class)->adjust($ctx, $adjust->commitments[0]->identity->publicId, 1, '50', null, 'Discount', (string) Str::uuid());
        $cancel = $this->economicRecord($ctx, EconomicNature::Expense, '999');
        app(ManageFinancialLifecycle::class)->cancelCommitment($ctx, $cancel->commitments[0]->identity->publicId, 1, 'Cancel', (string) Str::uuid());
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/forecast";
        $r = $this->browserRequest('GET', $base)->assertOk()->assertJsonCount(12, 'data.months')->assertJsonPath('data.initial_balance', '1040.00')->assertJsonPath('data.months.0.month', '2026-12')->assertJsonPath('data.months.11.month', '2027-11')->assertJsonPath('data.months.0.expected_inflows', '110.00')->assertJsonPath('data.months.0.expected_outflows', '20.00')->assertJsonPath('data.months.0.closing_balance', '1130.00')->assertJsonPath('data.months.1.opening_balance', '1130.00')->json('data');
        $this->assertSame($r['months'][0]['expected_inflows'], $r['months'][0]['overdue_inflows']);
        $this->browserRequest('GET', "$base/2026-12/sources?per_page=1")->assertOk()->assertJsonPath('meta.total', 3)->assertJsonCount(1, 'data');
        $this->browserRequest('GET', "$base/2028-01/sources")->assertNotFound();
    }

    public function test_read_after_settlement_adjustment_cancellation_and_reversal_is_fresh(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->opening($ctx);
        $e = $this->economicRecord($ctx);
        $c = $e->commitments[0];
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/forecast";
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.months.0.expected_inflows', '100.00');
        $r = app(RegisterFinancialRealization::class)->execute($ctx, $c->identity->publicId, new RealizationInput($a->identity->publicId, '40', '2026-12-09', 1, (string) Str::uuid()), $c->nature);
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.initial_balance', '1040.00')->assertJsonPath('data.months.0.expected_inflows', '60.00')->assertJsonPath('data.months.0.closing_balance', '1100.00');
        $life = app(ManageFinancialLifecycle::class);
        $life->adjust($ctx, $c->identity->publicId, 2, '80', null, 'Discount', (string) Str::uuid());
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.months.0.closing_balance', '1080.00');
        $life->cancelCommitment($ctx, $c->identity->publicId, 3, 'Cancel balance', (string) Str::uuid());
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.months.0.expected_inflows', '0.00')->assertJsonPath('data.months.0.closing_balance', '1040.00');
        $life->reverse($ctx, $r['movement_public_id'], '2026-12-09', 'Wrong receipt', (string) Str::uuid());
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.initial_balance', '1000.00')->assertJsonPath('data.months.0.closing_balance', '1000.00');
    }

    public function test_recurring_sources_extend_read_horizon_without_duplicates_or_viewer_writes(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $this->opening($ctx);
        $e = $this->economicRecord($ctx);
        app(ManageFinancialLifecycle::class)->cancelCommitment($ctx, $e->commitments[0]->identity->publicId, 1, 'Template fixture', (string) Str::uuid());
        $r = app(ManageFutureCommitments::class)->createRecurrence($ctx, ['template' => ['description' => 'Monthly', 'nature' => 'income', 'amount' => '25', 'category_public_id' => $e->event->category->identity->publicId, 'due_days' => 0], 'starts_on' => '2026-12-15', 'frequency' => 'monthly', 'interval' => 1], (string) Str::uuid());
        $this->clock('2027-01-09T12:00:00Z');
        $before = DB::table('economic_events')->count();
        DB::table('organization_memberships')->where('public_id', $ctx->membershipPublicId)->update(['role' => 'viewer']);
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/forecast";
        $this->browserRequest('GET', $base)->assertOk()->assertJsonPath('data.months.11.month', '2027-12')->assertJsonPath('data.months.11.expected_inflows', '25.00')->assertJsonPath('data.source_counts.recurrence_preview', 1);
        $this->browserRequest('GET', "$base/2027-12/sources")->assertOk()->assertJsonPath('data.0.source_kind', 'recurrence_preview')->assertJsonPath('data.0.recurrence_public_id', $r['public_id']);
        $this->assertSame($before, DB::table('economic_events')->count());
    }

    public function test_future_posted_cash_is_included_once_and_internal_transfers_do_not_inflate_projection(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->opening($ctx);
        $b = $this->opening($ctx, '0');
        $e = $this->economicRecord($ctx);
        $c = $e->commitments[0];
        app(RegisterFinancialRealization::class)->execute($ctx, $c->identity->publicId, new RealizationInput($a->identity->publicId, '100', '2027-01-20', 1, (string) Str::uuid()), $c->nature);
        app(ManageFinancialCash::class)->transfer($ctx, $a->identity->publicId, $b->identity->publicId, '50', '2027-01-15', (string) Str::uuid());
        $this->loginAs($u);
        $this->browserRequest('GET', "/api/v1/organizations/{$o->public_id}/forecast")->assertOk()->assertJsonPath('data.initial_balance', '1000.00')->assertJsonPath('data.months.0.expected_inflows', '0.00')->assertJsonPath('data.months.1.expected_inflows', '100.00')->assertJsonPath('data.months.1.expected_outflows', '0.00')->assertJsonPath('data.months.1.closing_balance', '1100.00')->assertJsonPath('data.source_counts.commitment', 0)->assertJsonPath('data.source_counts.posted_movement', 1);
    }

    public function test_no_opening_or_sources_is_not_a_fabricated_zero_and_foreign_records_are_private(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        [,, $other] = $this->tenant();
        $this->economicRecord($other, amount: '9000');
        $this->loginAs($u);
        $url = "/api/v1/organizations/{$o->public_id}/forecast";
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.initial_balance', null)->assertJsonPath('data.months.0.expected_inflows', null)->assertJsonPath('data.months.0.quality.availability', 'no_data');
        $this->economicRecord($ctx, amount: '10');
        $this->browserRequest('GET', $url)->assertOk()->assertJsonPath('data.months.0.expected_inflows', '10.00')->assertJsonPath('data.months.0.closing_balance', null)->assertJsonPath('data.months.0.quality.availability', 'partial');
        $this->browserRequest('GET', "$url?organization_id={$other->organizationId}")->assertUnprocessable();
        $this->browserRequest('GET', "$url/2026-12/sources?per_page=0")->assertUnprocessable();
    }

    public function test_reference_date_is_captured_once_when_read_crosses_year_boundary(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->opening($ctx);
        $e = $this->economicRecord($ctx);
        $c = $e->commitments[0];
        app(RegisterFinancialRealization::class)->execute($ctx, $c->identity->publicId, new RealizationInput($a->identity->publicId, '100', '2027-01-01', 1, (string) Str::uuid()), $c->nature);
        $this->loginAs($u);
        $this->app->instance(FinancialClock::class, new class implements FinancialClock
        {
            private int $calls = 0;

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable(++$this->calls === 1 ? '2026-12-31T23:59:59Z' : '2027-01-01T00:00:00Z');
            }
        });
        $this->browserRequest('GET', "/api/v1/organizations/{$o->public_id}/forecast")->assertOk()->assertJsonPath('data.reference_date', '2026-12-31')->assertJsonPath('data.initial_balance', '1000.00')->assertJsonPath('data.months.0.closing_balance', '1000.00')->assertJsonPath('data.months.1.expected_inflows', '100.00');
    }
}
