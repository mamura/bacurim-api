<?php

namespace App\Modules\Financial\Application\Contracts;

use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialCalendar
{
    public function today(TenantContext $context): FinancialDate;
}
