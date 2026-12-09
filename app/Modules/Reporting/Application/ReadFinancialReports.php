<?php

namespace App\Modules\Reporting\Application;

use App\Modules\Financial\Application\Contracts\PublicApi\FinancialReadModel;
use App\Modules\Reporting\Domain\FinancialReportCalculator;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use App\SharedKernel\Domain\DecimalAmount;

final readonly class ReadFinancialReports
{
    public function __construct(private FinancialReadModel $financial, private FinancialReportCalculator $calculator) {}

    /** @param array<string,string> $filters
     * @return array<string,mixed> */
    public function result(TenantContext $ctx, string $from, string $through, array $filters = [], ?string $compareFrom = null, ?string $compareThrough = null): array
    {
        return $this->financial->read($ctx, function () use ($ctx, $from, $through, $filters, $compareFrom, $compareThrough) {
            $reference = $this->financial->referenceDate($ctx);
            $effective = $this->effective($from, $through, $reference);
            $s = $this->financial->snapshot($ctx, $from, $effective, $filters, referenceDate: $reference);
            $totals = $this->calculator->accrual($s['economic_events']);
            $cash = $this->calculator->cash($s);
            $quality = $this->economicQuality($s, $through > $reference);
            $owner = $filters === [] ? ['economic_result' => $totals['result'], 'owner_distributions_cash' => $cash['owner_distributions'], 'retained_result_indicator' => $totals['result'] !== null && $cash['owner_distributions'] !== null ? (new DecimalAmount($totals['result']))->minus(new DecimalAmount($cash['owner_distributions']))->amount : null] : null;
            $result = ['period' => ['from' => $from, 'through' => $through, 'observed_through' => $effective], 'reference_date' => $reference, 'currency' => 'BRL', ...$totals, 'owner_view' => $owner, 'quality' => $quality];
            if ($compareFrom !== null && $compareThrough !== null) {
                $end = $this->effective($compareFrom, $compareThrough, $reference);
                $other = $this->financial->snapshot($ctx, $compareFrom, $end, $filters, referenceDate: $reference);
                $comparison = $this->calculator->accrual($other['economic_events']);
                $result['comparison'] = ['period' => ['from' => $compareFrom, 'through' => $compareThrough, 'observed_through' => $end], ...$comparison, 'result_delta' => $totals['result'] !== null && $comparison['result'] !== null ? (new DecimalAmount($totals['result']))->minus(new DecimalAmount($comparison['result']))->amount : null, 'quality' => $this->economicQuality($other, $compareThrough > $reference)];
            }

            return $result;
        });
    }

    /** @param array<string,string> $filters
     * @return array<string,mixed> */
    public function cashFlow(TenantContext $ctx, string $from, string $through, array $filters = []): array
    {
        return $this->financial->read($ctx, function () use ($ctx, $from, $through, $filters) {
            $reference = $this->financial->referenceDate($ctx);
            $end = $this->effective($from, $through, $reference);
            $s = $this->financial->snapshot($ctx, $from, $end, $filters, referenceDate: $reference);
            $cash = $this->calculator->cash($s);
            $reasons = [];
            if ($s['accounts'] === []) {
                $reasons[] = 'no_accounts';
            }if ($cash['unknown_initial_accounts'] !== [] || $cash['unknown_final_accounts'] !== []) {
                $reasons[] = 'missing_opening_position';
            }if ($through > $reference) {
                $reasons[] = 'period_not_finished';
            }

            return ['period' => ['from' => $from, 'through' => $through, 'observed_through' => $end], 'reference_date' => $reference, 'currency' => 'BRL', ...$cash, 'accounts' => $s['accounts'], 'quality' => ['availability' => $s['accounts'] === [] ? 'no_data' : ($reasons === [] ? 'available' : 'partial'), 'coverage' => 'not_verified', 'source_count' => count($s['movements']), 'reasons' => $reasons]];
        });
    }

    /** @param array<string,string> $filters
     * @return list<array<string,mixed>> */
    public function sources(TenantContext $ctx, string $from, string $through, array $filters, bool $cash): array
    {
        return $this->financial->read($ctx, function () use ($ctx, $from, $through, $filters, $cash) {
            $reference = $this->financial->referenceDate($ctx);
            $s = $this->financial->snapshot($ctx, $from, $this->effective($from, $through, $reference), $filters, referenceDate: $reference);

            return $cash ? $s['movements'] : $s['economic_events'];
        });
    }

    private function effective(string $from, string $through, string $reference): string
    {
        if ($from > $reference) {
            throw new ApplicationFailure(FailureKind::Validation, 'report.future_period', 'Use the forecast endpoint for wholly future periods.');
        }

        return min($through, $reference);
    }

    /** @param array<string,mixed> $s
     * @return array<string,mixed> */
    private function economicQuality(array $s, bool $unfinished): array
    {
        $reasons = $s['economic_events'] === [] ? ['no_economic_records'] : [];
        if ($unfinished) {
            $reasons[] = 'period_not_finished';
        }

        return ['availability' => $s['economic_events'] === [] ? 'no_data' : 'available', 'coverage' => 'not_verified', 'source_count' => count($s['economic_events']), 'reasons' => $reasons];
    }
}
