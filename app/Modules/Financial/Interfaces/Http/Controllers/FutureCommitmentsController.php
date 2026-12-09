<?php

namespace App\Modules\Financial\Interfaces\Http\Controllers;

use App\Modules\Financial\Application\UseCases\ManageFutureCommitments;
use App\Modules\Financial\Interfaces\Http\Requests\FinancialHistoryRequest;
use App\Modules\Financial\Interfaces\Http\Requests\FutureCommitmentRequest;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class FutureCommitmentsController
{
    private function ctx(Request $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function schedule(FutureCommitmentRequest $r, string $organization, string $event, ManageFutureCommitments $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->schedule($this->ctx($r), $event, (int) $v['version'], $v['parts'] ?? [], $v['idempotency_key'], isset($v['count']) ? (int) $v['count'] : null, $v['first_due_date'] ?? null)], 201);
    }

    public function showSchedule(Request $r, string $organization, string $schedule, ManageFutureCommitments $use): JsonResponse
    {
        return response()->json(['data' => $use->readSchedule($this->ctx($r), $schedule)]);
    }

    public function changeSchedule(FutureCommitmentRequest $r, string $organization, string $schedule, ManageFutureCommitments $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->changeSchedule($this->ctx($r), $schedule, $v['parts'], $v['reason'], $v['idempotency_key'])]);
    }

    public function createRecurrence(FutureCommitmentRequest $r, ManageFutureCommitments $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->createRecurrence($this->ctx($r), array_intersect_key($v, array_flip(['template', 'starts_on', 'frequency', 'interval'])), $v['idempotency_key'])], 201);
    }

    public function showRecurrence(Request $r, string $organization, string $recurrence, ManageFutureCommitments $use): JsonResponse
    {
        return response()->json(['data' => $use->readRecurrence($this->ctx($r), $recurrence)]);
    }

    public function recurrences(FinancialHistoryRequest $r, ManageFutureCommitments $use): JsonResponse
    {
        $q = $r->financialQuery();
        $p = $use->list($this->ctx($r), $q);

        return JsonResource::collection(new LengthAwarePaginator($p->items, $p->total, $q->perPage, $q->page, ['path' => $r->getPathInfo(), 'query' => $r->validated()]))->response();
    }

    public function generate(FutureCommitmentRequest $r, string $organization, string $recurrence, ManageFutureCommitments $use): JsonResponse
    {
        return response()->json(['data' => ['generated' => $use->generate($this->ctx($r), $recurrence)]]);
    }

    public function changeRecurrence(FutureCommitmentRequest $r, string $organization, string $recurrence, ManageFutureCommitments $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->changeRecurrence($this->ctx($r), $recurrence, (int) $v['version'], $v['from_date'], $v['template'], $v['reason'], $v['idempotency_key'])]);
    }

    public function terminate(FutureCommitmentRequest $r, string $organization, string $recurrence, ManageFutureCommitments $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->terminate($this->ctx($r), $recurrence, (int) $v['version'], $v['idempotency_key'])]);
    }
}
