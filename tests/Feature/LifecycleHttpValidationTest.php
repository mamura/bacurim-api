<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FinancialTestCase;

#[Group('security')]
class LifecycleHttpValidationTest extends FinancialTestCase
{
    public static function invalidQueries(): array
    {
        $cases = [];
        foreach (['financial-realizations', 'financial-movements', 'financial-transfers'] as $resource) {
            foreach (['filter[effective_from]=0000-01-01', 'filter[effective_from]=2026-02-30', 'sort[]=amount', 'filter[organization_id]=1'] as $query) {
                $cases[] = [$resource, $query];
            }
        }

        return $cases;
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_financial_query_is_problem_details_without_sql(string $resource, string $query): void
    {
        [$u,$o] = $this->tenant();
        $this->loginAs($u);
        $response = $this->browserRequest('GET', "/api/v1/organizations/{$o->public_id}/$resource?$query")->assertUnprocessable()->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('status', 422);
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
    }

    public function test_lifecycle_preflight_allows_idempotency_with_credentials_only_for_approved_origin(): void
    {
        $path = '/api/v1/organizations/00000000-0000-4000-8000-000000000001/financial-transfers';
        $response = $this->browserRequest('OPTIONS', $path, headers: ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token,idempotency-key'])->assertNoContent();
        $response->assertHeader('Access-Control-Allow-Origin', 'http://bacurim.mamura.test')->assertHeader('Access-Control-Allow-Credentials', 'true');
        $this->assertContains('idempotency-key', array_map('trim', explode(',', strtolower((string) $response->headers->get('Access-Control-Allow-Headers')))));
        $this->assertSame([], $this->browserCookies);
        $denied = $this->browserRequest('OPTIONS', $path, headers: ['HTTP_ORIGIN' => 'http://bacurim.mamura.test.evil.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'idempotency-key'])->assertNoContent();
        $this->assertFalse($denied->headers->has('Access-Control-Allow-Origin'));
    }
}
