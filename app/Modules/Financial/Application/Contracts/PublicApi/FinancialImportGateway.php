<?php

namespace App\Modules\Financial\Application\Contracts\PublicApi;

use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialImportGateway
{
    /**
     * @template T
     *
     * @param  callable():T  $operation
     * @return T
     */
    public function execute(TenantContext $context, bool $write, callable $operation): mixed;

    /** @param array<string,mixed> $candidate
     * @return array<string,mixed> */
    public function preview(TenantContext $context, array $candidate): array;

    /** @param array<string,mixed> $candidate
     * @return array<string,mixed> */
    public function record(TenantContext $context, array $candidate, string $key, string $batch, string $row): array;
}
