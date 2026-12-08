<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialAccountLedger;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class EloquentFinancialAccountLedger implements FinancialAccountLedger
{
    public function __construct(private FinancialStorage $storage, private FinancialClock $clock, private FinancialIds $ids) {}

    public function initialize(TenantContext $context, string $account, Money $amount, MovementDirection $direction, FinancialDate $date, string $reason): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Authorized transaction required.');
        }

        return $this->storage->guard(fn () => DB::transaction(function () use ($context, $account, $amount, $direction, $date, $reason) {
            FinancialText::uuid($account);
            $a = DB::table('financial_accounts')->where('organization_id', $context->organizationId)->where('public_id', $account)->lockForUpdate()->first() ?? throw new ApplicationFailure(FailureKind::NotFound, 'financial.not_found', 'Financial resource not found.');
            if ($a->status !== 'active') {
                throw new ApplicationFailure(FailureKind::Conflict, 'financial.account_inactive', 'An active account is required.');
            }
            if ($this->opening($context, $account) !== null) {
                throw new ApplicationFailure(FailureKind::Conflict, 'financial.opening_exists', 'Account opening was already initialized.');
            }
            $earliest = DB::table('financial_movements')->where('organization_id', $context->organizationId)->where('account_public_id', $account)->min('effective_date');
            if ($earliest !== null && $date->value > (string) $earliest) {
                throw new ApplicationFailure(FailureKind::Conflict, 'financial.opening_date', 'Opening date must not be later than the first recorded cash movement.');
            }
            $now = $this->clock->now();
            $id = $this->ids->generate();
            $movement = $amount->minor === 0 ? null : $this->ids->generate();
            $row = ['organization_id' => $context->organizationId, 'public_id' => $id, 'account_public_id' => $account, 'movement_public_id' => $movement, 'amount' => $amount->amount, 'currency' => 'BRL', 'direction' => $direction->value, 'effective_date' => $date->value, 'reason' => FinancialText::name($reason), 'created_by' => $context->actorPublicId, 'created_at' => $now->format('Y-m-d H:i:s.uP')];
            DB::table('financial_account_openings')->insert($row);
            if ($movement !== null) {
                DB::table('financial_movements')->insert(['organization_id' => $context->organizationId, 'public_id' => $movement, 'account_public_id' => $account, 'direction' => $direction->value, 'amount' => $amount->amount, 'currency' => 'BRL', 'effective_date' => $date->value, 'origin' => 'opening', 'source_public_id' => $id, 'reason' => $row['reason'], 'created_by' => $context->actorPublicId, 'created_at' => $row['created_at']]);
            }
            $result = array_intersect_key($row, array_flip(['public_id', 'account_public_id', 'movement_public_id', 'amount', 'currency', 'direction', 'effective_date', 'reason', 'created_by', 'created_at']));
            $result['created_at'] = $now->format('Y-m-d\\TH:i:s.u\\Z');
            $this->storage->audit($context, 'opening', $id, null, $result, $now);

            return $result;
        }));
    }

    public function opening(TenantContext $context, string $account): ?array
    {
        FinancialText::uuid($account);
        $r = DB::table('financial_account_openings')->where('organization_id', $context->organizationId)->where('account_public_id', $account)->first();
        if ($r === null) {
            return null;
        }$row = (array) $r;
        $row['created_at'] = (new \DateTimeImmutable((string) $r->created_at))->format('Y-m-d\TH:i:s.u\Z');

        return array_intersect_key($row, array_flip(['public_id', 'account_public_id', 'movement_public_id', 'amount', 'currency', 'direction', 'effective_date', 'reason', 'created_by', 'created_at']));
    }
}
