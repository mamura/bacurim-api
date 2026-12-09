<?php

namespace App\Modules\Financial\Domain\Entities;

use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialIdentity;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;

final readonly class FinancialMovement
{
    public function __construct(public FinancialIdentity $identity, public string $accountPublicId, public MovementDirection $direction, public Money $amount, public FinancialDate $effectiveDate, public string $origin, public string $sourcePublicId, public string $createdBy, public ?string $reason = null, public ?string $reversesPublicId = null)
    {
        FinancialText::uuid($accountPublicId);
        FinancialText::uuid($sourcePublicId);
        FinancialText::uuid($createdBy);
        $amount->requirePositive();
        if (! in_array($origin, ['receipt', 'payment', 'transfer', 'reversal', 'opening', 'distribution', 'distribution_return'], true)) {
            throw new InvalidFinancialData('Unsupported cash origin.');
        }
        if ($reversesPublicId !== null) {
            FinancialText::uuid($reversesPublicId);
        }
        if ($reason !== null) {
            FinancialText::name($reason);
        }
        if ($origin === 'reversal' && ($reason === null || $reversesPublicId === null)) {
            throw new InvalidFinancialData('Reversal requires reason and original movement.');
        }
    }
}
