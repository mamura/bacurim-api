<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\Persistence\OwnerDistributionStore;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Domain\ValueObjects\Money;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class EloquentOwnerDistributionStore implements OwnerDistributionStore
{
    public function __construct(private FinancialIds $ids, private FinancialClock $clock, private FinancialStorage $storage) {}

    public function create(TenantContext $context, array $data): array
    {
        $a = DB::table('financial_accounts')->where('organization_id', $context->organizationId)->where('public_id', FinancialText::uuid($data['account_public_id']))->first() ?? $this->missing();
        if ($a->status !== 'active') {
            $this->conflict('financial.account_inactive');
        }$amount = new Money($data['amount']);
        $amount->requirePositive();
        new FinancialDate($data['effective_date']);

        return $this->write($context, (string) $a->public_id, $amount->amount, $data['effective_date'], FinancialText::name($data['recipient']), FinancialText::name($data['reason']), null);
    }

    public function reverse(TenantContext $context, string $id, string $date, string $reason): array
    {
        $old = $this->find($context, $id) ?? $this->missing();
        if ($old['reverses_public_id'] !== null || DB::table('financial_owner_distributions')->where('organization_id', $context->organizationId)->where('reverses_public_id', $id)->exists()) {
            $this->conflict('financial.already_reversed');
        }new FinancialDate($date);

        return $this->write($context, $old['account_public_id'], $old['amount'], $date, $old['recipient'], FinancialText::name($reason), $id);
    }

    public function find(TenantContext $context, string $id): ?array
    {
        FinancialText::uuid($id);
        $r = DB::table('financial_owner_distributions')->where('organization_id', $context->organizationId)->where('public_id', $id)->first();

        return $r === null ? null : $this->fields((array) $r);
    }

    public function page(TenantContext $context, FinancialQuery $query): FinancialPage
    {
        $query->assertAllowed([], ['created_at']);
        $q = DB::table('financial_owner_distributions')->where('organization_id', $context->organizationId);
        $total = (clone $q)->count();

        return new FinancialPage($q->orderBy('id')->offset(($query->page - 1) * $query->perPage)->limit($query->perPage)->get()->map(fn ($r) => $this->fields((array) $r))->all(), $total);
    }

    /** @return array<string,mixed> */
    private function write(TenantContext $ctx, string $account, string $amount, string $date, string $recipient, string $reason, ?string $reverses): array
    {
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Authorized transaction required.');
        }$now = $this->clock->now();
        $id = $this->ids->generate();
        $movement = $this->ids->generate();
        $row = ['organization_id' => $ctx->organizationId, 'public_id' => $id, 'movement_public_id' => $movement, 'account_public_id' => $account, 'amount' => $amount, 'currency' => 'BRL', 'effective_date' => $date, 'recipient' => $recipient, 'reason' => $reason, 'reverses_public_id' => $reverses, 'created_by' => $ctx->actorPublicId, 'created_at' => $now->format('Y-m-d H:i:s.uP')];
        DB::table('financial_owner_distributions')->insert($row);
        DB::table('financial_movements')->insert(['organization_id' => $ctx->organizationId, 'public_id' => $movement, 'account_public_id' => $account, 'direction' => $reverses === null ? 'out' : 'in', 'amount' => $amount, 'currency' => 'BRL', 'effective_date' => $date, 'origin' => $reverses === null ? 'distribution' : 'distribution_return', 'source_public_id' => $id, 'reason' => $reason, 'created_by' => $ctx->actorPublicId, 'created_at' => $row['created_at']]);
        $result = $this->fields($row);
        $this->storage->audit($ctx, 'distribution', $id, null, $result, $now);

        return $result;
    }

    /** @param array<string,mixed> $r
     * @return array<string,mixed> */
    private function fields(array $r): array
    {
        $r['created_at'] = (new \DateTimeImmutable((string) $r['created_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\\TH:i:s.u\\Z');

        return array_intersect_key($r, array_flip(['public_id', 'movement_public_id', 'account_public_id', 'amount', 'currency', 'effective_date', 'recipient', 'reason', 'reverses_public_id', 'created_by', 'created_at']));
    }

    private function missing(): never
    {
        throw new ApplicationFailure(FailureKind::NotFound, 'financial.not_found', 'Financial resource not found.');
    }

    private function conflict(string $code): never
    {
        throw new ApplicationFailure(FailureKind::Conflict, $code, 'Distribution cannot be recorded in its current state.');
    }
}
