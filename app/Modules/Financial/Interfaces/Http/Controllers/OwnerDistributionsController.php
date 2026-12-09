<?php

namespace App\Modules\Financial\Interfaces\Http\Controllers;

use App\Modules\Financial\Application\UseCases\ManageOwnerDistributions;
use App\Modules\Financial\Interfaces\Http\Requests\FinancialHistoryRequest;
use App\Modules\Financial\Interfaces\Http\Requests\LifecycleWriteRequest;
use App\Modules\Financial\Interfaces\Http\Requests\OwnerDistributionRequest;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class OwnerDistributionsController
{
    private function ctx(Request $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function store(OwnerDistributionRequest $r, ManageOwnerDistributions $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->create($this->ctx($r), array_intersect_key($v, array_flip(['account_public_id', 'amount', 'effective_date', 'recipient', 'reason'])), $v['idempotency_key'])], 201);
    }

    public function reverse(LifecycleWriteRequest $r, string $organization, string $distribution, ManageOwnerDistributions $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->reverse($this->ctx($r), $distribution, $v['effective_date'], $v['reason'], $v['idempotency_key'])], 201);
    }

    public function show(Request $r, string $organization, string $distribution, ManageOwnerDistributions $use): JsonResponse
    {
        return response()->json(['data' => $use->read($this->ctx($r), $distribution)]);
    }

    public function index(FinancialHistoryRequest $r, ManageOwnerDistributions $use): JsonResponse
    {
        $q = $r->financialQuery();
        $p = $use->list($this->ctx($r), $q);

        return JsonResource::collection(new LengthAwarePaginator($p->items, $p->total, $q->perPage, $q->page, ['path' => $r->getPathInfo(), 'query' => $r->validated()]))->response();
    }
}
