<?php

namespace Tests\Feature;

use App\Modules\DataImport\Application\ManageImports;
use App\Modules\Financial\Infrastructure\Persistence\FinancialPersistenceFailure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialRecords;
use Tests\Support\FinancialTestCase;
use Tests\Support\ImportFiles;
use Tests\Support\LifecycleFixtures;

#[Group('security')]
class FinancialImportTest extends FinancialTestCase
{
    use FinancialRecords,ImportFiles,LifecycleFixtures;

    private function command(string $method, string $url, array $data, ?string $key = null): TestResponse
    {
        return $this->browserRequest($method, $url, $data, ['HTTP_IDEMPOTENCY_KEY' => $key ?? (string) Str::uuid()]);
    }

    private function mapping(string $category): array
    {
        return ['columns' => ['description' => 'Description', 'amount' => 'Amount', 'competence_date' => 'Competence', 'due_date' => 'Due'], 'defaults' => ['nature' => 'income', 'category_public_id' => $category], 'date_format' => 'd/m/Y', 'amount_format' => 'decimal_comma'];
    }

    private function uploadFile(string $url, string $name, string $bytes): TestResponse
    {
        app('auth')->shouldUse('web');
        app('auth')->forgetGuards();
        app()->forgetInstance('auth.driver');
        app('session')->forgetDrivers();
        app()->forgetInstance('session.store');
        $server = ['HTTP_HOST' => 'api-bacurim.mamura.test', 'HTTP_ORIGIN' => 'http://bacurim.mamura.test', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_XSRF_TOKEN' => $this->browserCookies['XSRF-TOKEN'], 'HTTP_IDEMPOTENCY_KEY' => (string) Str::uuid()];
        $response = $this->call('POST', $url, [], $this->browserCookies, ['file' => UploadedFile::fake()->createWithContent($name, $bytes)], $server);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->browserCookies[$cookie->getName()] = $cookie->getValue();
        }

        return $response;
    }

    public function test_upload_mapping_review_and_confirmation_preserve_lines_and_require_explicit_financial_write(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/imports";
        $csv = "Description;Amount;Competence;Due\nSale one;40,10;01/12/2026;15/12/2026\n\nSale two;12,30;31/02/2026;20/12/2026\n";
        $batch = $this->uploadFile($base, 'ledger.csv', $csv)->assertCreated()->json('data');
        $id = $batch['public_id'];
        $this->command('POST', "$base/$id/mapping", ['version' => 1, 'mapping' => $this->mapping($e->event->category->identity->publicId)])->assertOk()->assertJsonPath('data.counts.ready', 1)->assertJsonPath('data.counts.invalid', 1);
        $rows = $this->browserRequest('GET', "$base/$id/rows")->assertOk()->assertJsonPath('data.0.row_number', 2)->assertJsonPath('data.1.row_number', 4)->json('data');
        $this->assertArrayNotHasKey('operation_key', $rows[0]);
        $this->assertDatabaseCount('economic_events', 1);
        $key = (string) Str::uuid();
        $first = $this->command('POST', "$base/$id/confirmation", ['version' => 2], $key)->assertOk()->assertJsonPath('data.status', 'partial')->assertJsonPath('data.counts.confirmed', 1)->json();
        $this->assertEquals($first, $this->command('POST', "$base/$id/confirmation", ['version' => 2], $key)->assertOk()->json());
        $this->assertDatabaseCount('financial_import_sources', 1);
        $candidate = ['description' => 'Sale two', 'nature' => 'income', 'amount' => '12.30', 'competence_date' => '2026-02-28', 'due_date' => '2026-12-20', 'category_public_id' => $e->event->category->identity->publicId];
        $this->command('PATCH', "$base/$id/rows/{$rows[1]['public_id']}", ['version' => 3, 'candidate' => $candidate])->assertOk()->assertJsonPath('data.version', 4);
        $this->command('POST', "$base/$id/confirmation", ['version' => 4])->assertOk()->assertJsonPath('data.status', 'confirmed')->assertJsonPath('data.counts.confirmed', 2);
        $this->assertDatabaseCount('economic_events', 3);
        $this->assertDatabaseCount('financial_import_sources', 2);
        $this->assertSame(['import'], DB::table('economic_events')->where('description', 'like', 'Sale%')->distinct()->pluck('origin')->all());
    }

