<?php

namespace Tests\Integration\Financial;

use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\UseCases\RegisterFinancialRealization;
use App\Modules\Financial\Domain\CommitmentNature;
use App\Modules\Financial\Infrastructure\Persistence\FinancialPersistenceFailure;
use App\Modules\IdentityAccess\Infrastructure\Persistence\Eloquent\Models\MembershipRecord;
use App\Modules\IdentityAccess\Infrastructure\Persistence\Eloquent\Models\UserRecord;
use App\Modules\Organizations\Infrastructure\Persistence\Eloquent\Models\OrganizationRecord;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\LifecycleFixtures;
use Tests\TestCase;

#[Group('security')]
class LifecycleCommitFailureTest extends TestCase
{
    use FinancialRecords,LifecycleFixtures;

    public function test_deferred_commit_failure_has_no_partial_cash_operation_or_sql_exception_chain(): void
    {
        $this->assertSame('bacurim_test', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        try {
            $m = MembershipRecord::factory()->create(['role' => 'owner']);
            $o = OrganizationRecord::findOrFail($m->organization_id);
            $u = UserRecord::findOrFail($m->user_id);
            $ctx = new TenantContext($o->id, $o->public_id, $u->public_id, $u->version, $m->public_id, $m->version);
            $e = $this->economicRecord($ctx);
            $a = $this->cashAccount($ctx);
            $audit = DB::table('financial_revisions')->count();
            DB::unprepared("CREATE OR REPLACE FUNCTION test_reject_cash_commit() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RAISE EXCEPTION ''Synthetic commit failure'' USING ERRCODE=''23514''; END;'; CREATE CONSTRAINT TRIGGER test_reject_cash_commit AFTER INSERT ON financial_movements DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION test_reject_cash_commit()");
            try {
                app(RegisterFinancialRealization::class)->execute($ctx, $e->commitments[0]->identity->publicId, new RealizationInput($a->identity->publicId, '40', '2026-02-15', 1, (string) Str::uuid()), CommitmentNature::Receivable);
                $this->fail('Expected deferred failure');
            } catch (FinancialPersistenceFailure $failure) {
                $this->assertNull($failure->getPrevious());
                $this->assertStringNotContainsString('SQLSTATE', $failure->getMessage());
            }
            $this->assertDatabaseCount('financial_realizations', 0);
            $this->assertDatabaseCount('financial_movements', 0);
            $this->assertDatabaseCount('financial_operations', 0);
            $this->assertSame(1, DB::table('financial_commitments')->value('version'));
            $this->assertNull(DB::table('economic_events')->value('locked_at'));
            $this->assertSame($audit, DB::table('financial_revisions')->count());
            $this->assertSame(0, DB::transactionLevel());
        } finally {
            $this->assertSame('bacurim_test', DB::connection()->getDatabaseName());
            $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
            DB::statement('DROP FUNCTION IF EXISTS test_reject_cash_commit()');
            RefreshDatabaseState::$migrated = false;
        }
    }
}
