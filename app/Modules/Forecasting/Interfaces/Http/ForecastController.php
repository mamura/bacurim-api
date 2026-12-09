<?php

namespace App\Modules\Forecasting\Interfaces\Http;

use App\Modules\Forecasting\Application\ReadFinancialForecast;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class ForecastController
{
    private function ctx(ForecastRequest $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function show(ForecastRequest $r, ReadFinancialForecast $use): JsonResponse
    {
        return response()->json(['data' => $use->execute($this->ctx($r))]);
    }

    public function sources(ForecastRequest $r, string $organization, string $month, ReadFinancialForecast $use): JsonResponse
    {
        $v = $r->validated();
        $p = (int) ($v['page'] ?? 1);
        $per = (int) ($v['per_page'] ?? 20);
        $items = $use->sources($this->ctx($r), $month);

        return JsonResource::collection(new LengthAwarePaginator(array_slice($items, ($p - 1) * $per, $per), count($items), $per, $p, ['path' => $r->getPathInfo(), 'query' => $v]))->response();
    }
}