    public function test_possible_duplicates_need_acknowledgment_and_confirmed_rows_are_immutable(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $use = app(ManageImports::class);
        $batch = $use->upload($ctx, 'duplicates.csv', "Description;Amount;Competence;Due\nSame;10,00;01/12/2026;15/12/2026\nSame;10,00;01/12/2026;15/12/2026", (string) Str::uuid());
        $id = $batch['public_id'];
        $use->map($ctx, $id, 1, $this->mapping($e->event->category->identity->publicId), (string) Str::uuid());
        $use->confirm($ctx, $id, 2, (string) Str::uuid());
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/imports/$id";
        $rows = $this->browserRequest('GET', "$base/rows")->assertOk()->json('data');
        $this->assertSame('confirmed', $rows[0]['status']);
        $this->assertContains('import.possible_duplicate', $rows[1]['errors']);
        $this->command('PATCH', "$base/rows/{$rows[0]['public_id']}", ['version' => 3, 'candidate' => $rows[0]['candidate']])->assertConflict()->assertJsonPath('code', 'import.confirmed_row');
        $this->command('PATCH', "$base/rows/{$rows[1]['public_id']}", ['version' => 3, 'candidate' => $rows[1]['candidate'], 'accept_duplicate' => true])->assertOk();
        $this->command('POST', "$base/confirmation", ['version' => 4])->assertOk()->assertJsonPath('data.counts.confirmed', 2);
        $this->assertDatabaseCount('financial_import_sources', 2);
    }

    public function test_realized_import_uses_realization_pair_and_preserves_source(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $a = $this->cashAccount($ctx);
        $use = app(ManageImports::class);
        $b = $use->upload($ctx, 'paid.csv', "Description,Amount\nPaid sale,30.10", (string) Str::uuid());
        $mapping = ['columns' => ['description' => 'Description', 'amount' => 'Amount'], 'defaults' => ['nature' => 'income', 'category_public_id' => $e->event->category->identity->publicId, 'competence_date' => '2026-01-15', 'due_date' => '2026-02-15', 'account_public_id' => $a->identity->publicId, 'effective_date' => '2026-03-01'], 'amount_format' => 'decimal_dot', 'date_format' => 'Y-m-d'];
        $use->map($ctx, $b['public_id'], 1, $mapping, (string) Str::uuid());
        $r = $use->confirm($ctx, $b['public_id'], 2, (string) Str::uuid());
        $this->assertSame('confirmed', $r['status']);
        $this->assertDatabaseCount('financial_realizations', 1);
        $this->assertDatabaseCount('financial_movements', 1);
        $this->assertSame('30.10', DB::table('financial_movements')->value('amount'));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function test_foreign_batches_and_references_remain_private_and_viewer_cannot_upload(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        [,, $other] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $foreign = $this->economicRecord($other);
        $use = app(ManageImports::class);
        $b = $use->upload($other, 'foreign.csv', "Description,Amount\nForeign,10", (string) Str::uuid());
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/imports";
        $this->browserRequest('GET', "$base/{$b['public_id']}")->assertNotFound();
        $this->browserRequest('GET', "$base/{$b['public_id']}/rows")->assertNotFound();
        $local = $use->upload($ctx, 'local.csv', "Description;Amount;Competence;Due\nOther;10;01/12/2026;01/12/2026", (string) Str::uuid());
        $this->command('POST', "$base/{$local['public_id']}/mapping", ['version' => 1, 'mapping' => $this->mapping($foreign->event->category->identity->publicId)])->assertOk()->assertJsonPath('data.counts.invalid', 1);
        DB::table('organization_memberships')->where('public_id', $ctx->membershipPublicId)->update(['role' => 'viewer']);
        $this->uploadFile($base, 'denied.csv', "Description,Amount\nDenied,10")->assertForbidden();
        $this->browserRequest('GET', "$base/{$local['public_id']}")->assertOk();
    }

    public function test_invalid_uploads_and_formulas_are_rejected_before_creating_batch(): void
    {
        [$u,$o,$ctx] = $this->tenant();
        $this->loginAs($u);
        $base = "/api/v1/organizations/{$o->public_id}/imports";
        $this->uploadFile($base, 'broken.xlsx', 'not a zip')->assertUnprocessable();
        $this->uploadFile($base, 'formula.xlsx', $this->spreadsheet(true))->assertUnprocessable();
        $this->uploadFile($base, 'duplicate.csv', "Same,Same\n1,2")->assertUnprocessable();
        $this->assertDatabaseCount('data_import_batches', 0);
    }

    public function test_systemic_financial_failure_rolls_back_confirmation_and_import_links(): void
    {
        [,, $ctx] = $this->tenant();
        $e = $this->economicRecord($ctx);
        $use = app(ManageImports::class);
        $b = $use->upload($ctx, 'rows.csv', "Description;Amount;Competence;Due\nOne;10,00;01/12/2026;15/12/2026", (string) Str::uuid());
        $use->map($ctx, $b['public_id'], 1, $this->mapping($e->event->category->identity->publicId), (string) Str::uuid());
        DB::statement('ALTER TABLE financial_import_sources ADD CONSTRAINT reject_import_source CHECK(false)');
        try {
            $use->confirm($ctx, $b['public_id'], 2, (string) Str::uuid());
            $this->fail('Expected rollback');
        } catch (FinancialPersistenceFailure $f) {
            $this->assertNull($f->getPrevious());
        }
        $this->assertDatabaseCount('economic_events', 1);
        $this->assertDatabaseCount('financial_import_sources', 0);
        $this->assertSame(2, $use->read($ctx, $b['public_id'])['version']);
        $this->assertSame('ready', $use->rows($ctx, $b['public_id'], 1, 100)->items[0]['status']);
    }
}
