<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../api/v1/webhooks.php';

/**
 * Outbound webhook SSRF gate: user-registered targets must be public
 * http(s) URLs with no userinfo — at registration, test ping and every
 * delivery. Literal private/loopback/link-local targets refuse without
 * DNS (deterministic offline); a real public host is DNS-dependent, so
 * it is only asserted when it resolves (skipped otherwise, not faked).
 */
final class WebhookSsrfTest extends TestCase
{
    public function testPrivateAndMalformedTargetsRefused(): void
    {
        foreach ([
            'http://127.0.0.1/hook',
            'http://localhost/hook',
            'http://10.0.0.5/hook',
            'http://192.168.1.10/hook',
            'http://172.16.0.1/hook',
            'http://169.254.169.254/latest/meta-data/',
            'http://[::1]/hook',
            'ftp://example.com/hook',
            'https://user:pass@example.com/hook',
            'not-a-url',
            '',
        ] as $url) {
            $this->assertFalse(WebhookSender::isAllowedTarget($url), $url);
        }
    }

    public function testPublicHostAllowedWhenItResolves(): void
    {
        if (is_public_http_url('https://example.com/hook')) {
            $this->assertTrue(WebhookSender::isAllowedTarget('https://example.com/hook'));
        } else {
            $this->markTestSkipped('example.com did not resolve to a public address in this environment');
        }
    }

    public function testSourcePinsDialTimeGuardAndNoRedirectFollow(): void
    {
        $src = (string)file_get_contents(__DIR__ . '/../../api/v1/webhooks.php');
        $this->assertStringContainsString('isAllowedTarget((string)($webhook[\'target_url\']', $src);
        $this->assertStringContainsString('isAllowedTarget((string)($hook[\'target_url\']', $src);
        $this->assertStringContainsString('CURLOPT_FOLLOWLOCATION, false', $src);

        $scanner = (string)file_get_contents(__DIR__ . '/../../modules/policy_scanner.php');
        $this->assertStringContainsString('!function_exists(\'is_public_http_url\') || !is_public_http_url($url)', $scanner);
        $this->assertStringContainsString('CURLOPT_FOLLOWLOCATION => false', $scanner);
    }
}
