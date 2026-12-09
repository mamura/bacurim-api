<?php

namespace App\Modules\DataImport\Application;

use App\Modules\DataImport\Application\Contracts\ImportFileReader;
use App\Modules\DataImport\Application\Contracts\ImportStore;
use App\Modules\DataImport\Application\Data\ImportPage;
use App\Modules\DataImport\Domain\ImportNormalizer;
use App\Modules\DataImport\Domain\InvalidImport;
use App\Modules\Financial\Application\Contracts\PublicApi\FinancialImportGateway;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use App\SharedKernel\Application\Exceptions\FailureKind;
use App\SharedKernel\Application\Tenancy\TenantContext;

final readonly class ManageImports
{
    public function __construct(private FinancialImportGateway $financial, private ImportFileReader $reader, private ImportStore $store, private ImportNormalizer $normalizer) {}

    /** @return array<string,mixed> */
    public function upload(TenantContext $ctx, string $name, string $bytes, string $key): array
    {
        return $this->command($ctx, $key, 'upload', [$name, hash('sha256', $bytes)], fn () => $this->store->create($ctx, $name, hash('sha256', $bytes), $this->reader->read($name, $bytes)));
    }

    /** @return array<string,mixed> */
    public function read(TenantContext $ctx, string $id): array
    {
        return $this->financial->execute($ctx, false, fn () => $this->store->batch($ctx, $id));
    }

    /** @return ImportPage<array<string,mixed>> */
    public function rows(TenantContext $ctx, string $id, int $page, int $perPage): ImportPage
    {
        return $this->financial->execute($ctx, false, function () use ($ctx, $id, $page, $perPage) {
            $p = $this->store->rows($ctx, $id, $page, $perPage);

            return new ImportPage(array_map(function ($r) {
                unset($r['operation_key']);

                return $r;
            }, $p->items), $p->total);
        });
    }

    /** @param array<string,mixed> $mapping
     * @return array<string,mixed> */
    public function map(TenantContext $ctx, string $id, int $version, array $mapping, string $key): array
    {
        return $this->command($ctx, $key, 'map', [$id, $version, $mapping], function () use ($ctx, $id, $version, $mapping) {
            $b = $this->store->batch($ctx, $id);
            $this->version($b, $version);
            if ($b['status'] === 'confirmed') {
                throw new ApplicationFailure(FailureKind::Conflict, 'import.batch_confirmed', 'Confirmed batches cannot be remapped.');
            }
            foreach ($mapping['columns'] as $column) {
                if (! in_array($column, $b['columns'], true)) {
                    throw new InvalidImport('Mapped column is not present in this file.');
                }
            }$seen = [];
            foreach ($this->store->allRows($ctx, $id) as $r) {
                if ($r['status'] === 'confirmed') {
                    continue;
                }$candidate = [];
                try {
                    $candidate = $this->normalizer->candidate($r['raw'], $mapping);
                    $p = $this->financial->preview($ctx, $candidate);
                } catch (InvalidImport $e) {
                    $p = ['candidate' => $candidate, 'errors' => ['import.normalization'], 'possible_duplicate' => false];
                }
                $hash = hash('sha256', json_encode($p['candidate'], JSON_THROW_ON_ERROR));
                $duplicate = $p['possible_duplicate'] || isset($seen[$hash]);
                if ($p['errors'] === []) {
                    $seen[$hash] = true;
                }
                $this->store->updateRow($ctx, $id, $r['public_id'], ['candidate' => $p['candidate'], 'errors' => $p['errors'], 'possible_duplicate' => $duplicate, 'accept_duplicate' => false, 'status' => $p['errors'] === [] ? 'ready' : 'invalid']);
            }$this->store->updateBatch($ctx, $id, $version, ['mapping' => $mapping, 'status' => 'review']);

            return $this->store->batch($ctx, $id);
        });
    }

    /** @param array<string,mixed> $candidate
     * @return array<string,mixed> */
    public function review(TenantContext $ctx, string $id, string $row, int $version, array $candidate, bool $acceptDuplicate, string $key): array
    {
        return $this->command($ctx, $key, 'review', [$id, $row, $version, $candidate, $acceptDuplicate], function () use ($ctx, $id, $row, $version, $candidate, $acceptDuplicate) {
            $b = $this->store->batch($ctx, $id);
            $this->version($b, $version);
            $p = $this->financial->preview($ctx, $candidate);
            $this->store->updateRow($ctx, $id, $row, ['candidate' => $p['candidate'], 'errors' => $p['errors'], 'possible_duplicate' => $p['possible_duplicate'], 'accept_duplicate' => $acceptDuplicate, 'status' => $p['errors'] === [] ? 'ready' : 'invalid']);
            $this->store->updateBatch($ctx, $id, $version, ['status' => 'review']);

            return $this->store->batch($ctx, $id);
        });
    }

    /** @return array<string,mixed> */
    public function confirm(TenantContext $ctx, string $id, int $version, string $key): array
    {
        return $this->command($ctx, $key, 'confirm', [$id, $version], function () use ($ctx, $id, $version) {
            $b = $this->store->batch($ctx, $id);
            $this->version($b, $version);
            if ($b['mapping'] === null) {
                throw new ApplicationFailure(FailureKind::Conflict, 'import.mapping_required', 'Map and review the file before confirmation.');
            }
            $results = [];
            foreach ($this->store->allRows($ctx, $id) as $r) {
                if ($r['status'] === 'confirmed') {
                    $results[] = ['public_id' => $r['public_id'], 'row_number' => $r['row_number'], 'status' => 'confirmed', 'result' => $r['result']];

                    continue;
                }
                if ($r['status'] !== 'ready') {
                    $results[] = ['public_id' => $r['public_id'], 'row_number' => $r['row_number'], 'status' => $r['status'], 'errors' => $r['errors']];

                    continue;
                }
                $p = $this->financial->preview($ctx, $r['candidate']);
                if ($p['errors'] !== [] || (($p['possible_duplicate'] || $r['possible_duplicate']) && ! $r['accept_duplicate'])) {
                    $errors = $p['errors'] !== [] ? $p['errors'] : ['import.possible_duplicate'];
                    $this->store->updateRow($ctx, $id, $r['public_id'], ['errors' => $errors, 'status' => 'invalid']);
                    $results[] = ['public_id' => $r['public_id'], 'row_number' => $r['row_number'], 'status' => 'invalid', 'errors' => $errors];

                    continue;
                }
                try {
                    $result = $this->financial->record($ctx, $p['candidate'], $r['operation_key'], $id, $r['public_id']);
                    $this->store->updateRow($ctx, $id, $r['public_id'], ['result' => $result, 'errors' => [], 'status' => 'confirmed']);
                    $results[] = ['public_id' => $r['public_id'], 'row_number' => $r['row_number'], 'status' => 'confirmed', 'result' => $result];
                } catch (ApplicationFailure $e) {
                    if (! in_array($e->kind, [FailureKind::Validation, FailureKind::NotFound, FailureKind::Conflict], true)) {
                        throw $e;
                    }$this->store->updateRow($ctx, $id, $r['public_id'], ['errors' => [$e->errorCode], 'status' => 'invalid']);
                    $results[] = ['public_id' => $r['public_id'], 'row_number' => $r['row_number'], 'status' => 'invalid', 'errors' => [$e->errorCode]];
                }
            }
            $allConfirmed = count(array_filter($results, fn ($r) => $r['status'] === 'confirmed')) === count($results);
            $this->store->updateBatch($ctx, $id, $version, ['status' => $allConfirmed ? 'confirmed' : 'partial']);

            return [...$this->store->batch($ctx, $id), 'rows' => $results];
        });
    }

    /** @param array<string,mixed> $batch */
    private function version(array $batch, int $version): void
    {
        if ($batch['version'] !== $version) {
            throw new ApplicationFailure(FailureKind::Conflict, 'import.concurrent_update', 'Import batch was changed by another operation.');
        }
    }

    /**
     * @param  array<array-key,mixed>  $payload
     * @param  callable():array<string,mixed>  $action
     * @return array<string,mixed>
     */
    private function command(TenantContext $ctx, string $key, string $name, array $payload, callable $action): array
    {
        return $this->financial->execute($ctx, true, function () use ($ctx, $key, $name, $payload, $action) {
            if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/Di', $key)) {
                throw new ApplicationFailure(FailureKind::Validation, 'import.invalid_key', 'Idempotency-Key must be a UUID.');
            }$fp = hash('sha256', json_encode([$name, $payload], JSON_THROW_ON_ERROR));
            $cached = $this->store->replay($ctx, $key, $fp);
            if ($cached !== null) {
                return $cached;
            }try {
                $result = $action();
            } catch (InvalidImport $e) {
                throw new ApplicationFailure(FailureKind::Validation, 'import.invalid_file', $e->getMessage());
            }$this->store->remember($ctx, $key, $fp, $result);

            return $result;
        });
    }
}
