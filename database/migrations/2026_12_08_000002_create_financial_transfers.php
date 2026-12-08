<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financial_transfers', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('source_account_public_id');
            $t->uuid('destination_account_public_id');
            $t->uuid('out_movement_public_id');
            $t->uuid('in_movement_public_id');
            $t->decimal('amount', 18, 2);
            $t->char('currency', 3)->default('BRL');
            $t->date('effective_date');
            $t->uuid('created_by');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'public_id']);
            foreach (['source_account_public_id', 'destination_account_public_id'] as $column) {
                $t->foreign(['organization_id', $column])->references(['organization_id', 'public_id'])->on('financial_accounts')->restrictOnDelete()->restrictOnUpdate();
            }
            $t->index(['organization_id', 'effective_date', 'id'], 'transfers_date_index');
        });
        Schema::create('financial_account_openings', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('account_public_id');
            $t->uuid('movement_public_id')->nullable();
            $t->decimal('amount', 18, 2);
            $t->char('currency', 3)->default('BRL');
            $t->string('direction', 3);
            $t->date('effective_date');
            $t->string('reason');
            $t->uuid('created_by');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'account_public_id']);
            $t->foreign(['organization_id', 'account_public_id'])->references(['organization_id', 'public_id'])->on('financial_accounts')->restrictOnDelete()->restrictOnUpdate();
        });
        DB::statement("ALTER TABLE financial_transfers ADD CONSTRAINT transfer_values CHECK(amount>0 AND currency='BRL' AND source_account_public_id<>destination_account_public_id AND out_movement_public_id<>in_movement_public_id AND effective_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31')");
        DB::statement("ALTER TABLE financial_account_openings ADD CONSTRAINT opening_values CHECK(amount>=0 AND currency='BRL' AND direction IN ('in','out') AND length(btrim(reason))>0 AND effective_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31' AND ((amount=0 AND movement_public_id IS NULL) OR (amount>0 AND movement_public_id IS NOT NULL)))");
        foreach (['out_movement_public_id', 'in_movement_public_id'] as $column) {
            DB::statement("ALTER TABLE financial_transfers ADD CONSTRAINT transfer_{$column}_fk FOREIGN KEY(organization_id,{$column}) REFERENCES financial_movements(organization_id,public_id) DEFERRABLE INITIALLY DEFERRED");
        }
        DB::statement('ALTER TABLE financial_account_openings ADD CONSTRAINT opening_movement_fk FOREIGN KEY(organization_id,movement_public_id) REFERENCES financial_movements(organization_id,public_id) DEFERRABLE INITIALLY DEFERRED');
        DB::unprepared(<<<'SQL'
CREATE TRIGGER transfers_immutable BEFORE UPDATE OR DELETE ON financial_transfers FOR EACH ROW EXECUTE FUNCTION financial_history_immutable();
CREATE TRIGGER openings_immutable BEFORE UPDATE OR DELETE ON financial_account_openings FOR EACH ROW EXECUTE FUNCTION financial_history_immutable();
CREATE UNIQUE INDEX movements_single_opening ON financial_movements(organization_id,account_public_id) WHERE origin='opening';
CREATE OR REPLACE FUNCTION financial_cash_integrity() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE a record; b record; t record;
BEGIN
 IF TG_TABLE_NAME='financial_transfers' THEN
  SELECT * INTO a FROM financial_movements WHERE organization_id=NEW.organization_id AND public_id=NEW.out_movement_public_id;
  SELECT * INTO b FROM financial_movements WHERE organization_id=NEW.organization_id AND public_id=NEW.in_movement_public_id;
  IF a.public_id IS NULL OR b.public_id IS NULL OR a.direction<>'out' OR b.direction<>'in' OR a.origin<>'transfer' OR b.origin<>'transfer' OR a.source_public_id<>NEW.public_id OR b.source_public_id<>NEW.public_id OR a.amount<>NEW.amount OR b.amount<>NEW.amount OR a.account_public_id<>NEW.source_account_public_id OR b.account_public_id<>NEW.destination_account_public_id OR a.effective_date<>NEW.effective_date OR b.effective_date<>NEW.effective_date OR a.created_by<>NEW.created_by OR b.created_by<>NEW.created_by THEN
   RAISE EXCEPTION 'Transfer requires matching balanced cash legs' USING ERRCODE='23514';
  END IF;
 ELSIF TG_TABLE_NAME='financial_account_openings' AND NEW.amount>0 THEN
  SELECT * INTO a FROM financial_movements WHERE organization_id=NEW.organization_id AND public_id=NEW.movement_public_id;
  IF a.public_id IS NULL OR a.origin<>'opening' OR a.source_public_id<>NEW.public_id OR a.account_public_id<>NEW.account_public_id OR a.amount<>NEW.amount OR a.direction<>NEW.direction OR a.effective_date<>NEW.effective_date OR a.created_by<>NEW.created_by THEN RAISE EXCEPTION 'Invalid opening effect' USING ERRCODE='23514'; END IF;
 ELSIF TG_TABLE_NAME='financial_movements' THEN
  IF NEW.origin='transfer' AND NOT EXISTS(SELECT 1 FROM financial_transfers WHERE organization_id=NEW.organization_id AND public_id=NEW.source_public_id AND NEW.public_id IN(out_movement_public_id,in_movement_public_id)) THEN
   RAISE EXCEPTION 'Transfer source required' USING ERRCODE='23514';
  ELSIF NEW.origin='opening' AND NOT EXISTS(SELECT 1 FROM financial_account_openings WHERE organization_id=NEW.organization_id AND public_id=NEW.source_public_id AND movement_public_id=NEW.public_id) THEN
   RAISE EXCEPTION 'Opening source required' USING ERRCODE='23514';
  END IF;
 END IF;
 RETURN NULL;
END;
$$;
CREATE CONSTRAINT TRIGGER transfer_integrity AFTER INSERT ON financial_transfers DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_cash_integrity();
CREATE CONSTRAINT TRIGGER opening_integrity AFTER INSERT ON financial_account_openings DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_cash_integrity();
CREATE CONSTRAINT TRIGGER cash_origin_integrity AFTER INSERT ON financial_movements DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_cash_integrity();
SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS cash_origin_integrity ON financial_movements');
        DB::statement('DROP INDEX IF EXISTS movements_single_opening');
        Schema::dropIfExists('financial_account_openings');
        Schema::dropIfExists('financial_transfers');
        DB::statement('DROP FUNCTION IF EXISTS financial_cash_integrity()');
    }
};
