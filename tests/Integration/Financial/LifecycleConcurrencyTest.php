<?php

namespace Tests\Integration\Financial;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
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
class LifecycleConcurrencyTest extends TestCase
{
    use FinancialRecords,LifecycleFixtures;

    public static function disputes(): array
    {
        return [['double'], ['replay'], ['adjust'], ['cancel'], ['reverse'], ['transfer']];
    }

    #[DataProvider('disputes')]
    public function test_independent_writers_preserve_balances_and_operation_identity(string $scenario): void
    {
        $this->assertSame('bacurim_test', DB::connection()->getDatabaseName());
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        $processes = [];
        try {
            $m = MembershipRecord::factory()->create(['role' => 'owner']);
            $o = OrganizationRecord::findOrFail($m->organization_id);
            $u = UserRecord::findOrFail($m->user_id);
            $ctx = new TenantContext($o->id, $o->public_id, $u->public_id, $u->version, $m->public_id, $m->version);
            $a = $this->cashAccount($ctx);
            $b = $this->cashAccount($ctx);
            $e = $scenario === 'transfer' ? null : $this->economicRecord($ctx);
            $c = $e?->commitments[0];
            $r = $scenario === 'reverse' ? $this->persistRealization($ctx, $c->identity->publicId, $a->identity->publicId, '40') : null;
            $first = ['action' => 'realize', 'commitment' => $c?->identity->publicId, 'account' => $a->identity->publicId, 'amount' => $scenario === 'reverse' ? '60' : '70', 'version' => $scenario === 'reverse' ? 2 : 1, 'key' => (string) Str::uuid()];
            $second = $first;
            $second['key'] = (string) Str::uuid();
            if ($scenario === 'replay') {
                $second = $first;
            } elseif ($scenario === 'adjust') {
                $second['action'] = 'adjust';
            } elseif ($scenario === 'cancel') {
                $second['action'] = 'cancel';
            } elseif ($scenario === 'reverse') {
                $second['action'] = 'reverse';
                $second['movement'] = $r['movement_public_id'];
            } elseif ($scenario === 'transfer') {
                $first = ['action' => 'transfer', 'account' => $a->identity->publicId, 'destination' => $b->identity->publicId, 'key' => (string) Str::uuid()];
                $second = $first;
            }
            $payload = json_encode([$ctx->organizationId, $ctx->organizationPublicId, $ctx->actorPublicId, $ctx->actorVersion, $ctx->membershipPublicId, $ctx->membershipVersion], JSON_THROW_ON_ERROR);
            DB::beginTransaction();
            OrganizationRecord::whereKey($o->id)->lockForUpdate()->firstOrFail();
            $tags = [];
            foreach ([$first, $second] as $input) {
                $tag = 'lifecycle-'.Str::uuid();
                $tags[] = $tag;
                $p = new Process([PHP_BINARY, base_path('tests/Support/financial-lifecycle-worker.php'), $payload, json_encode($input, JSON_THROW_ON_ERROR), $tag], base_path(), ['TEST_DB_HOST' => config('database.connections.pgsql.host'), 'TEST_DB_PORT' => (string) config('database.connections.pgsql.port')], timeout: 25);
                $processes[] = $p;
                $p->start();
                $this->assertTrue($p->waitUntil(fn ($type, $out) => str_contains($out, 'ready')), $p->getErrorOutput());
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
            $codes = array_column($results, 'result');
            sort($codes);
            if (in_array($scenario, ['replay', 'transfer'], true)) {
                $this->assertSame(['success', 'success'], $codes);
                $this->assertSame($results[0]['public_id'], $results[1]['public_id']);
            } elseif ($scenario === 'reverse') {
                $this->assertContains('success', $codes);
            } else {
                $this->assertSame(['financial.concurrent_update', 'success'], $codes);
            }
            if ($scenario === 'transfer') {
                $this->assertDatabaseCount('financial_transfers', 1);
                $this->assertDatabaseCount('financial_movements', 2);
                $this->assertDatabaseCount('economic_events', 0);
                $this->assertSame('0.00', DB::table('financial_movements')->selectRaw("SUM(CASE WHEN direction='in' THEN amount ELSE -amount END)::text AS net")->value('net'));
            } else {
                $state = app(FinancialCommitmentRepository::class)->find($ctx, $c->identity->publicId);
                $this->assertLessThanOrEqual($state->balance()->validAmount->minor, $state->balance()->realizedAmount->minor);
                if ($scenario === 'reverse') {
                    $this->assertContains($state->balance()->realizedAmount->amount, ['0.00', '60.00']);
                    $this->assertDatabaseCount('financial_movements', count(array_filter($codes, fn ($x) => $x === 'success')) + 1);
                } elseif (in_array($scenario, ['double', 'replay'], true)) {
                    $this->assertDatabaseCount('financial_realizations', 1);
                    $this->assertSame('30.00', $state->pendingAmount()->amount);
                }
            }
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }foreach ($processes as $p) {
                if ($p->isRunning()) {
                    $p->stop(1);
                }
            }
            // Immutable facts are never deleted through application SQL. Rebuild only the guarded, dedicated test DB.
            $this->assertSame('bacurim_test', DB::connection()->getDatabaseName());
            $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
            RefreshDatabaseState::$migrated = false;
        }
    }
}
