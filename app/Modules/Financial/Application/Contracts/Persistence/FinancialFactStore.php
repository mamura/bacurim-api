<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialFactStore
{
    /** @param array<string,string> $filters
     * @return array<string,mixed> */
    public function snapshot(TenantContext $context, string $from, string $through, string $referenceDate, array $filters, bool $forecast): array;
}
