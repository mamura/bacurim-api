<?php

namespace App\Modules\Financial\Domain\ValueObjects;

use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;

final readonly class CommitmentBalance
{
    public function __construct(public Money $validAmount, public Money $realizedAmount, public bool $cancelled = false)
    {
        if ($realizedAmount->minor > $validAmount->minor) {
            throw new InvalidFinancialData('Valid amount cannot be lower than recognized realizations.');
        }
    }

    public function pending(): Money
    {
        return $this->cancelled ? new Money('0') : $this->validAmount->minus($this->realizedAmount);
    }

    public function status(): string
    {
        return $this->cancelled ? 'cancelled' : ($this->pending()->minor === 0 ? 'realized' : ($this->realizedAmount->minor > 0 ? 'partially_realized' : 'pending'));
    }

    public function temporalStatus(FinancialDate $due, FinancialDate $today): ?string
    {
        return $this->pending()->minor === 0 ? null : ($due->value < $today->value ? 'overdue' : 'upcoming');
    }

    public function requireRealization(Money $amount): void
    {
        $amount->requirePositive();
        if ($this->cancelled || $amount->minor > $this->pending()->minor) {
            throw new InvalidFinancialData('Realization must not exceed an active pending balance.');
        }
    }
}
