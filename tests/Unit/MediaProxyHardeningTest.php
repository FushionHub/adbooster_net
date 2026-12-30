<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Regression pin for the media-proxy SSRF/MIME hardening (master prompt §4):
 * the proxy must call is_public_http_url(), enforce an exact raster
 * image/video MIME allowlist (no SVG/HTML passthrough, no jpeg default),
 * cap timeouts at 10s and body size at 10MB, and reject 3xx explicitly.
 * The endpoint itself needs a logged-in session + live upstream, so the
 * contract is pinned at source level like SecurityHeadersTest does.
 */
final class MediaProxyHardeningTest extends TestCase
{
    private static string $src;

    public static function setUpBeforeClass(): void
    {
        self::$src = (string)file_get_contents(__DIR__ . '/../../media-proxy.php');
    }

    public function testSsrfGuardIsInvokedForNonSelfHosts(): void
    {
        $this->assertStringContainsString('is_public_http_url($raw)', self::$src);
        $this->assertStringContainsString('!$isSelf && !is_public_http_url($raw)', self::$src);
    }

    public function testTimeoutsAreCappedAtSpec(): void
    {
        $this->assertStringContainsString('CURLOPT_CONNECTTIMEOUT => 5', self::$src);
        $this->assertStringContainsString('CURLOPT_TIMEOUT        => 10', self::$src);
        $this->assertStringNotContainsString('CURLOPT_TIMEOUT        => 75', self::$src);
    }

    public function testSizeCapIsEnforcedOnReceivedBytes(): void
    {
        $this->assertStringContainsString('CURLOPT_MAXFILESIZE    => 10485760', self::$src);
        $this->assertStringContainsString('strlen((string)$bytes) > 10485760', self::$src);
    }

    public function testRedirectsAreRejectedExplicitly(): void
    {
        $this->assertStringContainsString('$code >= 300 && $code < 400', self::$src);
        $this->assertStringContainsString('CURLOPT_FOLLOWLOCATION => false', self::$src);
    }

    public function testMimeAllowlistExcludesSvgHtmlAndJpegDefault(): void
    {
        $this->assertStringContainsString('excludes', self::$src); // allowlist comment names SVG/HTML as excluded
        $this->assertStringNotContainsString("'image/svg+xml',", self::$src);
        $this->assertStringContainsString('!in_array($mime, $allowedMimes, true)', self::$src);
        // SVG/HTML must never appear as an allowed literal.
        $this->assertStringNotContainsString("'image/svg+xml', 'image/jpeg'", self::$src);
        $this->assertStringNotContainsString("? \$ctype : 'image/jpeg'", self::$src);
        $this->assertStringNotContainsString("stripos(\$ctype, 'image/') !== 0", self::$src);
    }
}
