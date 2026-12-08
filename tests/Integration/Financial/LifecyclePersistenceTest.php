<?php

namespace Tests\Integration\Financial;

use App\Modules\Financial\Application\Contracts\Persistence\FinancialCommitmentRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialLifecycleWriter;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialMovementRepository;
use App\Modules\Financial\Application\Contracts\Persistence\FinancialRealizationRepository;
use App\Modules\Financial\Application\Data\FinancialQuery;
use App\Modules\Financial\Application\FinancialOperation;
use App\Modules\Financial\Infrastructure\Persistence\FinancialPersistenceFailure;
use App\SharedKernel\Application\Exceptions\ApplicationFailure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class LifecyclePersistenceTest extends FinancialTestCase
{
    use FinancialRecords,LifecycleFixtures;

    public function test_legacy_commitment_multiple_realizations_and_cash_are_exact_and_independent(): void
    {
        [,, $ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $c = $e->commitments[0];
        $r = $this->persistRealization($ctx, $c->identity->publicId, $a->identity->publicId, '40.10');
        $this->persistRealization($ctx, $c->identity->publicId, $a->identity->publicId, '59.90');
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $loaded = app(FinancialCommitmentRepository::class)->find($ctx, $c->identity->publicId);
        $this->assertSame('realized', $loaded->balance()->status());
        $this->assertSame('0.00', $loaded->pendingAmount()->amount);
        $this->assertSame('2026-01-15', $loaded->event->competenceDate->value);
        $this->assertSame('100.00', app(FinancialMovementRepository::class)->position($ctx, $a->identity->publicId)['balance']);
        $this->assertSame(2, app(FinancialRealizationRepository::class)->page($ctx, new FinancialQuery)->total);
        $this->assertSame('40.10', app(FinancialRealizationRepository::class)->find($ctx, $r['public_id'])['amount']);
        $this->assertNotNull(DB::table('economic_events')->where('public_id', $e->event->identity->publicId)->value('locked_at'));
    }

    public function test_queries_cannot_find_known_foreign_realizations_or_movements(): void
    {
        [,, $a] = $this->tenant();
        [,, $b] = $this->tenant();
        $e = $this->economicRecord($a);
        $account = $this->cashAccount($a);
        $r = $this->persistRealization($a, $e->commitments[0]->identity->publicId, $account->identity->publicId);
        $this->assertNull(app(FinancialRealizationRepository::class)->find($b, $r['public_id']));
        $this->assertNull(app(FinancialMovementRepository::class)->find($b, $r['movement_public_id']));
        $this->assertSame(0, app(FinancialMovementRepository::class)->page($b, new FinancialQuery)->total);
    }

    public function test_failure_after_pair_rolls_back_pair_commitment_barrier_and_audits(): void
    {
        [,, $ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $account = $this->cashAccount($ctx);
        $audit = DB::table('financial_revisions')->count();
        DB::statement("ALTER TABLE financial_revisions ADD CONSTRAINT reject_realization_audit CHECK(resource_type<>'realization')");
        try {
            $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $account->identity->publicId);
            $this->fail('Expected rollback');
        } catch (FinancialPersistenceFailure $f) {
            $this->assertNull($f->getPrevious());
        }
        $this->assertDatabaseCount('financial_realizations', 0);
        $this->assertDatabaseCount('financial_movements', 0);
        $this->assertSame(1, DB::table('financial_commitments')->value('version'));
        $this->assertNull(DB::table('economic_events')->value('locked_at'));
        $this->assertSame($audit, DB::table('financial_revisions')->count());
    }

    public function test_realized_facts_cannot_be_rewritten_or_deleted_in_postgresql(): void
    {
        [,, $ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $account = $this->cashAccount($ctx);
        $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $account->identity->publicId);
        foreach (['financial_realizations', 'financial_movements'] as $table) {
            foreach (['update', 'delete'] as $op) {
                try {
                    DB::transaction(function () use ($table, $op) {
                        if ($op === 'delete') {
                            DB::table($table)->delete();
                        } else {
                            DB::table($table)->update(['amount' => '1']);
                        }
                    });
                    $this->fail('Expected immutable fact');
                } catch (QueryException $f) {
                    $this->assertSame('23514', $f->getCode());
                }
            }
        }
    }

    public function test_idempotent_response_is_scoped_and_conflicting_reuse_is_rejected(): void
    {
        [,, $ctx] = $this->tenant();
        $key = (string) Str::uuid();
        $repo = app(FinancialLifecycleWriter::class);
        app(FinancialOperation::class)->run($ctx, true, function () use ($ctx, $key, $repo) {
            $repo->remember($ctx, $key, str_repeat('a', 64), ['public_id' => 'test-response']);
            $this->assertSame(['public_id' => 'test-response'], $repo->replay($ctx, $key, str_repeat('a', 64)));
        });
        $this->expectException(ApplicationFailure::class);
        app(FinancialOperation::class)->run($ctx, true, fn () => $repo->replay($ctx, $key, str_repeat('b', 64)));
    }

    public function test_incomplete_cash_pair_is_rejected_at_constraint_check(): void
    {
        [,, $ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $account = $this->cashAccount($ctx);
        $r = $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $account->identity->publicId);
        $row = (array) DB::table('financial_movements')->first();
        unset($row['id']);
        $row['public_id'] = (string) Str::uuid();
        $row['source_public_id'] = (string) Str::uuid();
        $this->expectException(QueryException::class);
        DB::table('financial_movements')->insert($row);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }
}
