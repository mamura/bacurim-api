<?php

namespace App\Modules\Financial\Interfaces\Http\Controllers;

use App\Modules\Financial\Application\Contracts\FinancialCalendar;
use App\Modules\Financial\Application\Data\FinancialPage;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\UseCases\GetFinancialAccountPosition;
use App\Modules\Financial\Application\UseCases\ManageFinancialCash;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\Financial\Interfaces\Http\Requests\FinancialCashWriteRequest;
use App\Modules\Financial\Interfaces\Http\Requests\FinancialMovementListRequest;
use App\Modules\Financial\Interfaces\Http\Requests\FinancialTransferListRequest;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class FinancialCashController
{
    private function context(Request $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function transfer(FinancialCashWriteRequest $r, ManageFinancialCash $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->transfer($this->context($r), $v['source_account_public_id'], $v['destination_account_public_id'], $v['amount'], $v['effective_date'], $v['idempotency_key'])], 201);
    }

    public function opening(FinancialCashWriteRequest $r, string $organization, string $account, ManageFinancialCash $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->initialize($this->context($r), $account, $v['amount'], MovementDirection::from($v['direction']), $v['effective_date'], $v['reason'], $v['idempotency_key'])], 201);
    }

    public function balance(Request $r, string $organization, string $account, GetFinancialAccountPosition $use, FinancialCalendar $calendar): JsonResponse
    {
        $ctx = $this->context($r);
        $p = $use->execute($ctx, $account);

        return response()->json(['data' => ['account_public_id' => $p->accountPublicId, 'balance' => $p->balance?->amount, 'currency' => $p->currency, 'source' => $p->source, 'reference_date' => $calendar->today($ctx)->value, 'as_of' => $p->asOf->format('Y-m-d\TH:i:s.u\Z')]]);
    }

    public function transfers(FinancialTransferListRequest $r, ManageFinancialCash $use): JsonResponse
    {
        $q = $r->financialQuery();

        return $this->page($r, $q, $use->listTransfers($this->context($r), $q));
    }

    public function showTransfer(Request $r, string $organization, string $transfer, ManageFinancialCash $use): JsonResponse
    {
        return response()->json(['data' => $use->readTransfer($this->context($r), $transfer)]);
    }

    public function movements(FinancialMovementListRequest $r, ManageFinancialCash $use): JsonResponse
    {
        return $this->movementList($r, $use);
    }

    public function accountMovements(FinancialMovementListRequest $r, string $organization, string $account, ManageFinancialCash $use): JsonResponse
    {
        return $this->movementList($r, $use, $account);
    }

    private function movementList(FinancialMovementListRequest $r, ManageFinancialCash $use, ?string $account = null): JsonResponse
    {
        $q = $r->financialQuery();

        return $this->page($r, $q, $use->listMovements($this->context($r), $q, $account));
    }

    public function showMovement(Request $r, string $organization, string $movement, ManageFinancialCash $use): JsonResponse
    {
        return response()->json(['data' => $use->readMovement($this->context($r), $movement)]);
    }

    /** @param FinancialPage<array<string,mixed>> $p */
    private function page(Request $r, FinancialQuery $q, FinancialPage $p): JsonResponse
    {
        return JsonResource::collection(new LengthAwarePaginator($p->items, $p->total, $q->perPage, $q->page, ['path' => $r->getPathInfo(), 'query' => $r->query()]))->response();
    }
}
