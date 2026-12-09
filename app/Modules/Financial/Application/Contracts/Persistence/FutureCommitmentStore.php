<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface FutureCommitmentStore
{
    /** @param list<array{amount:string,due_date:string}> $parts
     * @return array<string,mixed> */
    public function createSchedule(TenantContext $context, string $event, int $version, array $parts): array;

    /**
     * @return array<string,mixed>|null */
    public function schedule(TenantContext $context, string $id): ?array;

    /** @param array<string,mixed> $data
     * @return array<string,mixed> */
    public function createRule(TenantContext $context, array $data): array;

    /**
     * @return array<string,mixed>|null */
    public function rule(TenantContext $context, string $id): ?array;

    /**
     * @return FinancialPage<array<string,mixed>> */
    public function rules(TenantContext $context, FinancialQuery $query): FinancialPage;

    /** @param array<string,mixed> $template
     * @return array<string,mixed> */
    public function changeRule(TenantContext $context, string $id, int $version, array $template, string $status): array;

    /**
     * @return list<array<string,mixed>> */
    public function occurrences(TenantContext $context, string $id): array;

    public function link(TenantContext $context, string $id, string $date, string $event): void;
}
