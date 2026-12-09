<?php

namespace Tests\Integration\Financial;

use App\Modules\DataImport\Application\ManageImports;
use App\Modules\IdentityAccess\Infrastructure\Persistence\Eloquent\Models\MembershipRecord;
use App\Modules\IdentityAccess\Infrastructure\Persistence\Eloquent\Models\UserRecord;
use App\Modules\Organizations\Infrastructure\Persistence\Eloquent\Models\OrganizationRecord;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Support\FinancialRecords;
use Tests\TestCase;

#[Group('security')]
class ImportConcurrencyTest extends TestCase
{
    use FinancialRecords;

    public static function cases(): array
    {
        return [[false], [true]];
    }

    #[DataProvider('cases')]
    public function test_concurrent_confirmation_never_duplicates_financial_rows(bool $sameKey): void
    {
        $this->assertSame('bacurim_test', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        $processes = [];
        try {
            $m = MembershipRecord::factory()->create(['role' => 'owner']);
            $o = OrganizationRecord::findOrFail($m->organization_id);
            $u = UserRecord::findOrFail($m->user_id);
            $ctx = new TenantContext($o->id, $o->public_id, $u->public_id, $u->version, $m->public_id, $m->version);
            $e = $this->economicRecord($ctx);
            $use = app(ManageImports::class);
            $b = $use->upload($ctx, 'ledger.csv', "Description,Amount\nConcurrent sale,12.30", (string) Str::uuid());
            $use->map($ctx, $b['public_id'], 1, ['columns' => ['description' => 'Description', 'amount' => 'Amount'], 'defaults' => ['nature' => 'income', 'category_public_id' => $e->event->category->identity->publicId, 'competence_date' => '2026-12-01', 'due_date' => '2026-12-15'], 'date_format' => 'Y-m-d', 'amount_format' => 'decimal_dot'], (string) Str::uuid());
            $payload = json_encode([$ctx->organizationId, $ctx->organizationPublicId, $ctx->actorPublicId, $ctx->actorVersion, $ctx->membershipPublicId, $ctx->membershipVersion], JSON_THROW_ON_ERROR);
            $key = (string) Str::uuid();
            DB::beginTransaction();
            OrganizationRecord::whereKey($o->id)->lockForUpdate()->firstOrFail();
            $tags = [];
            foreach ([1, 2] as $i) {
                $tag = 'import-'.Str::uuid();
                $tags[] = $tag;
                $p = new Process([PHP_BINARY, base_path('tests/Support/import-confirmation-worker.php'), $payload, json_encode(['batch' => $b['public_id'], 'key' => $sameKey ? $key : (string) Str::uuid()], JSON_THROW_ON_ERROR), $tag], base_path(), ['TEST_DB_HOST' => config('database.connections.pgsql.host'), 'TEST_DB_PORT' => (string) config('database.connections.pgsql.port')], timeout: 25);
                $processes[] = $p;
                $p->start();
                $this->assertTrue($p->waitUntil(fn ($t, $out) => str_contains($out, 'ready')), $p->getErrorOutput());
            }
            $deadline = microtime(true) + 5;
            do {
                $waiting = (int) DB::selectOne("select count(*) as total from pg_stat_activity where application_name in (?,?) and wait_event_type='Lock'", $tags)->total;
                if ($waiting === 2) {
                    break;
                }usleep(10000);
            } while (microtime(true) < $deadline);
            $this->assertSame(2, $waiting);
            DB::commit();
            $codes = [];
            foreach ($processes as $p) {
                $this->assertSame(0, $p->wait(), $p->getErrorOutput());
                $lines = explode("\n", trim($p->getOutput()));
                $codes[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR)['result'];
            }sort($codes);
            $this->assertSame($sameKey ? ['success', 'success'] : ['import.concurrent_update', 'success'], $codes);
            $this->assertDatabaseCount('financial_import_sources', 1);
            $this->assertDatabaseCount('economic_events', 2);
            $this->assertSame(1, DB::table('data_import_rows')->where('status', 'confirmed')->count());
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }foreach ($processes as $p) {
                if ($p->isRunning()) {
                    $p->stop(1);
                }
            }$this->assertSame('bacurim_test', DB::connection()->getDatabaseName());
            $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
            RefreshDatabaseState::$migrated = false;
        }
    }
}
