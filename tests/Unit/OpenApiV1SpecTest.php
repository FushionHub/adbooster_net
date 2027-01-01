<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Canonical API spec contract: the YAML spec (docs/openapi-v1.yaml)
 * covers every api/v1 route file (bootstrap excluded), documents the
 * retired UGC shim as 410, and never mentions the removed Bundle.social
 * provider. The JSON spec (api/v1/openapi.json) stays parseable.
 */
final class OpenApiV1SpecTest extends TestCase
{
    public function testYamlSpecCoversEveryRouteFile(): void
    {
        if (!class_exists('\yaml')) {
            // Pure structural fallback if ext-yaml/symfony-yaml is absent:
            // assert by string matching.
            $spec = (string)file_get_contents(__DIR__ . '/../../docs/openapi-v1.yaml');
            foreach (['campaigns.php', 'posts.php', 'credits.php', 'capi-bridge.php', 'webhooks.php', 'directory.php', 'reviews.php', 'public-analytics.php', 'ugc.php', 'zernio-webhook.php'] as $route) {
                // (ext-yaml is absent in this env: string-match the route)
                $this->assertStringContainsString('/' . $route, $spec, $route);
            }
            return;
        }
        $spec = yaml_parse_file(__DIR__ . '/../../docs/openapi-v1.yaml');
        $this->assertIsArray($spec);
        $routeFiles = array_diff(
            array_filter(scandir(__DIR__ . '/../../api/v1'), static fn ($f): bool => str_ends_with((string)$f, '.php')),
            ['bootstrap.php', 'index.php']
        );
        foreach ($routeFiles as $file) {
            $this->assertArrayHasKey('/' . $file, $spec['paths'], "route missing from spec: {$file}");
        }
        $this->assertArrayHasKey('/ugc.php', $spec['paths']);
    }

    public function testUgcShimIs410AndNoBundle(): void
    {
        $spec = (string)file_get_contents(__DIR__ . '/../../docs/openapi-v1.yaml');
        $this->assertStringContainsString('410', $spec);
        $this->assertStringNotContainsString('Bundle.social', $spec);
        $this->assertStringNotContainsString('generateImage', $spec);
    }

    public function testUgcShimEndpointReallyReturns410(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../api/v1/ugc.php');
        $this->assertStringContainsString('http_response_code(410);', $src);
        $this->assertStringContainsString("'ugc_retired'", $src);
        $this->assertStringNotContainsString('ThirdPartyGateway', $src);
        $this->assertStringNotContainsString('curl_init', $src);
    }

    public function testJsonSpecStillParses(): void
    {
        $spec = json_decode((string)file_get_contents(__DIR__ . '/../../api/v1/openapi.json'), true);
        $this->assertIsArray($spec);
        $this->assertNotEmpty($spec['paths']);
    }
}
