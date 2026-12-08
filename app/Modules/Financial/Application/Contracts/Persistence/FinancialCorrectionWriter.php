<?php

namespace App\Modules\Financial\Application\Contracts\Persistence;

use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;

interface FinancialCorrectionWriter
{
    /** @return array<string,mixed> */
    public function adjust(TenantContext $context, string $commitment, int $version, Money $validAmount, ?FinancialDate $dueDate, string $reason): array;

    /** @return array<string,mixed> */
    public function cancelCommitment(TenantContext $context, string $commitment, int $version, string $reason): array;

    /** @return array<string,mixed> */
    public function cancelEvent(TenantContext $context, string $event, int $version, string $reason): array;

    /** @return array<string,mixed> */
    public function reverse(TenantContext $context, string $movement, FinancialDate $date, string $reason): array;

    /** @return FinancialPage<array<string,mixed>> */
    public function history(TenantContext $context, string $type, string $publicId, FinancialQuery $query): FinancialPage;
}
