<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Contracts\Persistence\OwnerDistributionStore;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\FinancialCommand;
use App\Modules\Financial\Application\FinancialOperation;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class ManageOwnerDistributions
{
    public function __construct(private OwnerDistributionStore $store, private FinancialCommand $commands, private FinancialOperation $operation) {}

    /** @param array<string,string> $data
     * @return array<string,mixed> */
    public function create(TenantContext $context, array $data, string $key): array
    {
        return $this->commands->run($context, $key, 'distribution', $data, fn () => $this->store->create($context, $data));
    }

    /** @return array<string,mixed> */
    public function reverse(TenantContext $context, string $id, string $date, string $reason, string $key): array
    {
        return $this->commands->run($context, $key, 'distribution_return', [$id, $date, $reason], fn () => $this->store->reverse($context, $id, $date, $reason));
    }

    /** @return array<string,mixed> */
    public function read(TenantContext $context, string $id): array
    {
        return $this->operation->run($context, false, fn () => $this->store->find($context, $id) ?? $this->operation->missing());
    }

    /** @return FinancialPage<array<string,mixed>> */
    public function list(TenantContext $context, FinancialQuery $query): FinancialPage
    {
        return $this->operation->run($context, false, fn () => $this->store->page($context, $query));
    }
}
