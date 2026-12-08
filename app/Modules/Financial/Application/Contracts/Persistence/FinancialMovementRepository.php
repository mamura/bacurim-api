<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialMovementRepository
{
    /** @return array<string,mixed>|null */
    public function find(TenantContext $context, string $publicId): ?array;

    /** @return FinancialPage<array<string,mixed>> */
    public function page(TenantContext $context, FinancialQuery $query): FinancialPage;

    /** @return array{balance:string,currency:string,source:string} */
    public function position(TenantContext $context, string $accountPublicId, ?string $throughDate = null): array;
}
