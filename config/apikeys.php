<?php declare(strict_types=1);

/**
 * Central API Keys Store — Adsbooster.net
 *
 * Single source of truth for ALL live integration credentials:
 * the Zernio gateway (organic + paid), Google (sign-in identity),
 * AI models (Groq / Gemini / NVIDIA NIM, text only), payments,
 * email/SMTP, scraper.
 *
 * Priority order for every key (see api_key() below):
 *   1. PHP constant defined here (deploy-time override)
 *   2. Environment variable (production-safe)
 *   3. `site_settings` DB row (editable from Admin CMS)
 *
 * To go live: fill the empty '' values below OR set env vars
 * OR update the matching site_settings rows from Admin → Settings.
 */

// ── Unified Third-Party Gateway (Zernio) ──
// SECURITY: NEVER commit live keys. Until December 2026 this file carried
// LIVE credentials in source control — every one of them has been exposed
// and MUST be rotated at the provider before production use. Supply real
// values through keys.local.php / environment variables / site_settings.
// REMOVED: BUNDLE_SOCIAL_API_KEY / BUNDLE_SOCIAL_BASE_URL — Bundle.social
// is no longer a provider (organic publishing runs on Zernio V2).
defined('ZERNIO_API_KEY')         or define('ZERNIO_API_KEY', '');
defined('ZERNIO_BASE_URL')        or define('ZERNIO_BASE_URL', 'https://api.zernio.com/v2');

// ── Local development key overrides ──
// `config/keys.local.php` is never web-served (see .htaccess) and is
// git-ignored. It is loaded FIRST so it can fill any blanks below.
$__localKeys = __DIR__ . '/keys.local.php';
if (is_readable($__localKeys)) {
    /** @var array<string,string> $__local */
    $__local = (static function () use ($__localKeys): array {
        $v = (static function () use ($__localKeys) { return require $__localKeys; })();
        return is_array($v) ? $v : [];
    })();
    foreach ($__local as $__k => $__v) {
        if (is_string($__v) && $__v !== '' && !defined($__k)) {
            define($__k, $__v);
        }
    }
    unset($__local, $__k, $__v);
}
unset($__localKeys);

// REMOVED: direct platform OAuth app credentials (META_APP_ID,
// META_APP_SECRET, TIKTOK_CLIENT_KEY/SECRET, SNAPCHAT_CLIENT_ID/SECRET,
// TWITTER_CLIENT_ID/SECRET, LINKEDIN_CLIENT_ID/SECRET). No traditional
// platform OAuth flow exists anymore — 100% of external platform traffic
// flows through the Zernio gateway above, and no direct platform
// token is ever stored or exchanged.

// ── Google: login identity only ──
// Google Calendar / Business connections flow through the Zernio
// gateway. This client pair is used exclusively for the
// "Sign in with Google" identity flow (users.google_id).
defined('GOOGLE_CLIENT_ID')     or define('GOOGLE_CLIENT_ID', '');
defined('GOOGLE_CLIENT_SECRET') or define('GOOGLE_CLIENT_SECRET', '');

// ── AI Models ──
// SECURITY: never commit live credentials. Leave these empty and supply the
// real values through one of the three supported channels:
//   1. Environment variables (recommended in production)
//   2. `config/keys.local.php` (development only — blocked by .htaccess + .gitignore)
//   3. `site_settings` rows, editable from Admin → Settings
defined('GROQ_API_KEY')       or define('GROQ_API_KEY', '');
defined('GEMINI_API_KEY')     or define('GEMINI_API_KEY', '');
defined('NVIDIA_API_KEY')     or define('NVIDIA_API_KEY', '');
defined('NVIDIA_BASE_URL')    or define('NVIDIA_BASE_URL', 'https://integrate.api.nvidia.com/v1');

// REMOVED: AI image/video renderer keys (REPLICATE_API_TOKEN, FAL_KEY,
// RUNWAY_API_KEY). The UGC image/video engines were deleted (2026-12);
// media is attached by direct upload. No consumer remains — do not
// reintroduce image/video generation keys.

// ── Scraper ──
defined('FIRECRAWL_API_KEY') or define('FIRECRAWL_API_KEY', '');

// ── Payments: Paystack (intentionally unconfigured — stays hidden) ──
// PaymentGateways treats a gateway with missing credentials as switched
// off: it disappears from the checkout UI and the payment processor
// refuses it server-side. Enter real keys here (or in Admin → Settings)
// and it activates automatically.
defined('PAYSTACK_PUBLIC_KEY') or define('PAYSTACK_PUBLIC_KEY', '');
defined('PAYSTACK_SECRET_KEY') or define('PAYSTACK_SECRET_KEY', '');
// Optional dedicated webhook signing secret. When empty the API secret
// key is used to verify the `x-paystack-signature` HMAC-SHA512 header.
defined('PAYSTACK_WEBHOOK_SECRET') or define('PAYSTACK_WEBHOOK_SECRET', '');

// ── Payments: Flutterwave (v3 API — api.flutterwave.com/v3) ──
// SECURITY: the previously committed LIVE keys were exposed in source —
// rotate them at app.flutterwave.com before enabling live payments.
defined('FLUTTERWAVE_PUBLIC_KEY') or define('FLUTTERWAVE_PUBLIC_KEY', '');
defined('FLUTTERWAVE_SECRET_KEY') or define('FLUTTERWAVE_SECRET_KEY', '');
defined('FLUTTERWAVE_ENCRYPTION_KEY') or define('FLUTTERWAVE_ENCRYPTION_KEY', '');
// Optional dedicated webhook signing secret. When empty the API secret
// key is used to verify the `verif-hash` / `x-flw-signature` headers.
defined('FLUTTERWAVE_WEBHOOK_SECRET') or define('FLUTTERWAVE_WEBHOOK_SECRET', '');

