<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialRealizationRepository;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Domain\ValueObjects\FinancialText;
use App\Modules\Financial\Infrastructure\Persistence\FinancialStorage;
use App\Modules\Financial\Infrastructure\Persistence\LedgerFields;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final readonly class EloquentFinancialRealizationRepository implements FinancialRealizationRepository
{
    public function __construct(private FinancialStorage $storage) {}

    public function find(TenantContext $context, string $publicId): ?array
    {
        FinancialText::uuid($publicId);

        return $this->storage->guard(function () use ($context, $publicId) {
            $r = DB::table('financial_realizations')->where('organization_id', $context->organizationId)->where('public_id', strtolower($publicId))->first();

            return $r === null ? null : $this->map($context, (array) $r);
        });
    }

    public function page(TenantContext $context, FinancialQuery $query): FinancialPage
    {
        $query->assertAllowed(['commitment_public_id', 'effective_from', 'effective_to'], ['effective_date', 'amount', 'created_at']);

        return $this->storage->guard(function () use ($context, $query) {
            $q = DB::table('financial_realizations')->where('organization_id', $context->organizationId);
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

            return new FinancialPage($q->orderBy('id')->offset(($query->page - 1) * $query->perPage)->limit($query->perPage)->get()->map(fn ($r) => $this->map($context, (array) $r))->all(), $total);
        });
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function map(TenantContext $context, array $row): array
    {
        return [...LedgerFields::realization($row), 'reversed' => DB::table('financial_movements')->where('organization_id', $context->organizationId)->where('reverses_public_id', $row['movement_public_id'])->exists()];
    }
}
