<?php

namespace Tests\Integration\Financial;

use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\UseCases\ManageFutureCommitments;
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
use Tests\Support\LifecycleFixtures;
use Tests\TestCase;

#[Group('security')]
class FutureConcurrencyTest extends TestCase
{
    use FinancialRecords,LifecycleFixtures;

    public static function cases(): array
    {
        return [['schedule'], ['generation']];
    }

    #[DataProvider('cases')]
    public function test_future_writers_are_atomic_and_repeatable(string $action): void
    {
        $this->assertSame('bacurim_test', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        $processes = [];
        try {
            $this->app->instance(FinancialClock::class, new class implements FinancialClock
            {
                public function now(): \DateTimeImmutable
                {
                    return new \DateTimeImmutable('2026-12-09T12:00:00Z');
                }
            });
            $m = MembershipRecord::factory()->create(['role' => 'owner']);
            $o = OrganizationRecord::findOrFail($m->organization_id);
            $u = UserRecord::findOrFail($m->user_id);
            $ctx = new TenantContext($o->id, $o->public_id, $u->public_id, $u->version, $m->public_id, $m->version);
            $e = $this->economicRecord($ctx);
            $id = $e->event->identity->publicId;
            if ($action === 'generation') {
                $r = app(ManageFutureCommitments::class)->createRecurrence($ctx, ['template' => ['description' => 'Rent', 'nature' => 'income', 'amount' => '100', 'category_public_id' => $e->event->category->identity->publicId, 'due_days' => 0], 'starts_on' => '2026-12-15', 'frequency' => 'monthly', 'interval' => 1], (string) Str::uuid());
                $id = $r['public_id'];
            }
            $payload = json_encode([$ctx->organizationId, $ctx->organizationPublicId, $ctx->actorPublicId, $ctx->actorVersion, $ctx->membershipPublicId, $ctx->membershipVersion], JSON_THROW_ON_ERROR);
            DB::beginTransaction();
            OrganizationRecord::whereKey($o->id)->lockForUpdate()->firstOrFail();
            $tags = [];
            foreach ([1, 2] as $i) {
                $tag = 'future-'.Str::uuid();
                $tags[] = $tag;
                $p = new Process([PHP_BINARY, base_path('tests/Support/future-commitments-worker.php'), $payload, json_encode(['action' => $action, 'id' => $id, 'key' => (string) Str::uuid()], JSON_THROW_ON_ERROR), $tag], base_path(), ['TEST_DB_HOST' => config('database.connections.pgsql.host'), 'TEST_DB_PORT' => (string) config('database.connections.pgsql.port')], timeout: 25);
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
            $results = [];
            foreach ($processes as $p) {
                $this->assertSame(0, $p->wait(), $p->getErrorOutput());
                $lines = explode("\n", trim($p->getOutput()));
                $results[] = json_decode(end($lines), true, flags: JSON_THROW_ON_ERROR);
            }
            if ($action === 'schedule') {
                $codes = array_column($results, 'result');
                sort($codes);
                $this->assertSame(['financial.concurrent_update', 'success'], $codes);
                $this->assertDatabaseCount('financial_installment_schedules', 1);
                $this->assertDatabaseCount('financial_commitments', 2);
            } else {
                $counts = array_column($results, 'generated');
                sort($counts);
                $this->assertSame([0, 12], $counts);
                $this->assertDatabaseCount('financial_recurrence_occurrences', 24);
            }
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
