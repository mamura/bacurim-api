<?php

namespace App\Modules\Financial\Domain\ValueObjects;

use App\Modules\Financial\Domain\Exceptions\InvalidFinancialData;

/** Ledger sums can be negative and exceed the precision of an individual movement. Never cast to float. */
final readonly class SignedBalance
{
    public string $amount;

    public string $currency;

    public function __construct(string $amount)
    {
        if (! preg_match('/^-?(0|[1-9][0-9]*)\.[0-9]{2}$/D', $amount)) {
            throw new InvalidFinancialData('An exact signed ledger balance is required.');
        }$this->amount = $amount === '-0.00' ? '0.00' : $amount;
        $this->currency = 'BRL';
    }
}
