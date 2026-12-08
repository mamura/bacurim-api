<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financial_commitments', function (Blueprint $t): void {
            $t->decimal('valid_amount', 18, 2)->nullable();
            $t->timestampTz('cancelled_at', 6)->nullable();
        });
        Schema::table('economic_events', function (Blueprint $t): void {
            $t->timestampTz('cancelled_at', 6)->nullable();
        });
        Schema::create('financial_operations', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('operation_key');
            $t->char('fingerprint', 64);
            $t->uuid('actor_public_id');
            $t->jsonb('response');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'operation_key']);
        });
        Schema::create('financial_realizations', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('commitment_public_id');
            $t->uuid('movement_public_id');
            $t->decimal('amount', 18, 2);
            $t->char('currency', 3)->default('BRL');
            $t->date('effective_date');
            $t->uuid('created_by');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'public_id']);
            $t->unique(['organization_id', 'movement_public_id']);
            $t->foreign(['organization_id', 'commitment_public_id'])->references(['organization_id', 'public_id'])->on('financial_commitments')->restrictOnDelete()->restrictOnUpdate();
            $t->index(['organization_id', 'commitment_public_id', 'id'], 'realizations_commitment_index');
        });
        Schema::create('financial_movements', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('account_public_id');
            $t->string('direction', 3);
            $t->decimal('amount', 18, 2);
            $t->char('currency', 3)->default('BRL');
            $t->date('effective_date');
            $t->string('origin', 16);
            $t->uuid('source_public_id');
            $t->uuid('reverses_public_id')->nullable();
            $t->string('reason')->nullable();
            $t->uuid('created_by');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'public_id']);
            $t->unique(['organization_id', 'reverses_public_id']);
            $t->foreign(['organization_id', 'account_public_id'])->references(['organization_id', 'public_id'])->on('financial_accounts')->restrictOnDelete()->restrictOnUpdate();
            $t->foreign(['organization_id', 'reverses_public_id'])->references(['organization_id', 'public_id'])->on('financial_movements')->restrictOnDelete()->restrictOnUpdate();
            $t->index(['organization_id', 'account_public_id', 'effective_date', 'id'], 'movements_account_date_index');
        });
        DB::statement("ALTER TABLE financial_realizations ADD CONSTRAINT realization_values CHECK(amount > 0 AND currency='BRL' AND effective_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31')");
        DB::statement("ALTER TABLE financial_movements ADD CONSTRAINT movement_values CHECK(amount > 0 AND currency='BRL' AND direction IN ('in','out') AND origin IN ('receipt','payment','transfer','reversal','opening') AND effective_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31' AND ((origin='reversal' AND reverses_public_id IS NOT NULL AND reason IS NOT NULL AND length(btrim(reason))>0) OR (origin<>'reversal' AND reverses_public_id IS NULL)))");
        DB::statement('ALTER TABLE financial_commitments ADD CONSTRAINT commitment_valid_amount CHECK(valid_amount IS NULL OR valid_amount>=0)');
        DB::statement('ALTER TABLE financial_realizations ADD CONSTRAINT realization_movement_fk FOREIGN KEY(organization_id,movement_public_id) REFERENCES financial_movements(organization_id,public_id) DEFERRABLE INITIALLY DEFERRED');
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION financial_history_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION 'Realized financial history is immutable' USING ERRCODE='23514'; END;
$$;
CREATE TRIGGER movements_immutable BEFORE UPDATE OR DELETE ON financial_movements FOR EACH ROW EXECUTE FUNCTION financial_history_immutable();
CREATE TRIGGER realizations_immutable BEFORE UPDATE OR DELETE ON financial_realizations FOR EACH ROW EXECUTE FUNCTION financial_history_immutable();
CREATE OR REPLACE FUNCTION financial_lifecycle_integrity() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE c record; r record; m record; original record; total numeric;
BEGIN
 IF TG_TABLE_NAME='financial_realizations' THEN
  SELECT * INTO m FROM financial_movements WHERE organization_id=NEW.organization_id AND public_id=NEW.movement_public_id;
  SELECT * INTO c FROM financial_commitments WHERE organization_id=NEW.organization_id AND public_id=NEW.commitment_public_id FOR UPDATE;
  IF m.public_id IS NULL OR m.source_public_id<>NEW.public_id OR m.amount<>NEW.amount OR m.effective_date<>NEW.effective_date OR m.created_by<>NEW.created_by OR m.direction<>(CASE WHEN c.nature='receivable' THEN 'in' ELSE 'out' END) OR m.origin<>(CASE WHEN c.nature='receivable' THEN 'receipt' ELSE 'payment' END) THEN
   RAISE EXCEPTION 'Realization and cash movement must match' USING ERRCODE='23514';
  END IF;
 END IF;
 IF TG_TABLE_NAME='financial_movements' THEN
  IF NEW.origin IN ('receipt','payment') AND NOT EXISTS(SELECT 1 FROM financial_realizations WHERE organization_id=NEW.organization_id AND public_id=NEW.source_public_id AND movement_public_id=NEW.public_id) THEN
   RAISE EXCEPTION 'Cash realization source required' USING ERRCODE='23514';
  END IF;
  IF NEW.origin='reversal' THEN
   SELECT * INTO original FROM financial_movements WHERE organization_id=NEW.organization_id AND public_id=NEW.reverses_public_id;
   IF original.public_id IS NULL OR original.origin NOT IN ('receipt','payment') OR original.amount<>NEW.amount OR original.account_public_id<>NEW.account_public_id OR original.direction=NEW.direction THEN
    RAISE EXCEPTION 'Invalid compensating movement' USING ERRCODE='23514';
   END IF;
  END IF;
 END IF;
 FOR c IN SELECT * FROM financial_commitments WHERE organization_id=NEW.organization_id FOR UPDATE LOOP
  SELECT COALESCE(SUM(x.amount),0) INTO total FROM financial_realizations x WHERE x.organization_id=c.organization_id AND x.commitment_public_id=c.public_id AND NOT EXISTS(SELECT 1 FROM financial_movements v WHERE v.organization_id=x.organization_id AND v.reverses_public_id=x.movement_public_id);
  IF total>COALESCE(c.valid_amount,c.expected_amount) THEN RAISE EXCEPTION 'Recognized amount exceeds valid commitment' USING ERRCODE='23514'; END IF;
 END LOOP;
 RETURN NULL;
END;
$$;
CREATE CONSTRAINT TRIGGER realization_integrity AFTER INSERT ON financial_realizations DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_lifecycle_integrity();
CREATE CONSTRAINT TRIGGER movement_integrity AFTER INSERT ON financial_movements DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_lifecycle_integrity();
CREATE CONSTRAINT TRIGGER commitment_lifecycle_integrity AFTER UPDATE ON financial_commitments DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_lifecycle_integrity();
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS commitment_lifecycle_integrity ON financial_commitments');
        Schema::dropIfExists('financial_realizations');
        Schema::dropIfExists('financial_movements');
        Schema::dropIfExists('financial_operations');
        DB::statement('DROP FUNCTION IF EXISTS financial_lifecycle_integrity()');
        DB::statement('DROP FUNCTION IF EXISTS financial_history_immutable()');
        DB::statement('ALTER TABLE financial_commitments DROP CONSTRAINT IF EXISTS commitment_valid_amount');
        Schema::table('financial_commitments', function (Blueprint $t): void {
            $t->dropColumn(['valid_amount', 'cancelled_at']);
        });
        Schema::table('economic_events', function (Blueprint $t): void {
            $t->dropColumn('cancelled_at');
        });
    }
};
