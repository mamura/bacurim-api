<?php

namespace Tests\Integration\Security;

use App\Modules\Financial\Application\UseCases\ManageFinancialCash;
use App\Modules\Financial\Domain\MovementDirection;
use App\Modules\IdentityAccess\Application\UseCases\ManageOrganizationMembers;
use App\Modules\IdentityAccess\Infrastructure\Persistence\Eloquent\Models\MembershipRecord;
use App\Modules\IdentityAccess\Infrastructure\Persistence\Eloquent\Models\UserRecord;
use App\SharedKernel\Application\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class LifecycleAuthorizationTest extends FinancialTestCase
{
    use FinancialRecords,LifecycleFixtures;

    private function postCash(string $url, array $body, ?string $key = null): TestResponse
    {
        return $this->browserRequest('POST', $url, $body, ['HTTP_IDEMPOTENCY_KEY' => $key ?? (string) Str::uuid()]);
    }

    public static function roles(): array
    {
        return [['owner', true], ['admin', true], ['member', true], ['viewer', false]];
    }

    #[DataProvider('roles')]
    public function test_all_lifecycle_mutations_and_reads_obey_business_role(string $role, bool $allowed): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $b = $this->cashAccount($ctx);
        $e = $this->economicRecord($ctx);
        $unrealized = $this->economicRecord($ctx);
        $new = $this->economicRecord($ctx);
        $r = $this->persistRealization($ctx, $e->commitments[0]->identity->publicId, $a->identity->publicId);
        $cash = app(ManageFinancialCash::class);
        $cash->initialize($ctx, $a->identity->publicId, '0', MovementDirection::In, '2026-01-01', 'Verified opening', (string) Str::uuid());
        DB::table('organization_memberships')->where('public_id', $ctx->membershipPublicId)->update(['role' => $role]);
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}";
        $c = $e->commitments[0]->identity->publicId;
        $this->postCash("$base/financial-commitments/$c/adjustments", ['version' => 2, 'valid_amount' => '90', 'reason' => 'Discount'])->assertStatus($allowed ? 200 : 403);
        $this->postCash("$base/financial-movements/{$r['movement_public_id']}/reversal", ['effective_date' => '2026-03-01', 'reason' => 'Wrong receipt'])->assertStatus($allowed ? 201 : 403);
        $this->postCash("$base/financial-commitments/$c/cancellation", ['version' => $allowed ? 4 : 2, 'reason' => 'Cancel remainder'])->assertStatus($allowed ? 200 : 403);
        $this->postCash("$base/economic-events/{$unrealized->event->identity->publicId}/cancellation", ['version' => 1, 'reason' => 'Wrong event'])->assertStatus($allowed ? 200 : 403);
        $this->postCash("$base/financial-transfers", ['source_account_public_id' => $a->identity->publicId, 'destination_account_public_id' => $b->identity->publicId, 'amount' => '10', 'effective_date' => '2026-03-01'])->assertStatus($allowed ? 201 : 403);
        $this->postCash("$base/financial-accounts/{$b->identity->publicId}/opening-balance", ['amount' => '0', 'direction' => 'in', 'effective_date' => '2026-01-01', 'reason' => 'Verified opening'])->assertStatus($allowed ? 201 : 403);
        $this->postCash("$base/financial-commitments/{$new->commitments[0]->identity->publicId}/receipts", ['account_public_id' => $a->identity->publicId, 'amount' => '10', 'effective_date' => '2026-03-01', 'version' => 1])->assertStatus($allowed ? 201 : 403);
        foreach (['/financial-realizations', "/financial-realizations/{$r['public_id']}", '/financial-movements', "/financial-movements/{$r['movement_public_id']}", '/financial-transfers', "/financial-accounts/{$a->identity->publicId}/balance", "/financial-accounts/{$a->identity->publicId}/movements", "/financial-commitments/$c/history", "/economic-events/{$e->event->identity->publicId}/history"] as $path) {
            $this->browserRequest('GET', $base.$path)->assertOk();
        }
        if (! $allowed) {
            $this->assertDatabaseCount('financial_movements', 1);
            $this->assertDatabaseCount('financial_transfers', 0);
            $this->assertSame(2, DB::table('financial_commitments')->where('public_id', $c)->value('version'));
        }
    }

    public function test_consultant_does_not_gain_cross_tenant_cash_access_or_replay_after_revocation(): void
    {
        $u = UserRecord::factory()->consultant()->create();
        [,$a,$ctxA] = $this->tenant('owner', $u);
        [,$b,$ctxB] = $this->tenant('owner', $u);
        $aa = $this->cashAccount($ctxA);
        $ab = $this->cashAccount($ctxB);
        $ea = $this->economicRecord($ctxA);
        $eb = $this->economicRecord($ctxB);
        $r = $this->persistRealization($ctxB, $eb->commitments[0]->identity->publicId, $ab->identity->publicId);
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$a->public_id}";
        $c = $eb->commitments[0]->identity->publicId;
        foreach (["/financial-realizations/{$r['public_id']}", "/financial-movements/{$r['movement_public_id']}", "/financial-accounts/{$ab->identity->publicId}/balance", "/financial-accounts/{$ab->identity->publicId}/movements", "/financial-commitments/$c/history"] as $path) {
            $this->browserRequest('GET', $base.$path)->assertNotFound();
        }
        $this->browserRequest('GET', "$base/financial-movements?filter[account_public_id]={$ab->identity->publicId}")->assertOk()->assertJsonCount(0, 'data');
        $this->postCash("$base/financial-commitments/$c/adjustments", ['version' => 2, 'valid_amount' => '90', 'reason' => 'Foreign'])->assertNotFound();
        $this->postCash("$base/financial-movements/{$r['movement_public_id']}/reversal", ['effective_date' => '2026-03-01', 'reason' => 'Foreign'])->assertNotFound();
        $this->postCash("$base/financial-transfers", ['source_account_public_id' => $aa->identity->publicId, 'destination_account_public_id' => $ab->identity->publicId, 'amount' => '10', 'effective_date' => '2026-03-01'])->assertNotFound();
        $key = (string) Str::uuid();
        $p = ['account_public_id' => $aa->identity->publicId, 'amount' => '10', 'effective_date' => '2026-03-01', 'version' => 1];
        $url = "$base/financial-commitments/{$ea->commitments[0]->identity->publicId}/receipts";
        $this->postCash($url, $p, $key)->assertCreated();
        $admin = UserRecord::factory()->create();
        $m = MembershipRecord::factory()->create(['user_id' => $admin->id, 'organization_id' => $a->id, 'role' => 'owner']);
        $adminCtx = new TenantContext($a->id, $a->public_id, $admin->public_id, $admin->version, $m->public_id, $m->version);
        app(ManageOrganizationMembers::class)->revoke($adminCtx, $ctxA->membershipPublicId, 1);
        $this->postCash($url, $p, $key)->assertForbidden();
        $this->browserRequest('GET', "/api/v1/organizations/{$b->public_id}/financial-realizations")->assertOk()->assertJsonCount(1, 'data');
        $this->assertDatabaseCount('financial_movements', 2);
        $this->assertFalse(app('request')->attributes->has(TenantContext::class));
    }

    public function test_known_key_is_not_a_replay_capability_for_another_actor(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $e = $this->economicRecord($ctx);
        $this->loginAs($u);
        $key = (string) Str::uuid();
        $p = ['account_public_id' => $a->identity->publicId, 'amount' => '10', 'effective_date' => '2026-03-01', 'version' => 1];
        $url = "/api/v1/organizations/{$o->public_id}/financial-commitments/{$e->commitments[0]->identity->publicId}/receipts";
        $this->postCash($url, $p, $key)->assertCreated();
        $other = UserRecord::factory()->create();
        MembershipRecord::factory()->create(['user_id' => $other->id, 'organization_id' => $o->id, 'role' => 'owner']);
        $this->loginAs($other);
        $this->postCash($url, $p, $key)->assertConflict()->assertJsonPath('code', 'financial.idempotency_conflict');
        $this->assertDatabaseCount('financial_realizations', 1);
    }

    public function test_postgresql_foreign_account_reference_is_rejected_without_application_filters(): void
    {
        [,, $a] = $this->tenant();
        [,, $b] = $this->tenant();
        $aa = $this->cashAccount($a);
        $ab = $this->cashAccount($b);
        $e = $this->economicRecord($a);
        $this->persistRealization($a, $e->commitments[0]->identity->publicId, $aa->identity->publicId);
        $row = (array) DB::table('financial_movements')->first();
        unset($row['id']);
        $row['public_id'] = (string) Str::uuid();
        $row['account_public_id'] = $ab->identity->publicId;
        $this->expectException(QueryException::class);
        DB::table('financial_movements')->insert($row);
    }

    public function test_financial_mutation_still_requires_csrf(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $a = $this->cashAccount($ctx);
        $e = $this->economicRecord($ctx);
        $this->loginAs($u);
        $this->browserRequest('POST', "/api/v1/organizations/{$o->public_id}/financial-commitments/{$e->commitments[0]->identity->publicId}/receipts", ['account_public_id' => $a->identity->publicId, 'amount' => '1', 'effective_date' => '2026-03-01', 'version' => 1], ['HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid()], false)->assertStatus(419);
        $this->assertDatabaseCount('financial_movements', 0);
    }
}
