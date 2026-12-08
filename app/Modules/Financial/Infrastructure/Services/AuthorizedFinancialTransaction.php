<?php

namespace App\Modules\Financial\Infrastructure\Services;

use App\Modules\Financial\Application\Contracts\FinancialTransaction;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantCapability;
use App\Modules\IdentityAccess\Application\Contracts\PublicApi\TenantOperation;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class AuthorizedFinancialTransaction implements FinancialTransaction
{
    public function __construct(private TenantOperation $tenants, private FinancialStorage $storage) {}

    public function run(TenantContext $context, bool $write, callable $operation): mixed
    {
        return $this->storage->guard(fn () => $this->tenants->run($context, $write ? TenantCapability::WriteFinancial : TenantCapability::ReadFinancial, $operation));
    }
}
