<?php

namespace App\Modules\Financial\Interfaces\Http\Controllers;

use App\Modules\Financial\Application\Data\CreateEconomicEventInput;
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\UseCases\QueryFinancialRealizations;
use App\Modules\Financial\Application\UseCases\RegisterFinancialRealization;
use App\Modules\Financial\Application\UseCases\RegisterImmediateEconomicEvent;
use App\Modules\Financial\Domain\CommitmentNature;
use App\Modules\Financial\Domain\EconomicNature;
use App\Modules\Financial\Interfaces\Http\Requests\ImmediateEventWriteRequest;
use App\Modules\Financial\Interfaces\Http\Requests\RealizationListRequest;
use App\Modules\Financial\Interfaces\Http\Requests\RealizationWriteRequest;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class FinancialRealizationsController
{
    private function context(Request $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function receipt(RealizationWriteRequest $r, string $organization, string $commitment, RegisterFinancialRealization $use): JsonResponse
    {
        return $this->write($r, $commitment, $use, CommitmentNature::Receivable);
    }

    public function payment(RealizationWriteRequest $r, string $organization, string $commitment, RegisterFinancialRealization $use): JsonResponse
    {
        return $this->write($r, $commitment, $use, CommitmentNature::Payable);
    }

    private function write(RealizationWriteRequest $r, string $id, RegisterFinancialRealization $use, CommitmentNature $nature): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->execute($this->context($r), $id, new RealizationInput($v['account_public_id'], $v['amount'], $v['effective_date'], (int) $v['version'], $v['idempotency_key']), $nature)], 201);
    }

    public function show(Request $r, string $organization, string $realization, QueryFinancialRealizations $use): JsonResponse
    {
        return response()->json(['data' => $use->read($this->context($r), $realization)]);
    }

    public function index(RealizationListRequest $r, QueryFinancialRealizations $use): JsonResponse
    {
        return $this->listing($r, $use);
    }

    public function forCommitment(RealizationListRequest $r, string $organization, string $commitment, QueryFinancialRealizations $use): JsonResponse
    {
        return $this->listing($r, $use, $commitment);
    }

    private function listing(RealizationListRequest $r, QueryFinancialRealizations $use, ?string $id = null): JsonResponse
    {
        $q = $r->financialQuery();
        $p = $use->list($this->context($r), $q, $id);
        $paginator = new LengthAwarePaginator($p->items, $p->total, $q->perPage, $q->page, ['path' => $r->getPathInfo(), 'query' => $r->validated()]);

        return JsonResource::collection($paginator)->response();
    }

    public function immediate(ImmediateEventWriteRequest $r, RegisterImmediateEconomicEvent $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->execute($this->context($r), new CreateEconomicEventInput($v['description'], EconomicNature::from($v['nature']), $v['amount'], $v['competence_date'], $v['category_public_id'], $v['commitment']['due_date'], $v['commitment']['expected_amount'] ?? null, $v['currency'] ?? 'BRL'), $v['settlement']['account_public_id'], $v['settlement']['effective_date'], $v['idempotency_key'])], 201);
    }
}
