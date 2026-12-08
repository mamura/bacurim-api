<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialMovementRepository;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\ValueObjects\FinancialDate;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\Modules\Financial\Infrastructure\Persistence\LedgerFields;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class EloquentFinancialMovementRepository implements FinancialMovementRepository
{
    public function __construct(private FinancialStorage $storage) {}

    public function find(TenantContext $context, string $publicId): ?array
    {
        FinancialText::uuid($publicId);

        return $this->storage->guard(function () use ($context, $publicId) {
            $r = DB::table('financial_movements')->where('organization_id', $context->organizationId)->where('public_id', strtolower($publicId))->first();

            return $r === null ? null : LedgerFields::movement((array) $r);
        });
    }

    public function page(TenantContext $context, FinancialQuery $query): FinancialPage
    {
        $query->assertAllowed(['account_public_id', 'direction', 'origin', 'effective_from', 'effective_to', 'source_public_id'], ['effective_date', 'amount', 'created_at']);

        return $this->storage->guard(function () use ($context, $query) {
            $q = DB::table('financial_movements')->where('organization_id', $context->organizationId);
            foreach ($query->filters as $k => $v) {
                if ($k === 'effective_from') {
                    $q->where('effective_date', '>=', $v);
                } elseif ($k === 'effective_to') {
                    $q->where('effective_date', '<=', $v);
                } else {
                    $q->where($k, $v);
                }
            }
            $total = (clone $q)->count();
            foreach (explode(',', $query->sort) as $s) {
                $q->orderBy(ltrim($s, '-'), str_starts_with($s, '-') ? 'desc' : 'asc');
            }

            return new FinancialPage($q->orderBy('id')->offset(($query->page - 1) * $query->perPage)->limit($query->perPage)->get()->map(fn ($r) => LedgerFields::movement((array) $r))->all(), $total);
        });
    }

    public function position(TenantContext $context, string $accountPublicId, ?string $throughDate = null): array
    {
        FinancialText::uuid($accountPublicId);
        if ($throughDate !== null) {
            new FinancialDate($throughDate);
        }

        return $this->storage->guard(function () use ($context, $accountPublicId, $throughDate) {
            $q = DB::table('financial_movements')->where('organization_id', $context->organizationId)->where('account_public_id', $accountPublicId);
            if ($throughDate !== null) {
                $q->where('effective_date', '<=', $throughDate);
            }
            $value = $q->selectRaw("COALESCE(SUM(CASE WHEN direction='in' THEN amount ELSE -amount END),0)::text AS balance")->value('balance');

            return ['balance' => str_contains((string) $value, '.') ? (string) $value : (string) $value.'.00', 'currency' => 'BRL', 'source' => 'ledger'];
        });
    }
}
