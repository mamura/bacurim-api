<?php

namespace App\Modules\Financial\Domain\Entities;

use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialIdentity;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;

final readonly class FinancialTransfer
{
    public function __construct(public FinancialIdentity $identity, public FinancialAccount $source, public FinancialAccount $destination, public Money $amount, public FinancialDate $effectiveDate, public string $createdBy)
    {
        $amount->requirePositive();
        FinancialText::uuid($createdBy);
        if ($source->identity->organizationId !== $identity->organizationId || $destination->identity->organizationId !== $identity->organizationId || $source->identity->publicId === $destination->identity->publicId) {
            throw new InvalidFinancialData('Transfer requires distinct accounts in the same organization.');
        }
    }
}
