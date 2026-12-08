<?php

namespace App\Modules\Financial\Application\UseCases;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialRealizationRepository;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\FinancialOperation;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class QueryFinancialRealizations
{
    public function __construct(private FinancialRealizationRepository $rows, private FinancialCommitmentRepository $commitments, private FinancialOperation $operation) {}

    /** @return array<string,mixed> */
    public function read(TenantContext $ctx, string $id): array
    {
        return $this->operation->run($ctx, false, fn () => $this->rows->find($ctx, $id) ?? $this->operation->missing());
    }

    /** @return FinancialPage<array<string,mixed>> */
    public function list(TenantContext $ctx, FinancialQuery $query, ?string $commitment = null): FinancialPage
    {
        return $this->operation->run($ctx, false, function () use ($ctx, $query, $commitment) {
            if ($commitment !== null) {
                $this->commitments->find($ctx, $commitment) ?? $this->operation->missing();
                $query = new FinancialQuery($query->page, $query->perPage, [...$query->filters, 'commitment_public_id' => $commitment], $query->sort);
            }

            return $this->rows->page($ctx, $query);
        });
    }
}
