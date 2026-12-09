<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE financial_movements ALTER COLUMN origin TYPE varchar(24)');
        DB::statement('ALTER TABLE financial_movements DROP CONSTRAINT movement_values');
        DB::statement("ALTER TABLE financial_movements ADD CONSTRAINT movement_values CHECK(amount>0 AND currency='BRL' AND direction IN('in','out') AND origin IN('receipt','payment','transfer','reversal','opening','distribution','distribution_return') AND effective_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31' AND ((origin='reversal' AND reverses_public_id IS NOT NULL AND reason IS NOT NULL AND length(btrim(reason))>0) OR (origin<>'reversal' AND reverses_public_id IS NULL)))");
        Schema::create('financial_owner_distributions', function (Blueprint $t): void {
            $t->id();
            $t->uuid('public_id')->unique();
            $t->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $t->uuid('account_public_id');
            $t->uuid('movement_public_id');
            $t->decimal('amount', 18, 2);
            $t->char('currency', 3)->default('BRL');
            $t->date('effective_date');
            $t->string('recipient');
            $t->string('reason');
            $t->uuid('reverses_public_id')->nullable();
            $t->uuid('created_by');
            $t->timestampTz('created_at', 6);
            $t->unique(['organization_id', 'public_id'], 'distribution_org_uuid');
            $t->unique(['organization_id', 'reverses_public_id'], 'distribution_reverse_unique');
            $t->foreign(['organization_id', 'account_public_id'], 'distribution_account_fk')->references(['organization_id', 'public_id'])->on('financial_accounts')->restrictOnDelete();
            $t->foreign(['organization_id', 'reverses_public_id'], 'distribution_original_fk')->references(['organization_id', 'public_id'])->on('financial_owner_distributions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE financial_owner_distributions ADD CONSTRAINT distribution_movement_fk FOREIGN KEY(organization_id,movement_public_id) REFERENCES financial_movements(organization_id,public_id) DEFERRABLE INITIALLY DEFERRED');
        DB::statement("ALTER TABLE financial_owner_distributions ADD CONSTRAINT distribution_values CHECK(amount>0 AND currency='BRL' AND length(btrim(recipient))>0 AND length(btrim(reason))>0 AND effective_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31')");
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION financial_distribution_integrity() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE m record; original record;
BEGIN
 IF TG_TABLE_NAME='financial_owner_distributions' THEN
  SELECT * INTO m FROM financial_movements WHERE organization_id=NEW.organization_id AND public_id=NEW.movement_public_id;
  IF m.public_id IS NULL OR m.source_public_id<>NEW.public_id OR m.account_public_id<>NEW.account_public_id OR m.amount<>NEW.amount OR m.effective_date<>NEW.effective_date OR m.direction<>(CASE WHEN NEW.reverses_public_id IS NULL THEN 'out' ELSE 'in' END) OR m.origin<>(CASE WHEN NEW.reverses_public_id IS NULL THEN 'distribution' ELSE 'distribution_return' END) THEN RAISE EXCEPTION 'Distribution requires consistent cash effect' USING ERRCODE='23514'; END IF;
  IF NEW.reverses_public_id IS NOT NULL THEN
   SELECT * INTO original FROM financial_owner_distributions WHERE organization_id=NEW.organization_id AND public_id=NEW.reverses_public_id;
   IF original.public_id IS NULL OR original.reverses_public_id IS NOT NULL OR original.account_public_id<>NEW.account_public_id OR original.amount<>NEW.amount THEN RAISE EXCEPTION 'Invalid distribution return' USING ERRCODE='23514'; END IF;
  END IF;
 ELSIF NEW.origin IN('distribution','distribution_return') AND NOT EXISTS(SELECT 1 FROM financial_owner_distributions WHERE organization_id=NEW.organization_id AND public_id=NEW.source_public_id AND movement_public_id=NEW.public_id) THEN RAISE EXCEPTION 'Distribution source required' USING ERRCODE='23514';
 END IF;
 RETURN NULL;
END;
$$;
CREATE TRIGGER distributions_immutable BEFORE UPDATE OR DELETE ON financial_owner_distributions FOR EACH ROW EXECUTE FUNCTION financial_history_immutable();
CREATE CONSTRAINT TRIGGER distribution_integrity AFTER INSERT ON financial_owner_distributions DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_distribution_integrity();
CREATE CONSTRAINT TRIGGER distribution_cash_integrity AFTER INSERT ON financial_movements DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION financial_distribution_integrity();
SQL);
    }

    public function down(): void
    {
        if (DB::table('financial_owner_distributions')->exists()) {
            throw new RuntimeException('Restore a verified backup before downgrading distribution contracts.');
        }
        DB::statement('DROP TRIGGER IF EXISTS distribution_cash_integrity ON financial_movements');
        Schema::dropIfExists('financial_owner_distributions');
        DB::statement('DROP FUNCTION IF EXISTS financial_distribution_integrity()');
        DB::statement('ALTER TABLE financial_movements DROP CONSTRAINT movement_values');
        DB::statement("ALTER TABLE financial_movements ADD CONSTRAINT movement_values CHECK(amount>0 AND currency='BRL' AND direction IN('in','out') AND origin IN('receipt','payment','transfer','reversal','opening') AND effective_date BETWEEN DATE '1000-01-01' AND DATE '9999-12-31' AND ((origin='reversal' AND reverses_public_id IS NOT NULL AND reason IS NOT NULL AND length(btrim(reason))>0) OR (origin<>'reversal' AND reverses_public_id IS NULL)))");
    }
};
