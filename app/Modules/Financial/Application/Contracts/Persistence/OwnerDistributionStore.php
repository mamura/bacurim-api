<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface OwnerDistributionStore
{
    /** @param array<string,string> $data
     * @return array<string,mixed> */
    public function create(TenantContext $context, array $data): array;

    /** @return array<string,mixed> */
    public function reverse(TenantContext $context, string $id, string $date, string $reason): array;

    /** @return array<string,mixed>|null */
    public function find(TenantContext $context, string $id): ?array;

    /** @return FinancialPage<array<string,mixed>> */
    public function page(TenantContext $context, FinancialQuery $query): FinancialPage;
}
