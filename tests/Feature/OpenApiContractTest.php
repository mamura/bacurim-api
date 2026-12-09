<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('security')]
class OpenApiContractTest extends TestCase
{
    public function test_versioned_openapi_covers_published_routes_and_references_existing_documentation(): void
    {
        $spec = json_decode(file_get_contents(base_path('docs/openapi.json')), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('3.0.3', $spec['openapi']);
        $this->assertSame('0.8.0-rc.1', $spec['info']['version']);
        foreach (Route::getRoutes() as $route) {
            $path = '/'.$route->uri();
            if (! str_starts_with($path, '/api/v1/') && $path !== '/sanctum/csrf-cookie') {
                continue;
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $this->assertArrayHasKey(strtolower($method), $spec['paths'][$path], "$method $path");
            }
        }
        foreach ($spec['paths'] as $methods) {
            foreach ($methods as $operation) {
                $document = basename($operation['externalDocs']['url']);
                $this->assertFileExists(base_path('docs/'.$document));
                $this->assertArrayHasKey('422', $operation['responses']);
            }
        }
        $path = '/api/v1/organizations/{organization}/imports/{batch}/mapping';
        $mapping = $spec['paths'][$path]['post']['requestBody']['content']['application/json']['schema'];
        $this->assertContains('version', $mapping['required']);
        $this->assertContains('mapping', $mapping['required']);
        $this->assertSame('string', $spec['components']['schemas']['Money']['type']);
        $this->assertSame(['BRL'], $spec['components']['schemas']['ImportCandidate']['properties']['currency']['enum']);
    }
}
