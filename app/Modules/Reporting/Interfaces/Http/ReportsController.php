<?php

namespace App\Modules\Reporting\Interfaces\Http;

use App\Modules\Reporting\Application\ReadFinancialReports;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Pagination\LengthAwarePaginator;

final class ReportsController
{
    private function ctx(ReportRequest $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function result(ReportRequest $r, ReadFinancialReports $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->result($this->ctx($r), $v['from'], $v['through'], array_intersect_key($v, array_flip(['category_public_id', 'nature'])), $v['compare_from'] ?? null, $v['compare_through'] ?? null)]);
    }

    public function cashFlow(ReportRequest $r, ReadFinancialReports $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->cashFlow($this->ctx($r), $v['from'], $v['through'], array_intersect_key($v, array_flip(['account_public_id'])))]);
    }

    public function resultSources(ReportRequest $r, ReadFinancialReports $use): JsonResponse
    {
        return $this->sources($r, $use, false);
    }

    public function cashSources(ReportRequest $r, ReadFinancialReports $use): JsonResponse
    {
        return $this->sources($r, $use, true);
    }

    private function sources(ReportRequest $r, ReadFinancialReports $use, bool $cash): JsonResponse
    {
        $v = $r->validated();
        $items = $use->sources($this->ctx($r), $v['from'], $v['through'], array_intersect_key($v, array_flip(['category_public_id', 'nature', 'account_public_id'])), $cash);
        $page = (int) ($v['page'] ?? 1);
        $per = (int) ($v['per_page'] ?? 20);

        return JsonResource::collection(new LengthAwarePaginator(array_slice($items, ($page - 1) * $per, $per), count($items), $per, $page, ['path' => $r->getPathInfo(), 'query' => $v]))->response();
    }
}
