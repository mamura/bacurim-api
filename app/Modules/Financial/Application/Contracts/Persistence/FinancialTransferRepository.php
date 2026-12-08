<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\Entities\FinancialTransfer;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialTransferRepository
{
    /** @return array<string,mixed> */
    public function save(TenantContext $context, FinancialTransfer $transfer): array;

    /** @return array<string,mixed>|null */
    public function find(TenantContext $context, string $publicId): ?array;

    /** @return FinancialPage<array<string,mixed>> */
    public function page(TenantContext $context, FinancialQuery $query): FinancialPage;
}
