<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE economic_events DROP CONSTRAINT economic_events_values_valid');
        DB::statement("ALTER TABLE economic_events ADD CONSTRAINT economic_events_values_valid CHECK(length(btrim(description)) BETWEEN 1 AND 255 AND description !~ '[[:cntrl:]]' AND nature IN ('income','cost','expense') AND amount>0 AND currency='BRL' AND origin IN('manual','import','recurrence') AND version>0 AND updated_at>=created_at AND competence_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31')");
        Schema::create('financial_import_sources', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('event_public_id');
            $t->uuid('batch_public_id');
            $t->uuid('row_public_id');
            $t->uuid('created_by');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'row_public_id'], 'import_source_row_unique');
            $t->unique(['organization_id', 'event_public_id'], 'import_source_event_unique');
            $t->foreign(['organization_id', 'event_public_id'], 'import_source_event_fk')->references(['organization_id', 'public_id'])->on('economic_events')->restrictOnDelete();
        });
        DB::statement('CREATE TRIGGER import_sources_immutable BEFORE UPDATE OR DELETE ON financial_import_sources FOR EACH ROW EXECUTE FUNCTION financial_history_immutable()');
    }

    public function down(): void
    {
        if (DB::table('economic_events')->where('origin', '<>', 'manual')->exists()) {
            throw new RuntimeException('Restore a verified backup before downgrading origin contracts.');
        }
        Schema::dropIfExists('financial_import_sources');
        DB::statement('ALTER TABLE economic_events DROP CONSTRAINT economic_events_values_valid');
        DB::statement("ALTER TABLE economic_events ADD CONSTRAINT economic_events_values_valid CHECK(length(btrim(description)) BETWEEN 1 AND 255 AND description !~ '[[:cntrl:]]' AND nature IN('income','cost','expense') AND amount>0 AND currency='BRL' AND origin='manual' AND version>0 AND updated_at>=created_at AND competence_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31')");
    }
};
