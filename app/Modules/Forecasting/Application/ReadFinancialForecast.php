<?php

namespace App\Modules\Forecasting\Application;

use App\Modules\Financial\Application\Contracts\PublicApi\FinancialReadModel;
use App\Modules\Forecasting\Domain\ForecastCalculator;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class ReadFinancialForecast
{
    public function __construct(private FinancialReadModel $financial, private ForecastCalculator $calculator) {}

    /** @return array<string,mixed> */
    public function execute(TenantContext $context): array
    {
        return $this->financial->read($context, function () use ($context) {
            $result = $this->build($context);
            unset($result['_sources']);

            return $result;
        });
    }

    /** @return list<array<string,mixed>> */
    public function sources(TenantContext $context, string $month): array
    {
        return $this->financial->read($context, function () use ($context, $month) {
            $result = $this->build($context);
            if (! array_key_exists($month, $result['_sources'])) {
                throw new ApplicationFailure(FailureKind::NotFound, 'forecast.month_not_found', 'Month is outside the current projection horizon.');
            }

            return $result['_sources'][$month];
        });
    }

    /** @return array<string,mixed> */
    private function build(TenantContext $context): array
    {
        $reference = $this->financial->referenceDate($context);
        $end = (new \DateTimeImmutable($reference))->modify('first day of this month')->modify('+11 months')->format('Y-m-t');
        $snapshot = $this->financial->snapshot($context, $reference, $end, [], true, $reference);

        return $this->calculator->project($reference, $snapshot);
    }
}
