<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\FinancialIds;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialTransferRepository;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\Entities\FinancialTransfer;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class EloquentFinancialTransferRepository implements FinancialTransferRepository
{
    public function __construct(private FinancialStorage $storage, private FinancialIds $ids) {}

    public function save(TenantContext $context, FinancialTransfer $transfer): array
    {
        $this->storage->assertScope($context, $transfer->identity);
        if (DB::transactionLevel() < 1) {
            throw new \LogicException('Authorized transaction required.');
        }

        return $this->storage->guard(fn () => DB::transaction(function () use ($context, $transfer) {
            foreach ([$transfer->source, $transfer->destination] as $account) {
                $a = DB::table('financial_accounts')->where('organization_id', $context->organizationId)->where('public_id', $account->identity->publicId)->lockForUpdate()->first();
                if ($a === null) {
                    throw new ApplicationFailure(FailureKind::NotFound, 'financial.not_found', 'Financial resource not found.');
                }if ($a->status !== 'active') {
                    throw new ApplicationFailure(FailureKind::Conflict, 'financial.account_inactive', 'Active transfer accounts are required.');
                }
            }
            $now = $transfer->identity->createdAt->format('Y-m-d H:i:s.uP');
            $out = $this->ids->generate();
            $in = $this->ids->generate();
            $row = ['organization_id' => $context->organizationId, 'public_id' => $transfer->identity->publicId, 'source_account_public_id' => $transfer->source->identity->publicId, 'destination_account_public_id' => $transfer->destination->identity->publicId, 'out_movement_public_id' => $out, 'in_movement_public_id' => $in, 'amount' => $transfer->amount->amount, 'currency' => 'BRL', 'effective_date' => $transfer->effectiveDate->value, 'created_by' => $context->actorPublicId, 'created_at' => $now];
            DB::table('financial_transfers')->insert($row);
            foreach ([[$out, $transfer->source->identity->publicId, 'out'], [$in, $transfer->destination->identity->publicId, 'in']] as [$id,$account,$direction]) {
                DB::table('financial_movements')->insert(['organization_id' => $context->organizationId, 'public_id' => $id, 'account_public_id' => $account, 'direction' => $direction, 'amount' => $transfer->amount->amount, 'currency' => 'BRL', 'effective_date' => $transfer->effectiveDate->value, 'origin' => 'transfer', 'source_public_id' => $transfer->identity->publicId, 'created_by' => $context->actorPublicId, 'created_at' => $now]);
            }
            $result = $this->fields($row);
            $this->storage->audit($context, 'transfer', $transfer->identity->publicId, null, $result, $transfer->identity->createdAt);

            return $result;
        }));
    }

    public function find(TenantContext $context, string $publicId): ?array
    {
        FinancialText::uuid($publicId);
        $r = DB::table('financial_transfers')->where('organization_id', $context->organizationId)->where('public_id', strtolower($publicId))->first();

        return $r === null ? null : $this->fields((array) $r);
    }

    public function page(TenantContext $context, FinancialQuery $query): FinancialPage
    {
        $query->assertAllowed(['source_account_public_id', 'destination_account_public_id', 'effective_from', 'effective_to'], ['effective_date', 'amount', 'created_at']);
        $q = DB::table('financial_transfers')->where('organization_id', $context->organizationId);
        foreach ($query->filters as $k => $v) {
            if ($k === 'effective_from') {
                $q->where('effective_date', '>=', $v);
            } elseif ($k === 'effective_to') {
                $q->where('effective_date', '<=', $v);
            } else {
                $q->where($k, $v);
            }
        }$total = (clone $q)->count();
        foreach (explode(',', $query->sort) as $s) {
            $q->orderBy(ltrim($s, '-'), str_starts_with($s, '-') ? 'desc' : 'asc');
        }

        return new FinancialPage($q->orderBy('id')->offset(($query->page - 1) * $query->perPage)->limit($query->perPage)->get()->map(fn ($r) => $this->fields((array) $r))->all(), $total);
    }

    /**
     * @param  array<string,mixed>  $r
     * @return array<string,mixed>
     */
    private function fields(array $r): array
    {
        $r['created_at'] = (new \DateTimeImmutable((string) $r['created_at']))->format('Y-m-d\TH:i:s.u\Z');

        return array_intersect_key($r, array_flip(['public_id', 'source_account_public_id', 'destination_account_public_id', 'out_movement_public_id', 'in_movement_public_id', 'amount', 'currency', 'effective_date', 'created_by', 'created_at']));
    }
}
