<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Contracts\FinancialCalendar;
use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountLedger;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialMovementRepository;
use App\Modules\Financial\Application\Data\AccountPosition;
use App\Modules\Financial\Application\FinancialOperation;
use App\Modules\Financial\Domain\ValueObjects\SignedBalance;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class GetFinancialAccountPosition
{
    public function __construct(private ManageFinancialAccounts $accounts, private FinancialClock $clock, private FinancialCalendar $calendar, private FinancialMovementRepository $movements, private FinancialAccountLedger $ledger, private FinancialOperation $operation) {}

    public function execute(TenantContext $context, string $publicId): AccountPosition
    {
        return $this->operation->run($context, false, function () use ($context, $publicId) {
            $account = $this->accounts->read($context, $publicId);
            $opening = $this->ledger->opening($context, $publicId);
            $today = $this->calendar->today($context);
            if ($opening === null || (string) $opening['effective_date'] > $today->value) {
                return new AccountPosition($account->identity->publicId, 'BRL', null, $this->clock->now(), 'unavailable');
            }
            $position = $this->movements->position($context, $publicId, $today->value);

            return new AccountPosition($account->identity->publicId, 'BRL', new SignedBalance($position['balance']), $this->clock->now(), 'ledger');
        });
    }
}
