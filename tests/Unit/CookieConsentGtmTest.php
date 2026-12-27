<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';

/**
 * Regression tests for the consent-gated Google Tag Manager integration.
 *
 * The container (GTM-NZDVJ9PK) must never be requested before the visitor
 * has made an explicit analytics/marketing choice, and the consent banner
 * must keep working across public, authenticated and admin layouts.
 *
 * These tests render includes/cookie_consent.php exactly as a page would
 * and assert on the emitted HTML/JS contract. They need no database.
 */
final class CookieConsentGtmTest extends TestCase
{
    private static string $rendered = '';

    public static function setUpBeforeClass(): void
    {
        $_SESSION = [];

        ob_start();
        require __DIR__ . '/../../includes/cookie_consent.php';
        self::$rendered = (string)ob_get_clean();
    }

    public function testGtmContainerIsConfigured(): void
    {
        $this->assertStringContainsString('GTM-NZDVJ9PK', self::$rendered);
        $this->assertStringContainsString('googletagmanager.com/gtm.js?id=', self::$rendered);
    }

    public function testNoStaticGtmScriptTagIsEmitted(): void
    {
        // A static <script async src=".../gtm.js"> in the markup would load
        // tracking on every page view before any consent choice exists. The
        // loader must create the element at runtime instead.
        $this->assertDoesNotMatchRegularExpression(
            '#<script[^>]+googletagmanager\.com/gtm\.js#i',
            self::$rendered,
            'A static GTM script tag would bypass consent gating.'
        );
    }

    public function testNoNoscriptTrackingFallbackIsEmitted(): void
    {
        // Without JavaScript no consent choice can be made, so a noscript
        // tracking iframe would fire for visitors who never consented.
        $this->assertStringNotContainsString('<noscript', self::$rendered);
    }

    public function testConsentModeDefaultsArePushedBeforeTheContainerLoads(): void
    {
        $defaultPos = strpos(self::$rendered, "'consent', 'default'");
        $scriptPos = strpos(self::$rendered, "googletagmanager.com/gtm.js?id=");

        $this->assertNotFalse($defaultPos, 'Consent Mode default must be pushed.');
        $this->assertNotFalse($scriptPos, 'GTM loader must exist.');
        $this->assertLessThan(
            $scriptPos,
            $defaultPos,
            'Consent Mode defaults must be registered before gtm.js is requested.'
        );
        $this->assertStringContainsString("'consent', 'update'", self::$rendered);
    }

    public function testTrackingLoadsOnlyThroughTheConsentGate(): void
    {
        // The only call site that may request GTM is loadTracking(), which
        // requires analytics or marketing consent (or an already-live
        // container receiving a consent update).
        $this->assertStringContainsString(
            'if (analytics || marketing || window._adsbooster_gtm_loaded)',
            self::$rendered
        );
        $this->assertStringContainsString('function loadTracking(', self::$rendered);
    }

    public function testBaseUrlFallbackSupportsSubdirectoryInstalls(): void
    {
        // A bare '/includes/...' fallback 404s on subdirectory installs
        // (e.g. http://localhost/adsbooster), silently dropping consent
        // records. The server-derived BASE_URL must be the fallback.
        $this->assertStringNotContainsString(
            "window.BASE_URL || ''",
            self::$rendered,
            'Consent handler URL must fall back to the server-derived BASE_URL.'
        );
        $this->assertStringContainsString('var baseUrl = window.BASE_URL ||', self::$rendered);
    }

    public function testPreferencesControlIsAvailableAfterTheInitialChoice(): void
    {
        $this->assertStringContainsString('id="cookie-prefs-fab"', self::$rendered);
        $this->assertStringContainsString('aria-label="Open cookie preferences"', self::$rendered);
        // Hidden by default; the script reveals it once consent exists.
        $this->assertMatchesRegularExpression(
            '#<button id="cookie-prefs-fab" class="d-none"#',
            self::$rendered
        );
    }

    public function testPrefsCookieReaderAcceptsPhpEncodedValues(): void
    {
        // The Privacy Center writes this cookie via PHP setcookie(), which
        // URL-encodes it; the banner writes it raw. Both must parse.
        $this->assertStringContainsString('function readPrefsCookie()', self::$rendered);
        $this->assertStringContainsString('decodeURIComponent(raw)', self::$rendered);
    }

    public function testBannerAndSettingsPanelsArePresent(): void
    {
        $this->assertStringContainsString('id="cookie-consent-banner"', self::$rendered);
        $this->assertStringContainsString('id="cookie-settings-panel"', self::$rendered);
        $this->assertStringContainsString('data-cookie="analytics"', self::$rendered);
        $this->assertStringContainsString('data-cookie="marketing"', self::$rendered);
    }
}
