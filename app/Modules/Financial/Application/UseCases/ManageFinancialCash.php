<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountLedger;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialMovementRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialTransferRepository;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\FinancialCommand;
use App\Modules\Financial\Application\FinancialOperation;
use App\Modules\Financial\Domain\Entities\FinancialTransfer;
use App\Modules\Financial\Domain\FinancialStatus;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialIdentity;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class ManageFinancialCash
{
    public function __construct(private FinancialAccountRepository $accounts, private FinancialTransferRepository $transfers, private FinancialMovementRepository $movements, private FinancialAccountLedger $ledger, private FinancialCommand $commands, private FinancialOperation $operation, private FinancialClock $clock, private FinancialIds $ids) {}

    /** @return array<string,mixed> */
    public function transfer(TenantContext $ctx, string $source, string $destination, string $amount, string $date, string $key): array
    {
        return $this->commands->run($ctx, $key, 'transfer', [$source, $destination, $amount, $date], function () use ($ctx, $source, $destination, $amount, $date) {
            $a = $this->accounts->find($ctx, $source) ?? $this->operation->missing();
            $b = $this->accounts->find($ctx, $destination) ?? $this->operation->missing();
            if ($a->status !== FinancialStatus::Active || $b->status !== FinancialStatus::Active) {
                $this->operation->conflict('financial.account_inactive', 'Active transfer accounts are required.');
            }$now = $this->clock->now();

            return $this->transfers->save($ctx, new FinancialTransfer(new FinancialIdentity(null, $this->ids->generate(), $ctx->organizationId, 0, $now, $now), $a, $b, new Money($amount), new FinancialDate($date), $ctx->actorPublicId));
        });
    }

    /** @return array<string,mixed> */
    public function initialize(TenantContext $ctx, string $account, string $amount, MovementDirection $direction, string $date, string $reason, string $key): array
    {
        return $this->commands->run($ctx, $key, 'opening', [$account, $amount, $direction->value, $date, $reason], fn () => $this->ledger->initialize($ctx, $account, new Money($amount), $direction, new FinancialDate($date), FinancialText::name($reason)));
    }

    /** @return array<string,mixed> */
    public function readTransfer(TenantContext $ctx, string $id): array
    {
        return $this->operation->run($ctx, false, fn () => $this->transfers->find($ctx, $id) ?? $this->operation->missing());
    }

    /** @return FinancialPage<array<string,mixed>> */
    public function listTransfers(TenantContext $ctx, FinancialQuery $query): FinancialPage
    {
        return $this->operation->run($ctx, false, fn () => $this->transfers->page($ctx, $query));
    }

    /** @return array<string,mixed> */
    public function readMovement(TenantContext $ctx, string $id): array
    {
        return $this->operation->run($ctx, false, fn () => $this->movements->find($ctx, $id) ?? $this->operation->missing());
    }

    /** @return FinancialPage<array<string,mixed>> */
    public function listMovements(TenantContext $ctx, FinancialQuery $query, ?string $account = null): FinancialPage
    {
        return $this->operation->run($ctx, false, function () use ($ctx, $query, $account) {
            if ($account !== null) {
                $this->accounts->find($ctx, $account) ?? $this->operation->missing();
                $query = new FinancialQuery($query->page, $query->perPage, [...$query->filters, 'account_public_id' => $account], $query->sort);
            }

            return $this->movements->page($ctx, $query);
        });
    }
}
