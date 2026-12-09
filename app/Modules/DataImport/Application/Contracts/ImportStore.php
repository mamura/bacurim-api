<?php

namespace App\Modules\DataImport\Application\Contracts;

use App\Modules\DataImport\Application\Data\ImportPage;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface ImportStore
{
    /** @param array{columns:list<string>,rows:list<array<string,string>>,row_numbers:list<int>} $file
     * @return array<string,mixed> */
    public function create(TenantContext $context, string $filename, string $hash, array $file): array;

    /** @return array<string,mixed> */
    public function batch(TenantContext $context, string $id): array;

    /** @return ImportPage<array<string,mixed>> */
    public function rows(TenantContext $context, string $id, int $page, int $perPage): ImportPage;

    /** @return list<array<string,mixed>> */
    public function allRows(TenantContext $context, string $id): array;

    /** @param array<string,mixed> $changes */
    public function updateBatch(TenantContext $context, string $id, int $version, array $changes): void;

    /** @param array<string,mixed> $changes */
    public function updateRow(TenantContext $context, string $batch, string $id, array $changes): void;

    /** @return array<string,mixed>|null */
    public function replay(TenantContext $context, string $key, string $fingerprint): ?array;

    /** @param array<string,mixed> $response */
    public function remember(TenantContext $context, string $key, string $fingerprint, array $response): void;
}
