<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_import_batches', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->string('filename', 120);
            $t->char('file_hash', 64);
            $t->jsonb('columns');
            $t->jsonb('mapping')->nullable();
            $t->string('status', 24)->default('uploaded');
            $t->unsignedInteger('version')->default(1);
            $t->uuid('created_by');
            $t->timestampsTz(6);
            $t->unique(['organization_id', 'public_id'], 'import_batch_org_uuid');
        });
        Schema::create('data_import_rows', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('batch_public_id');
            $t->unsignedInteger('row_number');
            $t->jsonb('raw');
            $t->jsonb('candidate')->nullable();
            $t->jsonb('errors');
            $t->boolean('possible_duplicate')->default(false);
            $t->boolean('accept_duplicate')->default(false);
            $t->uuid('operation_key');
            $t->jsonb('result')->nullable();
            $t->string('status', 24)->default('unmapped');
            $t->uuid('reviewed_by')->nullable();
            $t->timestampTz('reviewed_at', 6)->nullable();
            $t->unique(['organization_id', 'batch_public_id', 'row_number'], 'import_row_number_unique');
            $t->foreign(['organization_id', 'batch_public_id'], 'import_row_batch_fk')->references(['organization_id', 'public_id'])->on('data_import_batches')->restrictOnDelete();
        });
        Schema::create('data_import_commands', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('operation_key');
            $t->uuid('actor_public_id');
            $t->char('fingerprint', 64);
            $t->jsonb('response');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'operation_key'], 'import_command_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_import_commands');
        Schema::dropIfExists('data_import_rows');
        Schema::dropIfExists('data_import_batches');
    }
};
