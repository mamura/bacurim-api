<?php

namespace App\Modules\Financial\Application\Contracts\PublicApi;

use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialReadModel
{
    /**
     * @template T
     *
     * @param  callable():T  $operation
     * @return T
     */
    public function read(TenantContext $context, callable $operation): mixed;

    public function referenceDate(TenantContext $context): string;

    /** @param array<string,string> $filters
     * @return array<string,mixed> */
    public function snapshot(TenantContext $context, string $from, string $through, array $filters = [], bool $forecast = false, ?string $referenceDate = null): array;
}
