<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\SharedKernel\Application\Tenancy\TenantContext;

interface ImportSourceStore
{
    /** @param array<string,mixed> $candidate */
    public function duplicate(TenantContext $context, array $candidate): bool;

    public function link(TenantContext $context, string $event, string $batch, string $row): void;
}
