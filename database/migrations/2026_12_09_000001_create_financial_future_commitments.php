<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_installment_schedules', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('event_public_id');
            $t->uuid('created_by');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'public_id'], 'future_unique_1');
            $t->unique(['organization_id', 'event_public_id'], 'future_unique_2');
            $t->foreign(['organization_id', 'event_public_id'], 'future_foreign_3')->references(['organization_id', 'public_id'])->on('economic_events')->restrictOnDelete();
        });
        Schema::create('financial_installment_items', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('schedule_public_id');
            $t->uuid('commitment_public_id');
            $t->unsignedInteger('sequence');
            $t->decimal('original_amount', 18, 2);
            $t->date('original_due_date');
            $t->unique(['organization_id', 'schedule_public_id', 'sequence'], 'future_unique_4');
            $t->unique(['organization_id', 'commitment_public_id'], 'future_unique_5');
            $t->foreign(['organization_id', 'schedule_public_id'], 'future_foreign_6')->references(['organization_id', 'public_id'])->on('financial_installment_schedules')->restrictOnDelete();
            $t->foreign(['organization_id', 'commitment_public_id'], 'future_foreign_7')->references(['organization_id', 'public_id'])->on('financial_commitments')->restrictOnDelete();
        });
        Schema::create('financial_recurrences', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('organization_public_id');
            $t->uuid('created_by');
            $t->jsonb('template');
            $t->date('starts_on');
            $t->string('frequency', 12);
            $t->unsignedInteger('interval');
            $t->string('status', 12)->default('active');
            $t->unsignedInteger('version')->default(1);
            $t->timestampsTz(6);
            $t->unique(['organization_id', 'public_id'], 'future_unique_8');
            $t->index(['organization_id', 'status']);
        });
        Schema::create('financial_recurrence_occurrences', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('recurrence_public_id');
            $t->date('occurrence_date');
            $t->uuid('event_public_id');
            $t->unique(['organization_id', 'recurrence_public_id', 'occurrence_date'], 'recurrence_date_unique');
            $t->unique(['organization_id', 'event_public_id'], 'future_unique_9');
            $t->foreign(['organization_id', 'recurrence_public_id'], 'future_foreign_10')->references(['organization_id', 'public_id'])->on('financial_recurrences')->restrictOnDelete();
            $t->foreign(['organization_id', 'event_public_id'], 'future_foreign_11')->references(['organization_id', 'public_id'])->on('economic_events')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE financial_installment_items ADD CONSTRAINT installment_values CHECK(sequence>0 AND original_amount>0)');
        DB::statement("ALTER TABLE financial_recurrences ADD CONSTRAINT recurrence_values CHECK(frequency IN('daily','weekly','monthly','yearly') AND \"interval\" BETWEEN 1 AND 12 AND status IN('active','terminated') AND version>0 AND starts_on BETWEEN DATE '1000-01-01' AND DATE '9999-12-31')");
        foreach (['financial_installment_schedules', 'financial_installment_items', 'financial_recurrence_occurrences'] as $table) {
            DB::statement("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION financial_history_immutable()");
        }
    }

    public function down(): void
    {
        foreach (['financial_recurrence_occurrences', 'financial_recurrences', 'financial_installment_items', 'financial_installment_schedules'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
