<?php

namespace App\Modules\DataImport\Infrastructure\Persistence;

use App\Modules\DataImport\Application\Contracts\ImportStore;
use App\Modules\DataImport\Application\Data\ImportPage;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class EloquentImportStore implements ImportStore
{
    public function create(TenantContext $context, string $filename, string $hash, array $file): array
    {
        $id = (string) Str::uuid();
        DB::table('data_import_batches')->insert(['organization_id' => $context->organizationId, 'public_id' => $id, 'filename' => mb_substr(basename(str_replace('\\', '/', $filename)), 0, 120), 'file_hash' => $hash, 'columns' => json_encode($file['columns'], JSON_THROW_ON_ERROR), 'status' => 'uploaded', 'version' => 1, 'created_by' => $context->actorPublicId, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
        foreach ($file['rows'] as $i => $row) {
            DB::table('data_import_rows')->insert(['organization_id' => $context->organizationId, 'public_id' => (string) Str::uuid(), 'batch_public_id' => $id, 'row_number' => $file['row_numbers'][$i], 'raw' => json_encode($row, JSON_THROW_ON_ERROR), 'errors' => '[]', 'operation_key' => (string) Str::uuid(), 'status' => 'unmapped']);
        }

        return $this->batch($context, $id);
    }

    public function batch(TenantContext $context, string $id): array
    {
        $r = DB::table('data_import_batches')->where('organization_id', $context->organizationId)->where('public_id', $id)->first() ?? $this->missing();
        $counts = DB::table('data_import_rows')->where('organization_id', $context->organizationId)->where('batch_public_id', $id)->selectRaw('status,COUNT(*) as total')->groupBy('status')->get()->mapWithKeys(fn ($v) => [$v->status => (int) $v->total])->all();

        return ['public_id' => $r->public_id, 'filename' => $r->filename, 'file_hash' => $r->file_hash, 'columns' => json_decode((string) $r->columns, true, 512, JSON_THROW_ON_ERROR), 'mapping' => $r->mapping === null ? null : json_decode((string) $r->mapping, true, 512, JSON_THROW_ON_ERROR), 'status' => $r->status, 'version' => (int) $r->version, 'created_by' => $r->created_by, 'counts' => $counts];
    }

    public function rows(TenantContext $context, string $id, int $page, int $perPage): ImportPage
    {
        $this->batch($context, $id);
        $q = DB::table('data_import_rows')->where('organization_id', $context->organizationId)->where('batch_public_id', $id);
        $total = (clone $q)->count();

        return new ImportPage($q->orderBy('row_number')->offset(($page - 1) * $perPage)->limit($perPage)->get()->map(fn ($r) => $this->row((array) $r))->all(), $total);
    }

    public function allRows(TenantContext $context, string $id): array
    {
        return $this->rows($context, $id, 1, 1000)->items;
    }

    public function updateBatch(TenantContext $context, string $id, int $version, array $changes): void
    {
        if ($this->batch($context, $id)['version'] !== $version) {
            $this->conflict('import.concurrent_update');
        }foreach (['mapping'] as $f) {
            if (isset($changes[$f])) {
                $changes[$f] = json_encode($changes[$f], JSON_THROW_ON_ERROR);
            }
        }DB::table('data_import_batches')->where('organization_id', $context->organizationId)->where('public_id', $id)->where('version', $version)->update([...array_intersect_key($changes, array_flip(['mapping', 'status'])), 'version' => $version + 1, 'updated_at' => now('UTC')]);
    }

    public function updateRow(TenantContext $context, string $batch, string $id, array $changes): void
    {
        $r = DB::table('data_import_rows')->where('organization_id', $context->organizationId)->where('batch_public_id', $batch)->where('public_id', $id)->first() ?? $this->missing();
        if ($r->status === 'confirmed') {
            $this->conflict('import.confirmed_row');
        }$allowed = array_intersect_key($changes, array_flip(['candidate', 'errors', 'possible_duplicate', 'accept_duplicate', 'status', 'result']));
        foreach (['candidate', 'errors', 'result'] as $key) {
            if (isset($allowed[$key])) {
                $allowed[$key] = json_encode($allowed[$key], JSON_THROW_ON_ERROR);
            }
        }DB::table('data_import_rows')->where('organization_id', $context->organizationId)->where('public_id', $id)->where('batch_public_id', $batch)->update([...$allowed, 'reviewed_by' => $context->actorPublicId, 'reviewed_at' => now('UTC')]);
    }

    public function replay(TenantContext $context, string $key, string $fingerprint): ?array
    {
        $r = DB::table('data_import_commands')->where('organization_id', $context->organizationId)->where('operation_key', $key)->first();
        if ($r === null) {
            return null;
        }if ($r->actor_public_id !== $context->actorPublicId || $r->fingerprint !== $fingerprint) {
            $this->conflict('import.idempotency_conflict');
        }

        return json_decode((string) $r->response, true, 512, JSON_THROW_ON_ERROR);
    }

    public function remember(TenantContext $context, string $key, string $fingerprint, array $response): void
    {
        DB::table('data_import_commands')->insert(['organization_id' => $context->organizationId, 'operation_key' => $key, 'actor_public_id' => $context->actorPublicId, 'fingerprint' => $fingerprint, 'response' => json_encode($response, JSON_THROW_ON_ERROR), 'created_at' => now('UTC')]);
    }

    /** @param array<string,mixed> $r
     * @return array<string,mixed> */
    private function row(array $r): array
    {
        return ['public_id' => $r['public_id'], 'row_number' => (int) $r['row_number'], 'raw' => json_decode((string) $r['raw'], true, 512, JSON_THROW_ON_ERROR), 'candidate' => $r['candidate'] === null ? null : json_decode((string) $r['candidate'], true, 512, JSON_THROW_ON_ERROR), 'errors' => json_decode((string) $r['errors'], true, 512, JSON_THROW_ON_ERROR), 'possible_duplicate' => (bool) $r['possible_duplicate'], 'accept_duplicate' => (bool) $r['accept_duplicate'], 'status' => $r['status'], 'result' => $r['result'] === null ? null : json_decode((string) $r['result'], true, 512, JSON_THROW_ON_ERROR), 'operation_key' => $r['operation_key']];
    }

    private function missing(): never
    {
        throw new ApplicationFailure(FailureKind::NotFound, 'import.not_found', 'Import resource not found.');
    }

    private function conflict(string $code): never
    {
        throw new ApplicationFailure(FailureKind::Conflict, $code, 'Import state conflicts with the requested operation.');
    }
}
