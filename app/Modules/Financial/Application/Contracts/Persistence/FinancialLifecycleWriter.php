<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\Modules\Financial\Domain\Entities\FinancialRealization;
use App\SharedKernel\Application\Tenancy\TenantContext;

/** Called inside an authorized financial transaction; pair and source changes commit together. */
interface FinancialLifecycleWriter
{
    /** @return array<string,mixed> */
    public function realize(TenantContext $context, FinancialRealization $realization, int $expectedVersion): array;

    /** @return array<string,mixed>|null Committed response on replay; changed fingerprint conflicts. */
    public function replay(TenantContext $context, string $key, string $fingerprint): ?array;

    /** @param array<string,mixed> $response */
    public function remember(TenantContext $context, string $key, string $fingerprint, array $response): void;
}
