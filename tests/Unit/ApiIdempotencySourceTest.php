<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Source pins: bootstrap idempotency gate (replay + 409 + store in
 * jsonResponse), webhook double-auth removal, SDK Retry-After fix,
 * OpenAPI spec validity + developer-docs generation, CI node check.
 */
final class ApiIdempotencySourceTest extends TestCase
{
    public function testBootstrapGateAndStore(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../api/v1/bootstrap.php');
        $this->assertStringContainsString('function apiIdempotencyGate', $src);
        $this->assertStringContainsString('IdempotencyInProgress', $src);
        $this->assertStringContainsString("['campaigns.php', 'posts.php']", $src);
        $this->assertStringContainsString('API_IDEMPOTENCY_CTX', $src);
    }

    public function testWebhookDoubleAuthRemoved(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../api/v1/webhooks.php');
        // Only bootstrap's own call remains (in bootstrap.php itself).
        $this->assertStringNotContainsString('$auth = authenticateApiKey();', $src);
        $this->assertStringContainsString('double-count', $src);
    }

    public function testSdkRetryAfterAndIdempotency(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../sdk-publish/adsbooster.js');
        $this->assertStringContainsString("res.headers.get('retry-after')", $src);
        $this->assertStringContainsString('err.retryAfter', $src);
        $this->assertStringNotContainsString('err.details.__headers', $src);
        $this->assertStringContainsString("'Idempotency-Key'", $src);
        $served = (string)file_get_contents(__DIR__ . '/../../api/v1/sdk/adsbooster.js');
        $this->assertSame($src, $served, 'served SDK build must stay byte-identical to sdk-publish copy');
    }

    public function testOpenApiSpecParsesAndCoversRoutes(): void
    {
        $spec = json_decode((string)file_get_contents(__DIR__ . '/../../api/v1/openapi.json'), true);
        $this->assertIsArray($spec);
        foreach (['/campaigns.php', '/posts.php', '/credits.php', '/directory.php', '/reviews.php', '/public-analytics.php', '/capi-bridge.php', '/webhooks.php', '/zernio-webhook.php', '/ugc.php'] as $path) {
            $this->assertArrayHasKey($path, $spec['paths'] ?? [], $path);
        }
        $docs = (string)file_get_contents(__DIR__ . '/../../developer-docs.php');
        $this->assertStringContainsString("api/v1/openapi.json", $docs);
        $this->assertStringNotContainsString('bndl_post_', $docs);
        $this->assertStringNotContainsString('>422<', $docs);
    }
}
