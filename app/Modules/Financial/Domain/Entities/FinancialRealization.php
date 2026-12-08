<?php

namespace App\Modules\Financial\Domain\Entities;

use App\Modules\Financial\Domain\CommitmentNature;
use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialIdentity;

final readonly class FinancialRealization
{
    public function __construct(public FinancialIdentity $identity, public FinancialCommitment $commitment, public FinancialMovement $movement)
    {
        if ($identity->organizationId !== $commitment->identity->organizationId || $movement->identity->organizationId !== $identity->organizationId || $movement->sourcePublicId !== $identity->publicId || $movement->direction !== ($commitment->nature === CommitmentNature::Receivable ? MovementDirection::In : MovementDirection::Out) || $movement->origin !== ($commitment->nature === CommitmentNature::Receivable ? 'receipt' : 'payment')) {
            throw new InvalidFinancialData('Realization must match commitment, cash direction and organization.');
        }
        $commitment->balance()->requireRealization($movement->amount);
    }
}
