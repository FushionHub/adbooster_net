<?php declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Global HTTP security headers (includes/security.php) — the set is pure
 * and must never regress to missing nosniff / frame protection; HSTS must
 * only appear over HTTPS.
 */
final class SecurityHeadersTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/includes/security.php';
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
    }

    public function testBaselineHeadersPresentOnHttp(): void
    {
        unset($_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
        $h = adsbooster_security_headers();
        self::assertSame('nosniff', $h['X-Content-Type-Options']);
        self::assertSame('SAMEORIGIN', $h['X-Frame-Options']);
        self::assertSame("frame-ancestors 'self'", $h['Content-Security-Policy']);
        self::assertArrayHasKey('Referrer-Policy', $h);
        self::assertArrayHasKey('Permissions-Policy', $h);
        self::assertArrayNotHasKey('Strict-Transport-Security', $h, 'HSTS must not be sent over plain HTTP');
    }

    public function testHstsOnlyOverHttps(): void
    {
        $_SERVER['HTTPS'] = 'on';
        $h = adsbooster_security_headers();
        self::assertStringContainsString('max-age=31536000', $h['Strict-Transport-Security'] ?? '');

        unset($_SERVER['HTTPS']);
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $h2 = adsbooster_security_headers();
        self::assertArrayHasKey('Strict-Transport-Security', $h2, 'proxied HTTPS counts too');
    }
}
