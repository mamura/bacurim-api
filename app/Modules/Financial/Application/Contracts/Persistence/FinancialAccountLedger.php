<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialAccountLedger
{
    /** @return array<string,mixed> */
    public function initialize(TenantContext $context, string $account, Money $amount, MovementDirection $direction, FinancialDate $date, string $reason): array;

    /** @return array<string,mixed>|null */
    public function opening(TenantContext $context, string $account): ?array;
}
