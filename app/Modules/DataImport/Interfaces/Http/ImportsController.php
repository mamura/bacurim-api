<?php

namespace App\Modules\DataImport\Interfaces\Http;

use App\Modules\DataImport\Application\ManageImports;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;

final class ImportsController
{
    private function ctx(Request $r): TenantContext
    {
        $c = $r->attributes->get(TenantContext::class);

        return $c instanceof TenantContext ? $c : throw new \LogicException('Tenant context required.');
    }

    public function upload(ImportRequest $r, ManageImports $use): JsonResponse
    {
        $file = $r->file('file');
        if (! $file instanceof UploadedFile) {
            throw new \LogicException('Validated upload missing.');
        }

        return response()->json(['data' => $use->upload($this->ctx($r), $file->getClientOriginalName(), $file->getContent(), $r->validated('idempotency_key'))], 201);
    }

    public function show(Request $r, string $organization, string $batch, ManageImports $use): JsonResponse
    {
        return response()->json(['data' => $use->read($this->ctx($r), $batch)]);
    }

    public function rows(ImportQueryRequest $r, string $organization, string $batch, ManageImports $use): JsonResponse
    {
        $v = $r->validated();
        $page = (int) ($v['page'] ?? 1);
        $per = (int) ($v['per_page'] ?? 20);
        $p = $use->rows($this->ctx($r), $batch, $page, $per);

        return JsonResource::collection(new LengthAwarePaginator($p->items, $p->total, $per, $page, ['path' => $r->getPathInfo(), 'query' => $v]))->response();
    }

    public function map(ImportRequest $r, string $organization, string $batch, ManageImports $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->map($this->ctx($r), $batch, (int) $v['version'], $v['mapping'], $v['idempotency_key'])]);
    }

    public function review(ImportRequest $r, string $organization, string $batch, string $row, ManageImports $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->review($this->ctx($r), $batch, $row, (int) $v['version'], $v['candidate'], (bool) ($v['accept_duplicate'] ?? false), $v['idempotency_key'])]);
    }

    public function confirm(ImportRequest $r, string $organization, string $batch, ManageImports $use): JsonResponse
    {
        $v = $r->validated();

        return response()->json(['data' => $use->confirm($this->ctx($r), $batch, (int) $v['version'], $v['idempotency_key'])]);
    }
}
