<?php

namespace App\Modules\Financial\Application\Contracts;

use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialTransaction
{
    /**
     * @template T
     *
     * @param  callable():T  $operation
     * @return T
     */
    public function run(TenantContext $context, bool $write, callable $operation): mixed;
}
