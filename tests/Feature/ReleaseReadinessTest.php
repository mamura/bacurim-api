<?php

namespace Tests\Feature;

use App\Http\Controllers\OperationsController;
use App\Modules\DataImport\Application\ManageImports;
use App\Modules\Financial\Application\Contracts\FinancialClock;
use App\Modules\Financial\Application\Data\RealizationInput;
use App\Modules\Financial\Application\UseCases\ManageFinancialCash;
use App\Modules\Financial\Application\UseCases\RegisterFinancialRealization;
use App\Modules\Financial\Domain\CommitmentNature;
use App\Modules\Financial\Domain\MovementDirection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class ReleaseReadinessTest extends FinancialTestCase
{
    use FinancialRecords, LifecycleFixtures;

    public function test_operational_endpoints_require_dedicated_secret_and_do_not_expose_tenant_data(): void
    {
        config(['operations.token' => str_repeat('x', 40), 'operations.version' => 'v0.8.0-rc.1']);
        $this->getJson('/api/v1/operations/ready')->assertNotFound();
        $this->getJson('/api/v1/operations/metrics', ['Authorization' => 'Bearer invalid'])->assertNotFound();
        $headers = ['Authorization' => 'Bearer '.str_repeat('x', 40)];
        $this->getJson('/api/v1/operations/ready', $headers)->assertOk()->assertExactJson(['status' => 'ready', 'version' => 'v0.8.0-rc.1']);
        $response = $this->get('/api/v1/operations/metrics', $headers)->assertOk();
        $this->assertStringContainsString('bacurim_requests_total', $response->getContent());
        $this->assertStringNotContainsString('organization', $response->getContent());
        $this->assertStringNotContainsString(str_repeat('x', 40), $response->getContent());
        config(['operations.token' => '']);
        $this->getJson('/api/v1/operations/ready', $headers)->assertNotFound();
    }

    public function test_dependency_failure_is_sanitized_and_prevents_readiness(): void
    {
        config(['operations.token' => str_repeat('x', 40)]);
        $database = DB::getFacadeRoot();
        $connection = DB::connection();
        try {
            DB::shouldReceive('connection')->andReturn($connection);
            DB::shouldReceive('select')->once()->with('select 1')->andThrow(new \RuntimeException('private database credentials'));
            $request = Request::create('/api/v1/operations/ready');
            $request->headers->set('Authorization', 'Bearer '.str_repeat('x', 40));
            $response = (new OperationsController)($request, 'ready');
            $this->assertSame(503, $response->getStatusCode());
            $this->assertSame('{"status":"unavailable"}', $response->getContent());
        } finally {
            DB::swap($database);
        }
    }

    public function test_import_to_settlement_reports_and_forecast_reconcile_with_bounded_reads_and_isolation(): void
    {
        $this->app->instance(FinancialClock::class, new class implements FinancialClock
        {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-09T12:00:00Z');
            }
        });
        [$user,$org,$ctx] = $this->tenant();
        [,$foreign] = $this->tenant();
        $seed = $this->economicRecord($ctx);
        $account = $this->cashAccount($ctx);
        app(ManageFinancialCash::class)->initialize($ctx, $account->identity->publicId, '1000', MovementDirection::In, '2026-01-01', 'Verified opening', (string) Str::uuid());
        $imports = app(ManageImports::class);
        $csv = "Description,Amount\n".implode("\n", array_map(fn ($i) => "Imported $i,10.00", range(1, 40)));
        $batch = $imports->upload($ctx, 'release.csv', $csv, (string) Str::uuid());
        $mapping = ['columns' => ['description' => 'Description', 'amount' => 'Amount'], 'defaults' => ['nature' => 'income', 'category_public_id' => $seed->event->category->identity->publicId, 'competence_date' => '2026-12-01', 'due_date' => '2026-12-15'], 'date_format' => 'Y-m-d', 'amount_format' => 'decimal_dot'];
        $imports->map($ctx, $batch['public_id'], 1, $mapping, (string) Str::uuid());
        $this->assertSame(40, $imports->confirm($ctx, $batch['public_id'], 2, (string) Str::uuid())['counts']['confirmed']);
        $commitment = DB::table('financial_commitments')->join('economic_events', 'economic_events.public_id', '=', 'financial_commitments.event_public_id')->where('economic_events.origin', 'import')->value('financial_commitments.public_id');
        app(RegisterFinancialRealization::class)->execute($ctx, $commitment, new RealizationInput($account->identity->publicId, '4', '2026-12-09', 1, (string) Str::uuid()), CommitmentNature::Receivable);
        $this->loginAs($user);
        $base = "/api/v1/organizations/{$org->public_id}";
        DB::enableQueryLog();
        $this->browserRequest('GET', "$base/reports/financial-result?from=2026-12-01&through=2026-12-31")->assertOk()->assertJsonPath('data.income', '400.00');
        $this->assertLessThan(100, count(DB::getQueryLog()));
        DB::flushQueryLog();
        $this->browserRequest('GET', "$base/forecast")->assertOk()->assertJsonPath('data.initial_balance', '1004.00')->assertJsonPath('data.months.0.expected_inflows', '496.00');
        $this->assertLessThan(100, count(DB::getQueryLog()));
        DB::disableQueryLog();
        $this->browserRequest('GET', "/api/v1/organizations/{$foreign->public_id}/forecast")->assertForbidden();
        $this->browserRequest('GET', "$base/reports/financial-result?from=invalid&through=2026-12-31")->assertUnprocessable();
        $this->assertDatabaseCount('financial_import_sources', 40);
    }
}
