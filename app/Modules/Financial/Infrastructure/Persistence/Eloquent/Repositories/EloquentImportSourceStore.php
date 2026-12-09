<?php

namespace App\Modules\Financial\Infrastructure\Persistence\Eloquent\Repositories;

use App\Modules\Financial\Application\Contracts\Persistence\ImportSourceStore;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class EloquentImportSourceStore implements ImportSourceStore
{
    public function duplicate(TenantContext $context, array $candidate): bool
    {
        return DB::table('economic_events')->where('organization_id', $context->organizationId)->whereNull('cancelled_at')->where('description', $candidate['description'])->where('nature', $candidate['nature'])->where('amount', $candidate['amount'])->where('competence_date', $candidate['competence_date'])->where('category_public_id', $candidate['category_public_id'])->exists();
    }

    public function link(TenantContext $context, string $event, string $batch, string $row): void
    {
        DB::table('financial_import_sources')->insert(['organization_id' => $context->organizationId, 'event_public_id' => $event, 'batch_public_id' => $batch, 'row_public_id' => $row, 'created_by' => $context->actorPublicId, 'created_at' => now('UTC')]);
    }
}
