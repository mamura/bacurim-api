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
}
