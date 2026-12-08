<?php

namespace App\Modules\Financial\Infrastructure\Services;

use App\Modules\Financial\Application\Contracts\FinancialCalendar;
use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class ConfiguredFinancialCalendar implements FinancialCalendar
{
    public function __construct(private FinancialClock $clock) {}

    public function today(TenantContext $context): FinancialDate
    {
        $timezone = (string) config('financial.organization_timezones.'.$context->organizationPublicId, config('financial.default_timezone', 'UTC'));

        return new FinancialDate($this->clock->now()->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d'));
    }
}