// ── Email / SMTP (Email-first architecture) ──
// SECURITY: the SMTP password previously committed here was exposed —
// rotate the mailbox password and enable 2FA. Real credentials belong in
// keys.local.php / environment variables / site_settings only.
defined('SMTP_HOST')  or define('SMTP_HOST', 'mail.adsbooster.net');
defined('SMTP_PORT')  or define('SMTP_PORT', '465');
defined('SMTP_USER')  or define('SMTP_USER', 'support@adsbooster.net');
defined('SMTP_PASS')  or define('SMTP_PASS', '');
defined('FROM_EMAIL') or define('FROM_EMAIL', 'support@adsbooster.net');
defined('FROM_NAME')  or define('FROM_NAME', 'Adsbooster.net');

if (!function_exists('api_key')) {
    /**
     * Resolve an integration key with constant → env → DB fallback.
     *
     * @param string $constant  PHP constant name, e.g. 'GROQ_API_KEY'
     * @param string $dbKey     site_settings key, e.g. 'groq_api_key'
     * @param string $default   fallback when nothing is configured
     */
    function api_key(string $constant, string $dbKey = '', string $default = ''): string
    {
        if (defined($constant) && (string)constant($constant) !== '') {
            return (string)constant($constant);
        }
        $env = getenv($constant);
        if (is_string($env) && $env !== '') {
            return $env;
        }
        // Encrypted-at-rest layer (master prompt §6/§8): zernio_config rows
        // decrypted with the ZERNIO_CONFIG_MASTER_KEY. Consulted only when
        // a master key is configured; any failure falls through to the
        // legacy site_settings row so a missing/rotated master key can
        // never hard-break resolution. Plaintext site_settings rows remain
        // supported for one release as the migration path.
        if ($dbKey !== '') {
            static $cipherReady = null;
            if ($cipherReady === null) {
                $cipherFile = __DIR__ . '/../modules/config_cipher.php';
                $cipherReady = is_file($cipherFile);
                if ($cipherReady) {
                    require_once $cipherFile;
                }
            }
            if ($cipherReady && class_exists('ConfigCipher') && ConfigCipher::isConfigured() && function_exists('config_secret_get')) {
                $secret = config_secret_get($dbKey);
                if ($secret !== null && $secret !== '') {
                    return $secret;
                }
            }
        }
        if ($dbKey !== '' && function_exists('get_setting')) {
            try {
                $v = get_setting($dbKey, '');
                if ($v !== '') return $v;
            } catch (\Throwable $e) { /* DB unavailable — fall through */ }
        }
        return $default;
    }
}

if (!function_exists('integration_status')) {
    /**
     * Live-readiness summary for every integration.
     * Used by ai-settings.php, social hub, billing, admin.
     * @return array<string,array{configured:bool,label:string}>
     */
    function integration_status(): array
    {
        $live = function (string $c, string $db): bool {
            return api_key($c, $db, '') !== '';
        };
        $zernioLive = $live('ZERNIO_API_KEY', 'zernio_api_key');
        return [
            // ── Zernio is the sole gateway: all external platform traffic ──
            'zernio'          => ['configured' => $zernioLive, 'label' => 'Zernio (Organic + Ads Gateway)'],
            // Organic channels — provisioned via Zernio
            'meta'            => ['configured' => $zernioLive, 'label' => 'Meta / Facebook (via Zernio)'],
            'instagram'       => ['configured' => $zernioLive, 'label' => 'Instagram (via Zernio)'],
            'tiktok'          => ['configured' => $zernioLive, 'label' => 'TikTok (via Zernio)'],
            'google_calendar' => ['configured' => $zernioLive, 'label' => 'Google Calendar (via Zernio)'],
            'google_business' => ['configured' => $zernioLive, 'label' => 'Google Business (via Zernio)'],
            'twitter'         => ['configured' => $zernioLive, 'label' => 'Twitter / X (via Zernio)'],
            'linkedin'        => ['configured' => $zernioLive, 'label' => 'LinkedIn (via Zernio)'],
            // Paid advertising — provisioned via Zernio
            'google_ads'      => ['configured' => $zernioLive, 'label' => 'Google Ads (via Zernio)'],
            'pinterest_ads'   => ['configured' => $zernioLive, 'label' => 'Pinterest Ads (via Zernio)'],
            'groq'            => ['configured' => $live('GROQ_API_KEY', 'groq_api_key'),          'label' => 'Groq (AI text)'],
            'gemini'          => ['configured' => $live('GEMINI_API_KEY', 'gemini_api_key'),      'label' => 'Gemini (AI text)'],
            'nvidia'          => ['configured' => $live('NVIDIA_API_KEY', 'nvidia_api_key'),      'label' => 'NVIDIA NIM (AI fallback)'],
            'paystack'        => ['configured' => $live('PAYSTACK_SECRET_KEY', 'paystack_secret_key'), 'label' => 'Paystack'],
            'flutterwave'     => ['configured' => $live('FLUTTERWAVE_SECRET_KEY', 'flutterwave_secret_key'), 'label' => 'Flutterwave'],
        ];
    }
}

// ── DEPRECATED REMOVED: oauth_auth_url() ──
// The direct per-platform OAuth authorization URL builder
// (Meta/TikTok/Google/Snapchat/Twitter/LinkedIn) has been removed. Account
// connect journeys route exclusively through ThirdPartyGateway:
//   ThirdPartyGateway::getOrganicConnectUrl()  -> organic + calendar
//   ThirdPartyGateway::getZernioAdConnectUrl() -> paid ad accounts

