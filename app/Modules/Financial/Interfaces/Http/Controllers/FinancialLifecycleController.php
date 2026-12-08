<?php

namespace App\Modules\Financial\Interfaces\Http\Controllers;

use App\Modules\Financial\Application\UseCases\ManageFinancialLifecycle;
use App\Modules\Financial\Interfaces\Http\Requests\FinancialHistoryRequest;
use App\Modules\Financial\Interfaces\Http\Requests\LifecycleWriteRequest;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class FinancialLifecycleController
{
    private function context(Request $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function adjust(LifecycleWriteRequest $r, string $organization, string $commitment, ManageFinancialLifecycle $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->adjust($this->context($r), $commitment, (int) $v['version'], $v['valid_amount'], $v['due_date'] ?? null, $v['reason'], $v['idempotency_key'])]);
    }

    public function cancelCommitment(LifecycleWriteRequest $r, string $organization, string $commitment, ManageFinancialLifecycle $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->cancelCommitment($this->context($r), $commitment, (int) $v['version'], $v['reason'], $v['idempotency_key'])]);
    }

    public function cancelEvent(LifecycleWriteRequest $r, string $organization, string $event, ManageFinancialLifecycle $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->cancelEvent($this->context($r), $event, (int) $v['version'], $v['reason'], $v['idempotency_key'])]);
    }

    public function reverse(LifecycleWriteRequest $r, string $organization, string $movement, ManageFinancialLifecycle $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->reverse($this->context($r), $movement, $v['effective_date'], $v['reason'], $v['idempotency_key'])], 201);
    }

    public function commitmentHistory(FinancialHistoryRequest $r, string $organization, string $commitment, ManageFinancialLifecycle $use): JsonResponse
    {
        return $this->history($r, $use, 'commitment', $commitment);
    }

    public function eventHistory(FinancialHistoryRequest $r, string $organization, string $event, ManageFinancialLifecycle $use): JsonResponse
    {
        return $this->history($r, $use, 'event', $event);
    }

    private function history(FinancialHistoryRequest $r, ManageFinancialLifecycle $use, string $type, string $id): JsonResponse
    {
        $q = $r->financialQuery();
        $p = $use->history($this->context($r), $type, $id, $q);

        return JsonResource::collection(new LengthAwarePaginator($p->items, $p->total, $q->perPage, $q->page, ['path' => $r->getPathInfo(), 'query' => $r->validated()]))->response();
    }
}
