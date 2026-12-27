<?php
declare(strict_types=1);

/**
 * Unified Third-Party Service Gateway — Adsbooster.net
 *
 * 1. Bundle.social API (https://api.bundle.social, /api/v1/..., x-api-key)
 *    -> Organic Social Media Management
 *    (Account OAuth connect, Post Scheduling, Multi-Platform Publishing,
 *     Analytics, Comment Moderation)  [SCHEDULED FOR REMOVAL — the product
 *     is consolidating on Zernio as the sole provider]
 * 2. Zernio API V2 (https://api.zernio.com/v2, Bearer key, official SDK
 *    zernio-dev/zernio-php / Zernio\V2\ZernioV2Client via makeV2Request())
 *    -> Paid Advertising + Organic Publishing + Calendar + Tracking
 *    (connections POST /v2/connections, accounts GET /v2/accounts,
 *     profiles POST|GET /v2/profiles, ad create POST /v2/ad-accounts/{id}/ads
 *     [202 + job → awaitV2Job], campaign PATCH|GET|DELETE /v2/campaigns/{id},
 *     metrics GET /v2/metrics/campaigns, ad accounts GET /v2/ad-accounts,
 *     conversions POST /v2/tracking/conversions,
 *     calendar POST|DELETE /v2/calendars/events, posts /v2/posts)
 *
 * SPEC SOURCES (verified against the providers' live docs):
 *  - Bundle.social: https://api.bundle.social/swagger-json + info.bundle.social
 *  - Zernio V2: https://zernio.com/openapi-v2.json (994 paths, OpenAPI 3.1)
 *    + docs.zernio.com + the bundled spec inside the official SDK package.
 *    V1 (zernio.com/api/v1) is deprecated and stops receiving features on
 *    2027-03-07 — no new V1 call may be added.
 *
 * NO DIRECT PLATFORM API REMNANTS: this class is the ONLY external-call
 * surface outside cron/queue_worker.php, and no segment ever contacts
 * platform endpoints (graph.facebook.com, business-api.tiktok.com, …)
 * directly — the gateways hold all platform credentials.
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../config/apikeys.php';

class ThirdPartyGateway
{
    /** Canonical provider base URLs (real, documented endpoints). */
    private const BUNDLE_BASE = 'https://api.bundle.social';
    private const BUNDLE_PREFIX = 'api/v1/';
    private const ZERNIO_BASE = 'https://zernio.com/api';

    /** Bundle.social platform type enum (POST /api/v1/social-account/connect). */
    private const BUNDLE_TYPES = [
        'tiktok' => 'TIKTOK', 'youtube' => 'YOUTUBE', 'instagram' => 'INSTAGRAM',
        'facebook' => 'FACEBOOK', 'twitter' => 'TWITTER', 'threads' => 'THREADS',
        'linkedin' => 'LINKEDIN', 'pinterest' => 'PINTEREST', 'reddit' => 'REDDIT',
        'mastodon' => 'MASTODON', 'discord' => 'DISCORD', 'slack' => 'SLACK',
        'bluesky' => 'BLUESKY', 'snapchat' => 'SNAPCHAT',
    ];

    /** Per-request Bundle team cache for the SHARED organization team (legacy). */
    private static ?string $bundleTeamId = null;

    /**
     * Per-request Bundle team cache keyed by Adsbooster user id.
     * Each user owns a dedicated Bundle.social team that holds ALL of the
     * social accounts he/she connected — one user, one team, full isolation.
     */
    private static array $bundleTeamIdsByUser = [];

    /** Human-readable reason the last connect-URL build refused (null when none). */
    private static ?string $lastConnectFailure = null;

    /** Why the last bundleTeamId() lookup failed (timeout vs auth vs DNS). */
    private static ?string $lastBundleTeamFailure = null;

    /** Why did the last getBundleConnectUrl/getZernioAdConnectUrl call return ''? */
    public static function lastConnectFailure(): ?string
    {
        return self::$lastConnectFailure;
    }

    /**
     * Turn a raw gateway envelope into an ACTIONABLE diagnostic.
     *
     * The old connect error collapsed every failure into "invalid gateway
     * key or network failure", so an operator could not tell a DNS outage
     * from a rejected key from a firewall timeout. This distinguishes:
     *
     *  • status 0 + curl error  → network-level (DNS / connect / timeout)
     *  • HTTP 401 / 403         → the key was rejected
     *  • HTTP 404               → wrong base URL or endpoint
     *  • HTTP 429               → rate limited
     *  • HTTP 5xx               → provider-side outage
     *
     * @param array<string,mixed> $res The legacy envelope from makeRequest().
     */
    public static function describeFailure(string $provider, array $res): string
    {
        $providerLabel = $provider === 'bundle_social' ? 'Bundle.social' : ucfirst(str_replace('_', ' ', $provider));
        $status = (int)($res['status_code'] ?? 0);

        if ($status === 0) {
            $err = strtolower((string)($res['error'] ?? ''));
            $errno = (int)($res['curl_errno'] ?? 0);
            if ($errno === CURLE_COULDNT_RESOLVE_HOST || str_contains($err, 'could not resolve host')
                || str_contains($err, 'name or service not known')
                || str_contains($err, 'nodename nor servname')) {
                return $providerLabel . ' could not be reached — DNS lookup failed for the gateway host. This is a DNS/network problem on the server, not an API-key problem.';
            }
            if ($errno === CURLE_OPERATION_TIMEDOUT || str_contains($err, 'timed out') || str_contains($err, 'timeout')) {
                return $providerLabel . ' did not respond before the timeout (the connection stalled). This is usually a firewall/proxy or outbound-network block on the server — not an API-key problem.';
            }
            if ($errno === CURLE_COULDNT_CONNECT || str_contains($err, 'connection refused')) {
                return $providerLabel . ' refused the connection on the configured port. Check the gateway base URL and whether outbound HTTPS is allowed from this server.';
            }
            if ($errno === CURLE_SSL_CONNECT_ERROR || str_contains($err, 'ssl') || str_contains($err, 'tls')) {
                return $providerLabel . ' TLS negotiation failed — the certificate chain could not be verified. Check the server CA bundle or any TLS-intercepting proxy.';
            }
            $detail = trim((string)($res['error'] ?? ''));
            return $providerLabel . ' could not be reached (network error).'
                . ($detail !== '' ? ' Gateway said: ' . mb_substr($detail, 0, 160) : '');
        }

        if ($status === 401 || $status === 403) {
            return $providerLabel . ' rejected the API key (HTTP ' . $status . '). The gateway credential is invalid, expired or lacks permission — rotate it and retry.';
        }
        if ($status === 404) {
            return $providerLabel . ' returned HTTP 404 — the configured endpoint or base URL does not exist on the provider side. Verify the gateway base URL.';
        }
        if ($status === 429) {
            return $providerLabel . ' rate-limited the request (HTTP 429). Wait a moment and retry.';
        }
        if ($status >= 500) {
            return $providerLabel . ' is currently unavailable (HTTP ' . $status . '). This is a provider-side outage — retry later.';
        }

        $raw = trim((string)($res['raw'] ?? ''));
        return $providerLabel . ' refused the request (HTTP ' . $status . ')'
            . ($raw !== '' ? ': ' . mb_substr($raw, 0, 160) : '.');
    }

    private static function recordConnectFailure(string $reason): void
    {
        self::$lastConnectFailure = $reason;
        error_log('ThirdPartyGateway connect failure: ' . $reason);
    }

    /**
     * Health of both gateway journeys for status displays (mode = live/sandbox).
     */
    public static function connectionHealth(): array
    {
        $health = [];
        foreach (['bundle_social', 'zernio'] as $provider) {
            try {
                $key = (string)(self::getGatewayConfig($provider)['api_key'] ?? '');
            } catch (\Throwable $e) {
                $key = '';
            }
            $health[$provider] = [
                'mode'       => ($key !== '' && !self::isPlaceholderKey($key)) ? 'live' : 'sandbox',
                'key_masked' => $key !== '' ? substr($key, 0, 4) . '…' . substr($key, -4) : '(not configured)',
            ];
        }
        return $health;
    }

    /**
     * Retrieve credentials for third-party gateways from MySQL or config fallbacks
     */
    public static function getGatewayConfig(string $provider): array
    {
        $provider = strtolower(trim($provider));

        // 1. Try third_party_gateways table first (API key only; the base URL
        //    is forced to the provider's canonical value so stale DB rows can
        //    never point requests at retired invented endpoints).
        $apiKey = '';
        try {
            $stmt = DB::getConnection()->prepare(
                "SELECT api_key, is_active FROM third_party_gateways WHERE provider_key = ? LIMIT 1"
            );
            $stmt->execute([$provider]);
            $config = $stmt->fetch(PDO::FETCH_ASSOC);

            // A seeded placeholder row (e.g. 'YOUR_ZERNIO_API_KEY') must NOT
            // shadow a real key: treat placeholders as absent so the
            // constants / site_settings fallbacks below are consulted.
            // Otherwise production silently drops into sandbox mode and
            // Zernio "redirects" to the simulated .local endpoint.
            if ($config && !empty($config['is_active'])) {
                $candidate = (string)$config['api_key'];
                if ($candidate !== '' && !self::isPlaceholderKey($candidate)) {
                    $apiKey = $candidate;
                }
            }
        } catch (\Throwable $e) {
            // Table might not exist yet or DB unreachable — fall through
        }

        // 2. Fall back to site_settings or constants
        if ($provider === 'bundle_social') {
            if ($apiKey === '') {
                $apiKey = api_key('BUNDLE_SOCIAL_API_KEY', 'bundle_social_api_key', 'YOUR_BUNDLE_SOCIAL_API_KEY');
            }
            return ['api_key' => $apiKey, 'base_url' => self::BUNDLE_BASE];
        }

        if ($provider === 'zernio') {
            if ($apiKey === '') {
                $apiKey = api_key('ZERNIO_API_KEY', 'zernio_api_key', 'YOUR_ZERNIO_API_KEY');
            }
            return ['api_key' => $apiKey, 'base_url' => self::ZERNIO_BASE];
        }

        throw new \InvalidArgumentException("Unknown gateway provider '{$provider}'.");
    }

    /**
     * Check whether an API key is a placeholder or live
     */
    public static function isPlaceholderKey(string $key): bool
    {
        $k = trim($key);
        return empty($k) || str_starts_with($k, 'YOUR_') || str_contains($k, 'EXAMPLE');
    }

    /**
     * Whether the configured key for a provider is a sandbox placeholder.
     * Mirror of isPlaceholderKey() resolved against the same config the
     * gateway uses (DB row first, config fallback). Public so the smoke
     * harness can assert per-mode expectations instead of one global mode.
     */
    public static function isSandboxMode(string $provider): bool
    {
        $config = self::getGatewayConfig($provider);
        return self::isPlaceholderKey((string)($config['api_key'] ?? ''));
    }

    /**
     * Execute standard JSON gateway request.
     *
     * $endpoint is relative to the provider's versioned root:
     *  - bundle_social: 'post/', 'social-account/connect', 'analytics/post', …
     *  - zernio:        'profiles', 'connect/facebook/ads', 'ads/tree', …
     *
     * $opts keys: headers [], query []. Returns the legacy envelope
     * ['success','status_code','data','error','raw','simulated'].
     */
    public static function makeRequest(
        string $provider,
        string $endpoint,
        string $method = 'POST',
        array $body = [],
        array $opts = []
    ): array {
        $provider = strtolower(trim($provider));
        $config = self::getGatewayConfig($provider);
        $apiKey = $config['api_key'];
        $baseUrl = rtrim($config['base_url'], '/');

        // Bundle.social and Zernio V1 endpoints carry their version prefix.
        if ($provider === 'bundle_social' && !str_starts_with(ltrim($endpoint, '/'), self::BUNDLE_PREFIX)) {
            $endpoint = self::BUNDLE_PREFIX . ltrim($endpoint, '/');
        } elseif ($provider === 'zernio' && !str_starts_with(ltrim($endpoint, '/'), 'v1/')) {
            $endpoint = 'v1/' . ltrim($endpoint, '/');
        }

        $url = $baseUrl . '/' . ltrim($endpoint, '/');
        if (!empty($opts['query'])) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($opts['query']);
        }

        // Sandbox / Mock simulation for offline development or placeholder keys
        if (self::isPlaceholderKey($apiKey)) {
            return self::simulateResponse($provider, $endpoint, $method, $body);
        }

        $methodUpper = strtoupper($method);

        // Bounded retry: Windows threaded SAPIs (mod_php) can hit transient
        // DNS/connect timeouts that a fresh cURL handle resolves. One retry
        // keeps interactive connect flows stable; deeper failures surface as
        // honest HTTP-0 refusals as before.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $methodUpper);
            curl_setopt($ch, CURLOPT_TIMEOUT, 45);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 10);

            if (function_exists('ca_curl_setopt')) {
                ca_curl_setopt($ch);
            }

            $headers = [
                'Content-Type: application/json',
                'Accept: application/json',
                'User-Agent: Adsbooster-Gateway/5.0',
            ];

            // Provider-specific auth: Bundle.social uses x-api-key,
            // Zernio uses Bearer (per each provider's documented scheme).
            if ($provider === 'bundle_social') {
                $headers[] = 'x-api-key: ' . $apiKey;
            } else {
                $headers[] = 'Authorization: Bearer ' . $apiKey;
            }

            foreach (($opts['headers'] ?? []) as $h) {
                $headers[] = (string)$h;
            }

            if (!empty($body) && in_array($methodUpper, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_UNESCAPED_SLASHES));
            }

            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr  = curl_error($ch);
            $curlErrNo = curl_errno($ch);
            curl_close($ch);

            if ($response !== false && $httpCode > 0) {
                break;
            }
            if ($attempt < 2) {
                usleep(250000);
            }
        }

        if ($response === false) {
            error_log("ThirdPartyGateway [{$provider}] cURL error: " . $curlErr);
            return [
                'success'     => false,
                'status_code' => 0,
                'error'       => $curlErr ?: 'Gateway network connection failed.',
                // cURL errno lets the caller tell a timeout (28) from a DNS
                // failure (6) or a refused connection (7) without string
                // matching the message.
                'curl_errno'  => $curlErrNo,
                'data'        => null,
            ];
        }

        $decoded = json_decode((string)$response, true);

        return [
            'success'     => ($httpCode >= 200 && $httpCode < 300),
            'status_code' => $httpCode,
            'data'        => $decoded ?? $response,
            'raw'         => (string)$response,
        ];
    }

    /**
     * Realistic simulated response for testing and offline environments
     * (placeholder API keys). Every simulated payload is flagged so callers
     * (AsyncQueue, server_tracking) can refuse to record it as real.
     */
    private static function simulateResponse(string $provider, string $endpoint, string $method, array $body): array
    {
        $id = bin2hex(random_bytes(8));
        $m  = strtoupper($method);

        // Bundle.social simulation (/api/v1/... paths)
        if ($provider === 'bundle_social') {
            if (str_contains($endpoint, 'social-account/connect')) {
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'url'       => (string)($body['redirectUrl'] ?? ''),
                        'simulated' => true,
                        'message'   => 'Bundle.social connect URL simulated (sandbox)',
                    ],
                ];
            }
            if (preg_match('~/team/?$~', $endpoint) && $m === 'GET') {
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'items'     => [['id' => 'bndl_sim_team_' . $id, 'name' => 'Adsbooster (Sandbox)']],
                        'simulated' => true,
                    ],
                ];
            }
            if (str_contains($endpoint, '/post') && str_starts_with($m, 'P')) {
                return [
                    'success'     => true,
                    'status_code' => 201,
                    'data'        => [
                        'id'       => 'bndl_post_' . $id,
                        'postDate' => $body['postDate'] ?? null,
                        'status'   => (string)($body['status'] ?? 'SCHEDULED'),
                        'simulated'=> true,
                        'message'  => 'Dispatched via Bundle.social Gateway (Simulated Sandbox)',
                    ],
                ];
            }
            if (str_contains($endpoint, 'analytics')) {
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'views'       => random_int(1200, 14000),
                        'likes'       => random_int(80, 1400),
                        'comments'    => random_int(12, 240),
                        'shares'      => random_int(12, 140),
                        'impressions' => random_int(2400, 18000),
                        'simulated'   => true,
                    ],
                ];
            }
            if (str_contains($endpoint, 'comment')) {
                $simAction = (string)($body['action'] ?? '');
                if ($simAction === '' && isset($body['status'])) {
                    // moderation PATCH: status 'HIDDEN' | 'VISIBLE'
                    $simAction = ((string)$body['status'] === 'HIDDEN') ? 'hide' : 'unhide';
                }
                if ($simAction === '' && (!empty($body['internalParentCommentId']) || !empty($body['text']))) {
                    $simAction = 'reply_registered';
                }
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'id'        => 'bndl_cmt_' . $id,
                        'action'    => $simAction ?: 'acknowledged',
                        'simulated' => true,
                        'message'   => 'Comment action registered on Bundle.social Gateway (Simulated Sandbox)',
                    ],
                ];
            }
            if (str_contains($endpoint, 'upload')) {
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => ['id' => 'bndl_upl_' . $id, 'simulated' => true],
                ];
            }
        }

        // Zernio simulation (/v1/... paths)
        if ($provider === 'zernio') {
            if (str_contains($endpoint, 'profiles')) {
                return [
                    'success'     => true,
                    'status_code' => 201,
                    'data'        => ['id' => 'zern_sim_prof_' . $id, 'externalId' => $body['externalId'] ?? '', 'simulated' => true],
                ];
            }
            if (str_starts_with($endpoint, 'connect/') || str_contains($endpoint, '/connect/')) {
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'authUrl'   => (string)($body['redirect_url'] ?? 'https://simulated.zernio.local/oauth/authorize?state=' . $id),
                        'state'     => 'simulated_state',
                        'simulated' => true,
                    ],
                ];
            }
            if ((str_contains($endpoint, 'ads/create') || str_contains($endpoint, 'ads/ctwa')) && $m === 'POST') {
                return [
                    'success'     => true,
                    'status_code' => 201,
                    'data'        => [
                        'platformCampaignId' => 'zern_cmp_' . $id,
                        'platformAdSetId'    => 'zern_adset_' . $id,
                        'ad'                 => ['platformAdId' => 'zern_ad_' . $id],
                        'status'             => (string)($body['status'] ?? 'ACTIVE'),
                        'simulated'          => true,
                        'message'            => 'Launched via Zernio Ads Engine (Simulated Sandbox)',
                    ],
                ];
            }
            if (str_contains($endpoint, '/status') && in_array($m, ['PUT', 'PATCH'], true)) {
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'status'    => (string)($body['status'] ?? 'active'),
                        'updated'   => 1,
                        'skipped'   => 0,
                        'simulated' => true,
                    ],
                ];
            }
            if (str_contains($endpoint, '/analytics')) {
                $spend = round(random_int(20, 250) + (random_int(10, 99) / 100), 2);
                $impressions = random_int(4500, 28000);
                $clicks = (int)round($impressions * (random_int(18, 45) / 1000));
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'metrics' => [
                            'impressions' => $impressions,
                            'clicks'      => $clicks,
                            'spend'       => $spend,
                            'conversions' => (int)round($clicks * (random_int(30, 85) / 1000)),
                            'ctr'         => $impressions > 0 ? round(($clicks / $impressions) * 100, 2) : 0,
                            'cpc'         => $clicks > 0 ? round($spend / $clicks, 2) : 0,
                            'roas'        => round(random_int(220, 480) / 100, 2),
                        ],
                        'simulated' => true,
                    ],
                ];
            }
            if (str_contains($endpoint, '/conversions') && $m === 'POST') {
                return [
                    'success'     => true,
                    'status_code' => 202,
                    'data'        => [
                        'id'       => 'zern_evt_' . $id,
                        'network'  => (string)($body['network'] ?? ''),
                        'simulated'=> true,
                        'message'  => 'Conversion event accepted by Zernio Ads Engine (Simulated Sandbox)',
                    ],
                ];
            }
            if (str_contains($endpoint, 'ads/accounts')) {
                $simAccounts = [
                    ['accountId' => 'zern_sim_act_' . $id, 'adAccountId' => 'act_zern_sim_' . $id, 'platform' => 'metaads', 'status' => 'connected', 'simulated' => true],
                ];
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'items'      => $simAccounts,
                        'ad_accounts'=> $simAccounts,
                        'simulated'  => true,
                        'message'    => 'Ad accounts listed via Zernio Ads Engine (Simulated Sandbox)',
                    ],
                ];
            }
            if (str_contains($endpoint, 'ads/campaigns') && $m === 'PUT') {
                // PUT /v1/ads/campaigns/{id} — budget update (AdBudget {amount, type}).
                $simBudget = is_array($body['budget'] ?? null) ? $body['budget'] : [];
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'budget'    => [
                            'amount' => (float)($simBudget['amount'] ?? 0),
                            'type'   => (string)($simBudget['type'] ?? 'daily'),
                        ],
                        'status'    => 'ok',
                        'simulated' => true,
                        'message'   => 'Campaign budget updated via Zernio Ads Engine (Simulated Sandbox)',
                    ],
                ];
            }
            if (str_contains($endpoint, 'calendar')) {
                return [
                    'success'     => true,
                    'status_code' => 201,
                    'data'        => [
                        'id'      => 'zern_cal_' . $id,
                        'status'  => 'confirmed',
                        'simulated'=> true,
                        'message' => 'Calendar event synced via Zernio (Simulated Sandbox)',
                    ],
                ];
            }
        }

        return [
            'success'     => true,
            'status_code' => 200,
            'data'        => ['status' => 'ok', 'id' => $id, 'simulated' => true],
        ];
    }

    // =========================================================================
    // ZERNIO V2 SERVICE LAYER
    //    Official SDK: zernio-dev/zernio-php (Zernio\V2\ZernioV2Client),
    //    base https://api.zernio.com/v2. V1 (zernio.com/api/v1) is deprecated
    //    and stops receiving features on 2027-03-07, so every Zernio call the
    //    gateway makes goes through makeV2Request(): auth, automatic
    //    Idempotency-Key, the typed V2 error envelope and the sandbox
    //    simulation all live in ONE place.
    // =========================================================================

    private static ?\Zernio\V2\Client\ZernioV2Client $v2Client = null;
    private static bool $v2ClientResolved = false;

    /**
     * Cached official V2 client; null while the configured key is a
     * sandbox placeholder (simulation handles those requests instead).
     */
    private static function v2Client(): ?\Zernio\V2\Client\ZernioV2Client
    {
        if (self::$v2ClientResolved) {
            return self::$v2Client;
        }
        self::$v2ClientResolved = true;
        $apiKey = (string)(self::getGatewayConfig('zernio')['api_key'] ?? '');
        if (self::isPlaceholderKey($apiKey)) {
            return null;
        }
        try {
            self::$v2Client = new \Zernio\V2\Client\ZernioV2Client([
                'apiKey'   => $apiKey,
                'timeout'  => 45,
            ]);
        } catch (\Throwable $e) {
            error_log('ThirdPartyGateway: Zernio V2 client init failed: ' . $e->getMessage());
            self::$v2Client = null;
        }
        return self::$v2Client;
    }

    /**
     * One Zernio V2 request answering in the SAME legacy envelope shape as
     * makeRequest() — {success, status_code, data, error, raw} — so every
     * existing caller (queue worker, cron, smoke suite) keeps its contract.
     * The SDK's ErrorConversion middleware turns 4xx/5xx into a typed
     * ZernioV2Error carrying the V2 error envelope (code / retryable /
     * requestId), mapped onto the envelope keys below.
     *
     * 202 answers expose the job location under `location` so callers can
     * poll GET /jobs/{jobId} (see awaitV2Job()).
     */
    public static function makeV2Request(string $endpoint, string $method = 'GET', array $body = [], array $opts = []): array
    {
        $apiKey = (string)(self::getGatewayConfig('zernio')['api_key'] ?? '');
        if (self::isPlaceholderKey($apiKey)) {
            return self::simulateV2Response($endpoint, $method, $body);
        }

        $client = self::v2Client();
        if ($client === null) {
            return [
                'success'     => false,
                'status_code' => 0,
                'error'       => 'The Zernio V2 client could not be initialised (missing API key).',
                'data'        => null,
            ];
        }

        $url = rtrim($client->configuration()->getHost(), '/') . '/' . ltrim($endpoint, '/');
        if (!empty($opts['query'])) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($opts['query']);
        }

        $methodUpper = strtoupper($method);
        $headers = ['Accept: application/json'];
        foreach (($opts['headers'] ?? []) as $h) {
            $headers[] = (string)$h;
        }
        $reqOpts = ['headers' => $headers];
        if ($body !== [] && in_array($methodUpper, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $reqOpts['json'] = $body;
        }

        try {
            $response = $client->httpClient()->request($methodUpper, $url, $reqOpts);
            $code  = $response->getStatusCode();
            $raw   = (string)$response->getBody();
            $decoded = $raw !== '' ? json_decode($raw, true) : null;
            return [
                'success'     => ($code >= 200 && $code < 300),
                'status_code' => $code,
                'data'        => $decoded ?? ($raw !== '' ? $raw : null),
                'location'    => $response->getHeaderLine('Location'),
                'raw'         => $raw,
            ];
        } catch (\Zernio\V2\Client\ZernioV2Error $e) {
            return [
                'success'     => false,
                'status_code' => $e->status,
                'error'       => $e->getMessage(),
                'code'        => $e->errorCode,
                'retryable'   => $e->retryable,
                'request_id'  => $e->requestId,
                'data'        => null,
                'raw'         => '',
            ];
        } catch (\Throwable $e) {
            error_log("ThirdPartyGateway [zernio v2] transport error: " . $e->getMessage());
            return [
                'success'     => false,
                'status_code' => 0,
                'error'       => $e->getMessage(),
                'data'        => null,
            ];
        }
    }

    /**
     * Poll a V2 job (GET /jobs/{jobId}) until it settles or the budget runs
     * out — jobs answer queued|running|succeeded|failed, and a job not done
     * within an hour is failed by the provider (never rerun). Bounded so the
     * queue worker can never hang on one job.
     *
     * @return array The settled job payload, or the last answer on timeout,
     *                or an honest synthetic failure envelope.
     */
    public static function awaitV2Job(string $jobId, int $maxSeconds = 25): array
    {
        $jobId = trim($jobId);
        if ($jobId === '') {
            return ['status' => 'failed', 'errors' => [['message' => 'No job id was returned by Zernio.']], 'id' => ''];
        }
        $deadline = time() + max(1, $maxSeconds);
        $last = [];
        do {
            $res = self::makeV2Request('jobs/' . rawurlencode($jobId), 'GET');
            if (!empty($res['success']) && is_array($res['data'] ?? null)) {
                $last = $res['data'];
                if (in_array((string)($last['status'] ?? ''), ['succeeded', 'failed'], true)) {
                    return $last;
                }
            } elseif (empty($res['success'])) {
                // Transport/API refusal: surface it as a failed job instead
                // of polling a call that will keep failing.
                return [
                    'id'      => $jobId,
                    'status'  => 'failed',
                    'errors'  => [['message' => (string)($res['error'] ?? 'job status could not be read')]],
                ];
            }
            usleep(400000);
        } while (time() < $deadline);

        if ($last !== []) {
            return $last;
        }
        return [
            'id'     => $jobId,
            'status' => 'failed',
            'errors' => [['message' => 'Timed out waiting for the Zernio job to settle.']],
        ];
    }

    /**
     * Sandbox simulation for V2 endpoints (placeholder API key). Every
     * payload is flagged `simulated: true` so no caller can persist it as a
     * real outcome, and shapes mirror the real V2 responses (cursor lists,
     * job envelopes, campaign objects) so offline code paths stay honest.
     */
    private static function simulateV2Response(string $endpoint, string $method, array $body): array
    {
        $id = bin2hex(random_bytes(8));
        $m  = strtoupper($method);
        $ep = ltrim($endpoint, '/');

        // Profiles -------------------------------------------------------
        if ($ep === 'profiles' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'id'         => 'zern_sim_prof_' . $id,
                    'name'       => (string)($body['name'] ?? ''),
                    'externalId' => (string)($body['externalId'] ?? ''),
                    'simulated'  => true,
                ],
            ];
        }
        if (str_starts_with($ep, 'profiles') && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [['id' => 'zern_sim_prof_' . $id, 'externalId' => (string)($_GET['externalId'] ?? '')]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }

        // Connections (OAuth connect flows) ------------------------------
        if ($ep === 'connections' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'id'        => 'zern_sim_conn_' . $id,
                    'platform'  => (string)($body['platform'] ?? ''),
                    'status'    => 'awaiting_authorization',
                    'authUrl'   => 'https://simulated.zernio.local/oauth/authorize?state=' . $id,
                    'simulated' => true,
                ],
            ];
        }
        if (str_starts_with($ep, 'connections/') && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'id'         => basename($ep),
                    'status'     => 'awaiting_authorization',
                    'authUrl'    => 'https://simulated.zernio.local/oauth/authorize?state=' . $id,
                    'simulated'  => true,
                ],
            ];
        }

        // Accounts (connected organic/social logins) ---------------------
        if ($ep === 'accounts' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [[
                        'id'          => 'zern_sim_acc_' . $id,
                        'platform'    => 'facebook',
                        'displayName' => 'Sandbox Account',
                        'username'    => 'sandbox',
                        'status'      => 'connected',
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }

        // Ad accounts ----------------------------------------------------
        if ($ep === 'ad-accounts' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [[
                        'id'                  => 'zern_sim_adacc_' . $id,
                        'platform'            => 'facebook',
                        'platformAdAccountId' => 'act_zern_sim_' . $id,
                        'name'                => 'Sandbox Ad Account',
                        'currency'            => 'USD',
                        'status'              => 'active',
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }

        // Ad creation (all-in-one / messaging) → settled job -------------
        if (str_starts_with($ep, 'ad-accounts/') && ($m === 'POST')
            && (str_ends_with($ep, '/ads') || str_contains($ep, '/messaging-ads'))) {
            return [
                'success'     => true,
                'status_code' => 202,
                'data'        => [
                    'id'      => 'zern_sim_job_' . $id,
                    'status'  => 'succeeded',
                    'type'    => str_contains($ep, 'messaging-ads') ? 'messaging_ad_create' : 'ad_create',
                    'result'  => [
                        'campaignId'         => 'zern_cmp_' . $id,
                        'platformCampaignId' => 'zern_cmp_' . $id,
                    ],
                    'errors'  => [],
                    'simulated' => true,
                ],
            ];
        }

        // Campaigns: read / status+budget patch / delete -----------------
        if (str_starts_with($ep, 'campaigns/') && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'id'        => basename($ep),
                    'name'      => 'Sandbox Campaign',
                    'status'    => 'active',
                    'budget'    => ['amount' => 10.0, 'type' => 'daily'],
                    'platform'  => 'facebook',
                    'simulated' => true,
                ],
            ];
        }
        if (str_starts_with($ep, 'campaigns/') && $m === 'PATCH') {
            $campaign = [
                'id'        => basename($ep),
                'status'    => (string)($body['status'] ?? 'active'),
                'simulated' => true,
            ];
            if (isset($body['budget']) && is_array($body['budget'])) {
                $campaign['budget'] = [
                    'amount' => (float)($body['budget']['amount'] ?? 0),
                    'type'   => (string)($body['budget']['type'] ?? 'daily'),
                ];
            }
            return ['success' => true, 'status_code' => 200, 'data' => $campaign];
        }
        if (str_starts_with($ep, 'campaigns/') && $m === 'DELETE') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['id' => basename($ep), 'deleted' => true, 'simulated' => true],
            ];
        }

        // Metrics --------------------------------------------------------
        if (str_starts_with($ep, 'metrics/')) {
            $spend = round(random_int(20, 250) + (random_int(10, 99) / 100), 2);
            $impressions = random_int(4500, 28000);
            $clicks = (int)round($impressions * (random_int(18, 45) / 1000));
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data' => [[
                        'metrics' => [
                            'impressions' => $impressions,
                            'clicks'      => $clicks,
                            'spend'       => $spend,
                            'conversions' => (int)round($clicks * (random_int(30, 85) / 1000)),
                            'ctr'         => $impressions > 0 ? round(($clicks / $impressions) * 100, 2) : 0,
                            'cpc'         => $clicks > 0 ? round($spend / $clicks, 2) : 0,
                            'roas'        => round(random_int(220, 480) / 100, 2),
                        ],
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }

        // Calendar events ------------------------------------------------
        if ($ep === 'calendars/events' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'id'        => 'zern_cal_' . $id,
                    'status'    => 'confirmed',
                    'simulated' => true,
                    'message'   => 'Calendar event synced via Zernio (Simulated Sandbox)',
                ],
            ];
        }
        if (str_starts_with($ep, 'calendars/events/') && $m === 'DELETE') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['id' => basename($ep), 'deleted' => true, 'simulated' => true],
            ];
        }

        // Organic posts --------------------------------------------------
        if ($ep === 'posts' && $m === 'POST') {
            $status = !empty($body['publishNow']) ? 'publishing' : 'scheduled';
            if (!empty($body['isDraft'])) {
                $status = 'draft';
            }
            return [
                'success'     => true,
                'status_code' => !empty($body['publishNow']) ? 202 : 201,
                'data'        => [
                    'id'         => 'zern_post_' . $id,
                    'status'     => $status,
                    'content'    => (string)($body['content'] ?? ''),
                    'platforms'  => (array)($body['platforms'] ?? []),
                    'simulated'  => true,
                    'message'    => 'Post held by Zernio (Simulated Sandbox) — nothing was published.',
                ],
            ];
        }
        if (str_starts_with($ep, 'posts/') && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'id'        => basename($ep),
                    'status'    => 'published',
                    'simulated' => true,
                ],
            ];
        }
        if (str_starts_with($ep, 'posts/') && $m === 'DELETE') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['id' => basename($ep), 'deleted' => true, 'simulated' => true],
            ];
        }
        if ($ep === 'posts' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }

        // Tracking / conversions ----------------------------------------
        if (str_starts_with($ep, 'tracking/')) {
            return [
                'success'     => true,
                'status_code' => 202,
                'data'        => [
                    'eventsReceived' => count((array)($body['events'] ?? [])),
                    'stored'         => count((array)($body['events'] ?? [])),
                    'simulated'      => true,
                    'message'        => 'Conversion events accepted by Zernio (Simulated Sandbox)',
                ],
            ];
        }

        // Everything else ------------------------------------------------
        return [
            'success'     => true,
            'status_code' => 200,
            'data'        => ['status' => 'ok', 'id' => $id, 'simulated' => true],
        ];
    }

    // =========================================================================
    // CONNECT AUTH — Signed, single-use, provider-bound state
    // =========================================================================
    // The organic (Bundle.social) and paid-ads (Zernio) authentication journeys
    // each issue their own HMAC-signed connect state. The provider name and the
    // user id are inside the signature payload and every state is single-use,
    // so a Bundle.social state can never be replayed against the Zernio flow
    // (or vice versa), and connect callbacks cannot be forged via URL editing.

    /**
     * Session-scoped HMAC secret for gateway connect states.
     */
    private static function connectSecret(): string
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            if (empty($_SESSION['gateway_state_secret'])) {
                $_SESSION['gateway_state_secret'] = bin2hex(random_bytes(32));
            }
            return (string)$_SESSION['gateway_state_secret'];
        }
        // CLI/queued contexts cannot sign interactive connect journeys.
        return '';
    }

    /**
     * Issue a signed, single-use, 60-minute connect state for one gateway journey.
     * Format: {userId}.{platform}.{expiry}.{nonce}.{hmac}
     *
     * 60 minutes (raised from 15): slow social sign-ins are the norm, and an
     * expired state reads to the user as "the connection is broken".
     */
    public static function issueGatewayState(string $provider, int $userId, string $platform): string
    {
        $platform = strtolower(preg_replace('~[^a-z0-9_\-]~', '', $platform) ?: 'unknown');
        $secret = self::connectSecret();
        if ($secret === '') {
            // Degraded (CLI): behave like the legacy plain state.
            return (string)$userId;
        }

        // Hygiene: drop states that expired more than a minute ago.
        foreach (($_SESSION['gateway_state_pending'] ?? []) as $n => $p) {
            if (($p['exp'] ?? 0) < time() - 60) {
                unset($_SESSION['gateway_state_pending'][$n]);
            }
        }

        $nonce   = bin2hex(random_bytes(8));
        $exp     = time() + 3600;
        $payload = $provider . '|' . $userId . '|' . $platform . '|' . $exp . '|' . $nonce;
        $sig     = hash_hmac('sha256', $payload, $secret);
        $_SESSION['gateway_state_pending'][$nonce] = ['sig' => $sig, 'provider' => $provider, 'exp' => $exp];

        return $userId . '.' . $platform . '.' . $exp . '.' . $nonce . '.' . $sig;
    }

    /**
     * Validate and consume a gateway connect state.
     *
     * @return string|null The validated platform on success; null when the
     *         state is missing, forged, expired, already consumed, or belongs
     *         to a different gateway journey / user session.
     */
    public static function validateGatewayState(?string $state, string $provider, int $currentUserId): ?string
    {
        $state = trim((string)$state);
        if ($state === '' || session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }

        $parts = explode('.', $state, 5);
        if (count($parts) !== 5) {
            return null;
        }
        [$stateUserId, $platform, $exp, $nonce, $sig] = $parts;

        if ((int)$stateUserId !== (int)$currentUserId || (int)$exp < time()) {
            return null;
        }

        // ATOMICITY OF CHECK-AND-CONSUME:
        // PHP's session handler takes an EXCLUSIVE lock on the session from
        // session_start() until script end (this codebase never calls
        // session_write_close() early), so two concurrent callbacks from the
        // same session SERIALIZE: the second one blocks, then re-reads the
        // session and finds the nonce already consumed → null. The
        // read→verify→consume sequence below is therefore race-free under the
        // stock session backend, and single-use is enforced by the registry
        // removal itself. Do NOT "optimize" this into pop-then-verify: a
        // cross-provider or forged attempt must NOT burn the pending state —
        // the legitimate journey that follows must still succeed (pinned by
        // database/smoke_gateways.php).
        //
        // If the session backend is ever swapped for a store WITHOUT locks
        // (e.g. Redis with locking disabled), replace this registry with an
        // atomic compare-and-delete on that store before trusting single-use.
        $pending = $_SESSION['gateway_state_pending'][$nonce] ?? null;
        if ($pending === null) {
            return null; // unknown, purged, or already consumed (single-use)
        }

        $payload  = $provider . '|' . $stateUserId . '|' . $platform . '|' . $exp . '|' . $nonce;
        $expected = hash_hmac('sha256', $payload, self::connectSecret());

        if (!hash_equals((string)$pending['sig'], $expected) || ($pending['provider'] ?? '') !== $provider) {
            // Rejected WITHOUT consuming: a cross-provider replay or forgery
            // must not invalidate the state for its legitimate journey.
            error_log('ThirdPartyGateway: gateway state rejected (provider/journey mismatch or forged signature) for user '
                . $currentUserId . ', nonce ' . $nonce . ', presented provider ' . $provider);
            return null;
        }

        // Consume: the state cannot be replayed. The session lock makes this
        // write atomic with the read above (see the comment block above).
        unset($_SESSION['gateway_state_pending'][$nonce]);

        return preg_replace('~[^a-z0-9_\-]~', '', $platform) ?: null;
    }

    // =========================================================================
    // 1. BUNDLE.SOCIAL API METHODS (ORGANIC POSTING & AUTOMATION)
    //    Real API: base https://api.bundle.social, every path under /api/v1,
    //    authentication via the `x-api-key` header.
    // =========================================================================

    /**
     * Map a platform name (dashboard key) to Bundle.social's UPPERCASE type
     * enum, which scout aliases handled too.
     */
    private static function bundleType(string $platform): ?string
    {
        $p = strtolower(trim($platform));
        return self::BUNDLE_TYPES[$p] ?? null;
    }

    /**
     * Resolve (or lazily create) the Bundle.social team used for all
     * Adsbooster organic operations. The team persists server-side; resolved
     * via GET /api/v1/team/ on each cold call, so no local state is needed.
     */
    private static function bundleTeamId(array $simulatedGuard = []): ?string
    {
        if (self::$bundleTeamId !== null) {
            return self::$bundleTeamId;
        }

        self::$lastBundleTeamFailure = null;

        $res = self::makeRequest('bundle_social', 'team/', 'GET', [], ['query' => ['limit' => 10]]);
        if (!empty($res['success'])) {
            $items = $res['data']['items'] ?? ($res['data'] ?? []);
            if (is_array($items)) {
                foreach ($items as $team) {
                    if (!empty($team['id'])) {
                        self::$bundleTeamId = (string)$team['id'];
                        return self::$bundleTeamId;
                    }
                }
            }
            // The call worked but the org has no team yet — create one.
            $create = self::makeRequest('bundle_social', 'team/', 'POST', [
                'name' => 'Adsbooster',
            ]);
            if (!empty($create['success']) && !empty($create['data']['id'])) {
                self::$bundleTeamId = (string)$create['data']['id'];
                return self::$bundleTeamId;
            }
            self::$lastBundleTeamFailure = self::describeFailure('bundle_social', $create);
            self::$bundleTeamId = null;
            return null;
        }

        // The lookup itself failed. Keep the precise reason (timeout vs
        // rejected key vs DNS) so the connect screen can tell the user what
        // to actually fix.
        self::$lastBundleTeamFailure = self::describeFailure('bundle_social', $res);

        // No team yet: create one (org defaults to the key's own organization).
        $create = self::makeRequest('bundle_social', 'team/', 'POST', [
            'name' => 'Adsbooster',
        ]);
        if (!empty($create['success']) && !empty($create['data']['id'])) {
            self::$bundleTeamId = (string)$create['data']['id'];
            return self::$bundleTeamId;
        }

        // Total failure (bad key / network): surface honestly, no invented id.
        self::$bundleTeamId = null;
        return null;
    }

    /**
     * Deterministic per-user Bundle.social team name.
     *
     * Bundle.social team names are 3-80 chars. The Adsbooster user id makes
     * the name stable across email/name changes; the email keeps it
     * recognizable on the provider side.
     */
    public static function bundleTeamNameForUser(int $userId): string
    {
        $email = '';
        $name  = '';
        try {
            $u = db()->fetchOne("SELECT email, full_name FROM users WHERE id = ?", [$userId]);
            $email = trim((string)($u['email'] ?? ''));
            $name  = trim((string)($u['full_name'] ?? ''));
        } catch (\Throwable $e) {
            // DB unavailable (CLI cold context) — id-only name still works.
        }
        $base = $email !== '' ? $email : ($name !== '' ? $name : 'user');
        // Collapse to one line and cap so the composed name never exceeds 80.
        $base = preg_replace('~\s+~', ' ', $base) ?? $base;
        $maxBase = 80 - strlen('Adsbooster – #') - strlen((string)$userId) - 1;
        $base = mb_substr($base, 0, max(1, $maxBase));
        return "Adsbooster – #{$userId} {$base}";
    }

    /**
     * Resolve (or lazily create) the PER-USER Bundle.social team.
     *
     * Every Adsbooster user owns a dedicated team that contains all social
     * accounts he/she connected/owns — posts, media uploads and comments of
     * that user live inside their own team, never mixed with another user's.
     *
     * Resolution (Bundle.social is the source of truth, no local ids stored):
     *   1. GET /api/v1/team/ → exact name match of bundleTeamNameForUser()
     *   2. Miss → POST /api/v1/team/ {name} → the fresh team id
     *   3. Fresh team + pre-existing connected rows (accounts attached to the
     *      legacy shared team before this feature) → best-effort
     *      POST /api/v1/social-account/copy from the shared team so the
     *      user's accounts land in their own team automatically.
     *
     * @param int $userId Adsbooster user id (> 0).
     * @return string|null The Bundle.social team id, or null when the
     *         gateway could not be reached (lastBundleTeamFailure explains).
     */
    public static function bundleTeamIdForUser(int $userId): ?string
    {
        if ($userId <= 0) {
            return self::bundleTeamId();
        }
        if (isset(self::$bundleTeamIdsByUser[$userId])) {
            return self::$bundleTeamIdsByUser[$userId];
        }

        self::$lastBundleTeamFailure = null;
        $teamName = self::bundleTeamNameForUser($userId);

        $res = self::makeRequest('bundle_social', 'team/', 'GET', [], ['query' => ['limit' => 50]]);
        $items = [];
        if (!empty($res['success'])) {
            $raw = $res['data']['items'] ?? ($res['data'] ?? []);
            if (is_array($raw)) {
                $items = array_values(array_filter($raw, 'is_array'));
            }
        } else {
            self::$lastBundleTeamFailure = self::describeFailure('bundle_social', $res);
        }

        foreach ($items as $team) {
            if (($team['name'] ?? '') === $teamName && !empty($team['id'])) {
                return self::$bundleTeamIdsByUser[$userId] = (string)$team['id'];
            }
        }

        // No per-user team yet — create it.
        $create = self::makeRequest('bundle_social', 'team/', 'POST', ['name' => $teamName]);
        if (empty($create['success']) || empty($create['data']['id'])) {
            self::$lastBundleTeamFailure = self::describeFailure('bundle_social', $create);
            return self::$bundleTeamIdsByUser[$userId] = null;
        }
        $teamId = (string)$create['data']['id'];
        self::$bundleTeamIdsByUser[$userId] = $teamId;

        // One-time migration: accounts connected BEFORE per-user teams lived
        // in the shared "Adsbooster" team. Copy every type this user has a
        // connected row for into their own team (best-effort — a refusal
        // here never blocks the connect/publish flow; the provider list is
        // the source of truth either way).
        $sharedTeamId = self::bundleTeamId();
        if ($sharedTeamId !== null && $sharedTeamId !== $teamId) {
            try {
                $types = [];
                foreach (db()->fetchAll(
                    "SELECT DISTINCT platform_name FROM connected_accounts
                     WHERE user_id = ? AND gateway_provider = 'bundle_social' AND status = 'connected'",
                    [$userId]
                ) as $r) {
                    $t = self::bundleType((string)($r['platform_name'] ?? ''));
                    if ($t !== null) {
                        $types[] = $t;
                    }
                }
                if ($types) {
                    self::makeRequest('bundle_social', 'social-account/copy', 'POST', [
                        'fromTeamId'         => $sharedTeamId,
                        'toTeamId'           => $teamId,
                        'socialAccountTypes' => $types,
                    ]);
                }
            } catch (\Throwable $copyErr) {
                error_log('Bundle.team per-user copy failed for user ' . $userId . ': ' . $copyErr->getMessage());
            }
        }

        return $teamId;
    }

    /**
     * Generate the social-account connection URL via Bundle.social.
     *
     * Real flow: POST /api/v1/social-account/connect with JSON body
     * {type, teamId, redirectUrl} returns {url}; the user is redirected to
     * that URL and Bundle.social runs the platform OAuth, then lands the
     * browser back on `redirectUrl` as-is (or with ?error= appended).
     *
     * @param string $returnPath Optional page basename the provider lands back
     *        on ('dashboard.php' (default) | 'social-connect.php' | 'onboarding.php').
     *        The signed state rides in the redirect query; the return page's
     *        own `bundle_connected` handler validates it.
     * @return string The OAuth URL (or '' when the gateway refused).
     */
    public static function getBundleConnectUrl(int $userId, string $platform, string $returnPath = 'dashboard.php'): string
    {
        $safeReturn = preg_replace('~[^\w\-]~', '', pathinfo($returnPath, PATHINFO_FILENAME)) ?: 'dashboard';
        self::$lastConnectFailure = null;

        $type = self::bundleType($platform);
        if ($type === null) {
            self::recordConnectFailure("unsupported organic platform \"{$platform}\"");
            return '';
        }

        $teamId = self::bundleTeamIdForUser($userId);
        if ($teamId === null) {
            $reason = self::$lastBundleTeamFailure
                ?: 'Bundle.social team could not be resolved and no further detail was returned by the gateway.';
            self::recordConnectFailure($reason);
            return '';
        }

        $state = self::issueGatewayState('bundle_social', $userId, $platform);
        // Clean URL (no .php): with a literal `?` query the provider lands
        // directly on the canonical route — no explicit-.php 301 hop.
        $redirectUrl = BASE_URL . "/" . $safeReturn . "?action=bundle_connected&state=" . urlencode($state);

        $res = self::makeRequest('bundle_social', 'social-account/connect', 'POST', [
            'type'        => $type,
            'teamId'      => $teamId,
            'redirectUrl' => $redirectUrl,
        ]);

        if (!empty($res['success']) && !empty($res['data']['url'])) {
            return (string)$res['data']['url'];
        }

        self::recordConnectFailure(self::describeFailure('bundle_social', $res));
        return '';
    }

    /**
     * Publish or schedule an organic post across connected channels.
     *
     * Real API: POST /api/v1/post/ with body
     * {teamId, title, postDate, status: DRAFT|SCHEDULED, socialAccountTypes: […],
     *  data: {PLATFORM: {text, uploadIds}}} (all fields required).
     * Media attachments are uploaded first via POST /api/v1/upload/from-url
     * {teamId, url} and referenced by upload id.
     *
     * $postPayload keys: account_ids[] | social_account_types[],
     * caption, media_urls[], scheduled_at (ISO8601|null), team_id (optional).
     */
    public static function createOrganicPost(array $postPayload): array
    {
        // Team resolution order: explicit team_id → PER-USER team (the owning
        // user's own Bundle team, where his/her connected accounts live) →
        // legacy shared team (payloads that predate per-user teams).
        $userId = (int)($postPayload['user_id'] ?? 0);
        $teamId = (string)($postPayload['team_id'] ?? '');
        if ($teamId === '' && $userId > 0) {
            $teamId = (string)(self::bundleTeamIdForUser($userId) ?? '');
        }
        if ($teamId === '') {
            $teamId = (string)(self::bundleTeamId() ?? '');
        }
        if ($teamId === '') {
            return [
                'success'     => false,
                'status_code' => 0,
                'error'       => 'Bundle.social team could not be resolved — post not dispatched.',
                'data'        => null,
            ];
        }

        $caption   = (string)($postPayload['caption'] ?? ($postPayload['text'] ?? ''));
        $mediaUrls = (array)($postPayload['media_urls'] ?? ($postPayload['media'] ?? []));
        $scheduledAt = $postPayload['scheduled_at'] ?? null;

        // --- socialAccountTypes: explicit list, else mapped from account ids,
        // else fall back to the connected platforms on the team.
        $types = [];
        foreach ((array)($postPayload['social_account_types'] ?? []) as $t) {
            $type = self::bundleType((string)$t);
            if ($type !== null && !in_array($type, $types, true)) {
                $types[] = $type;
            }
        }
        if (!$types) {
            foreach ((array)($postPayload['account_ids'] ?? []) as $id) {
                $type = self::bundleType((string)$id);
                if ($type !== null && !in_array($type, $types, true)) {
                    $types[] = $type;
                }
            }
        }
        if (!$types) {
            // Legacy gateway-shaped account ids (e.g. 'bndl_facebook_test',
            // local external_account_id values) — lift the platform name out
            // of the string itself.
            foreach ((array)($postPayload['account_ids'] ?? []) as $id) {
                $haystack = strtolower((string)$id);
                foreach (self::BUNDLE_TYPES as $name => $type) {
                    if (str_contains($haystack, str_replace('_', '', $name)) || str_contains($haystack, $name)) {
                        if (!in_array($type, $types, true)) {
                            $types[] = $type;
                        }
                        break;
                    }
                }
            }
        }
        if (!$types) {
            // Derive from the connected accounts table (organic rows are
            // gateway-shaped connected_accounts with platform_name keys).
            try {
                $rows = db()->fetchAll(
                    "SELECT DISTINCT platform_name FROM connected_accounts
                     WHERE gateway_provider = 'bundle_social' AND status = 'connected'"
                );
                foreach ($rows as $r) {
                    $type = self::bundleType((string)($r['platform_name'] ?? ''));
                    if ($type !== null) {
                        $types[] = $type;
                    }
                }
            } catch (\Throwable $e) {
                // fall through — the API answers 400 on an empty list
            }
        }
        if (!$types) {
            return [
                'success'     => false,
                'status_code' => 422,
                'error'       => 'No Bundle.social platform types could be derived from the payload or connected accounts.',
                'data'        => null,
            ];
        }

        // --- postDate / status: everything is handed over as SCHEDULED;
        // a null scheduled_at schedules the dispatch for "now" (Bundle
        // publishes it immediately at that timestamp).
        $postDate = $scheduledAt !== null
            ? date('Y-m-d\TH:i:s\Z', strtotime((string)$scheduledAt) ?: time())
            : gmdate('Y-m-d\TH:i:s\Z');

        // --- data payload: upload media per platform, then text + uploadIds.
        $data = [];
        foreach ($types as $type) {
            $uploadIds = [];
            foreach ($mediaUrls as $mu) {
                $mu = (string)$mu;
                if ($mu === '') {
                    continue;
                }
                $url = str_starts_with($mu, 'http') ? $mu : (BASE_URL . '/' . ltrim($mu, '/'));
                $up = self::makeRequest('bundle_social', 'upload/from-url', 'POST', [
                    'teamId' => $teamId,
                    'url'    => $url,
                ]);
                if (!empty($up['success']) && !empty($up['data']['id'])) {
                    $uploadIds[] = (string)$up['data']['id'];
                } elseif (!empty($up['data']['simulated'])) {
                    $uploadIds[] = 'sim_upload_' . count($uploadIds);
                }
            }
            $data[$type] = array_filter([
                'text'      => $caption !== '' ? $caption : null,
                'uploadIds' => $uploadIds ?: null,
            ]);
        }

        $body = [
            'teamId'             => $teamId,
            'title'              => mb_strlen($caption) > 90 ? mb_substr($caption, 0, 87) . '…' : ($caption !== '' ? $caption : 'Adsbooster Post'),
            'postDate'           => $postDate,
            'status'             => 'SCHEDULED',
            'socialAccountTypes' => $types,
            'data'               => $data ?: new \stdClass(),
        ];
        if (!empty($postPayload['first_comment'])) {
            $body['firstComment'] = (string)$postPayload['first_comment'];
        }

        $result = self::makeRequest('bundle_social', 'post/', 'POST', $body);

        // Legacy compatibility: carry the returned post id under 'post_id'.
        if (!empty($result['success']) && is_array($result['data'])) {
            $postData = $result['data'];
            if (isset($postData['id']) && !isset($postData['post_id'])) {
                $postData['post_id'] = (string)$postData['id'];
            }
            $result['data'] = $postData;
        }

        return $result;
    }

    /**
     * Retrieve Post Analytics via Bundle.social
     * (real endpoint: GET /api/v1/analytics/post?postId=…).
     */
    public static function getOrganicPostAnalytics(string $bundlePostId): array
    {
        $res = self::makeRequest('bundle_social', 'analytics/post', 'GET', [], [
            'query' => ['postId' => $bundlePostId],
        ]);

        // Normalize the documented metric names into the legacy envelope keys.
        if (!empty($res['success']) && is_array($res['data'])) {
            $d = $res['data'];
            foreach (['likes', 'comments', 'shares', 'views', 'impressions'] as $k) {
                if (isset($d[$k]) && !isset($d[strtolower($k)])) {
                    $d[$k] = (int)$d[$k];
                }
            }
            $res['data'] = $d;
        }
        return $res;
    }

    /**
     * Delete / Cancel Scheduled Post via Bundle.social
     * (real endpoint: DELETE /api/v1/post/{id}).
     */
    public static function deleteOrganicPost(string $bundlePostId): array
    {
        return self::makeRequest('bundle_social', 'post/' . urlencode($bundlePostId), 'DELETE');
    }

    /**
     * Sync a personal calendar event via the Zernio Ads & Productivity Engine.
     *
     * V2: POST /v2/calendars/events — required {title, start, end,
     * accountId}; accountId is the Zernio connection whose Google/Microsoft
     * calendar owns the OAuth token. When the payload carries no
     * calendar_account_id the first connected account is used (honest
     * refusal when none is connected — the event is never fabricated).
     *
     * $eventPayload keys: calendar_account_id, platform ('google_calendar'),
     * summary, description, start_time (ISO8601), end_time (ISO8601), timezone.
     */
    public static function createCalendarEvent(array $eventPayload): array
    {
        $start = (string)($eventPayload['start_time'] ?? gmdate('c'));
        $end   = (string)($eventPayload['end_time'] ?? gmdate('c', time() + 1800));

        $accountId = trim((string)($eventPayload['calendar_account_id'] ?? ''));
        if ($accountId === '' && !self::isSandboxMode('zernio')) {
            foreach (self::zernioListAccounts() as $acc) {
                if (!empty($acc['isActive']) && (string)($acc['id'] ?? '') !== '') {
                    $accountId = (string)$acc['id'];
                    break;
                }
            }
            if ($accountId === '') {
                return [
                    'success'     => false,
                    'status_code' => 400,
                    'data'        => ['error' => 'No connected Zernio calendar account is available — connect Google or Microsoft first.'],
                ];
            }
        }

        $body = [
            'accountId'   => $accountId,
            'title'       => (string)($eventPayload['summary'] ?? 'Adsbooster Event'),
            'description' => (string)($eventPayload['description'] ?? ''),
            'start'       => gmdate('Y-m-d\TH:i:s\Z', strtotime($start) ?: time()),
            'end'         => gmdate('Y-m-d\TH:i:s\Z', strtotime($end) ?: time() + 1800),
            'timezone'    => (string)($eventPayload['timezone'] ?? date_default_timezone_get()),
        ];

        return self::makeV2Request('calendars/events', 'POST', $body);
    }

    /**
     * Delete a previously synced calendar event via the Zernio gateway
     * (V2: DELETE /v2/calendars/events/{eventId}).
     */
    public static function deleteCalendarEvent(string $externalEventId): array
    {
        return self::makeV2Request('calendars/events/' . rawurlencode($externalEventId), 'DELETE');
    }

    /**
     * List the team's connected organic accounts (Bundle.social managed
     * connections) — read from the real team social-account surface:
     * GET /api/v1/social-account/by-type per connected platform type.
     *
     * @return array Legacy envelope; data.accounts carries a flattened
     *         per-platform account list (empty list when none connected).
     */
    /** Public wrapper: map a local platform key to its Bundle.social type (FACEBOOK, INSTAGRAM, …). */
    public static function bundlePlatformType(string $platform): ?string
    {
        return self::bundleType($platform);
    }

    /**
     * Verify a Bundle.social connection is REAL: the team must actually hold
     * an account of the given type (verified server-side via
     * GET /v1/social-account/by-type). OAuth callback query params are never
     * trusted — earlier code fabricated ids like 'bndl_facebook_…' and marked
     * accounts connected that did not exist on the gateway.
     *
     * @param string $type   Bundle.social UPPERCASE platform type.
     * @param int    $userId Owning Adsbooster user — the account is verified
     *         inside the user's OWN per-user team (0 = legacy shared team).
     * @return array{success:bool, error?:string, account?:array{id:string,name:string,avatar:string}}
     */
    public static function verifyBundleAccount(string $type, int $userId = 0): array
    {
        $teamId = $userId > 0 ? self::bundleTeamIdForUser($userId) : self::bundleTeamId();
        if ($teamId === null) {
            return ['success' => false, 'error' => 'the Bundle.social team could not be resolved (API key or connectivity issue)'];
        }

        $res = self::makeRequest('bundle_social', 'social-account/by-type', 'GET', [], [
            'query' => ['type' => $type, 'teamId' => $teamId],
        ]);
        if (empty($res['success'])) {
            $err = $res['error'] ?? '';
            if (is_array($err)) {
                $err = (string)($err['message'] ?? json_encode($err));
            }
            $err = trim((string)$err);
            if ($err === '') {
                $err = 'HTTP ' . (string)($res['status_code'] ?? 0);
            }
            return ['success' => false, 'error' => mb_substr($err, 0, 300)];
        }

        // Simulated-data guard (fail-closed): with a placeholder API key the
        // sandbox envelope still carries a plausible `id`, which used to slip
        // past the candidate loop and let the OAuth callbacks persist a
        // fabricated account id into `connected_accounts` as a REAL
        // connection. A simulated answer is by definition not a verified
        // connection — refuse it here so no caller can persist it.
        if (!empty($res['data']['simulated'])) {
            return ['success' => false, 'error' => 'the gateway answered from its sandbox (placeholder API key) — the connection cannot be verified as real'];
        }

        $data = $res['data'] ?? [];
        $candidates = is_array($data) ? ($data['items'] ?? ($data['accounts'] ?? (isset($data['id']) ? [$data] : []))) : [];
        foreach ((array)$candidates as $acc) {
            if (is_array($acc) && !empty($acc['id'])) {
                return [
                    'success' => true,
                    'account' => [
                        'id'     => (string)$acc['id'],
                        'name'   => (string)($acc['name'] ?? ($acc['displayName'] ?? ($acc['username'] ?? ($acc['accountName'] ?? '')))),
                        'avatar' => (string)($acc['avatarUrl'] ?? ($acc['avatar'] ?? '')),
                    ],
                ];
            }
        }
        return ['success' => false, 'error' => 'the gateway returned no usable account for this platform'];
    }

    public static function getBundleConnectedAccounts(): array
    {
        $types = [];
        try {
            $rows = db()->fetchAll(
                "SELECT DISTINCT platform_name FROM connected_accounts
                 WHERE gateway_provider = 'bundle_social' AND status = 'connected'"
            );
            foreach ($rows as $r) {
                $type = self::bundleType((string)($r['platform_name'] ?? ''));
                if ($type !== null) {
                    $types[] = $type;
                }
            }
        } catch (\Throwable $e) {
            $types = [];
        }

        if (!$types) {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'accounts'  => [],
                    'simulated' => self::isPlaceholderKey((string)self::getGatewayConfig('bundle_social')['api_key']),
                ],
            ];
        }

        $teamId = self::bundleTeamId();
        if ($teamId === null) {
            return [
                'success'     => false,
                'status_code' => 0,
                'error'       => 'Bundle.social team could not be resolved.',
                'data'        => null,
            ];
        }

        $accounts = [];
        foreach ($types as $type) {
            $res = self::makeRequest('bundle_social', 'social-account/by-type', 'GET', [], [
                'query' => ['type' => $type, 'teamId' => $teamId],
            ]);
            $items = is_array($res['data'] ?? null) ? $res['data'] : [];
            if (isset($items['id']) || (isset($res['data']['id']))) {
                $items = [$res['data']];
            }
            foreach ((array)$items as $item) {
                if (is_array($item) && !empty($item['id'])) {
                    $item['platform'] = strtolower((string)$type);
                    $accounts[] = $item;
                }
            }
        }

        $placeholderKey = self::isPlaceholderKey((string)self::getGatewayConfig('bundle_social')['api_key']);

        return [
            'success'     => true,
            'status_code' => 200,
            'data'        => [
                'accounts'  => $accounts,
                'simulated' => $placeholderKey,
            ],
        ];
    }

    // ---------------------------------------------------------------------
    //  COMMENT MODERATION (organic community management via Bundle.social)
    // ---------------------------------------------------------------------

    /**
     * List the comments on one published organic post
     * (real endpoint: GET /api/v1/comment/?postId=…).
     */
    public static function getPostComments(string $bundlePostId): array
    {
        $res = self::makeRequest('bundle_social', 'comment/', 'GET', [], [
            'query' => ['postId' => $bundlePostId],
        ]);

        if (!empty($res['success']) && is_array($res['data'])) {
            $items = $res['data']['items'] ?? ($res['data']['comments'] ?? []);
            if (!isset($res['data']['comments'])) {
                $res['data']['comments'] = is_array($items) ? $items : [];
            }
        }
        return $res;
    }

    /**
     * Reply to a comment from the connected account (async via the queue)
     * (real endpoint: POST /api/v1/comment/ — a reply is a new comment whose
     * internalParentCommentId references the parent comment).
     *
     * @param int $userId Owning user — resolves the comment's team inside the
     *        user's own per-user team (0 = legacy shared team).
     */
    public static function replyToComment(string $commentId, string $replyText, int $userId = 0): array
    {
        $teamId = $userId > 0
            ? (string)(self::bundleTeamIdForUser($userId) ?? '')
            : (string)(self::bundleTeamId() ?? '');
        if ($teamId === '') {
            return [
                'success'     => false,
                'status_code' => 0,
                'error'       => 'Bundle.social team could not be resolved — reply not dispatched.',
                'data'        => null,
            ];
        }

        return self::makeRequest('bundle_social', 'comment/', 'POST', [
            'teamId'                => $teamId,
            'text'                  => trim($replyText),
            'internalParentCommentId' => $commentId,
            'status'                => 'PENDING',
        ]);
    }

    /**
     * Moderate a comment: 'hide' | 'unhide' | 'delete' (performed by the
     * Bundle.social Gateway, which holds the platform credentials).
     *
     * Real API: PATCH /api/v1/comment/{id} (status change) for hide/unhide,
     * DELETE /api/v1/comment/{id} for delete.
     */
    public static function moderateComment(string $commentId, string $action): array
    {
        $action = strtolower(trim($action));
        if (!in_array($action, ['hide', 'unhide', 'delete'], true)) {
            throw new \InvalidArgumentException("Unsupported moderation action '{$action}' (allowed: hide, unhide, delete).");
        }

        if ($action === 'delete') {
            return self::makeRequest('bundle_social', 'comment/' . urlencode($commentId), 'DELETE');
        }

        // hide / unhide — status PATCH (Bundle accepts PATCH on comment status).
        return self::makeRequest('bundle_social', 'comment/' . urlencode($commentId), 'PATCH', [
            'status' => $action === 'hide' ? 'HIDDEN' : 'VISIBLE',
        ]);
    }

    // =========================================================================
    // 2. ZERNIO API METHODS (PAID ADVERTISING MANAGEMENT)
    //    Real API: base https://zernio.com/api/v1, Bearer key.
    // =========================================================================

    /** Zernio posting-platform alias → /v1/connect/{platform} segment name. */
    public static function zernioPlatformSegment(string $network): ?string
    {
        $n = strtolower(trim($network));
        return match ($n) {
            'facebook', 'meta', 'whatsapp', 'ctwa' => 'facebook',
            'instagram' => 'instagram',
            'linkedin' => 'linkedin',
            'tiktok' => 'tiktok',
            'twitter', 'x' => 'twitter',
            'pinterest' => 'pinterest',
            'google', 'google_ads', 'googleads', 'google-ad' => 'googleads',
            'google_business', 'googlebusiness' => 'googlebusiness',
            'snapchat', 'snapchat_ads', 'snapchatads' => 'snapchatads',
            'microsoft', 'microsoft_ads', 'microsoftads' => 'microsoftads',
            'reddit', 'reddit_ads', 'redditads' => 'redditads',
            default => $n !== '' ? $n : null,
        };
    }

    /**
     * V2 POST /connections `platform` value for an ADS connection
     * (V2 splits ad networks into their own `*ads` connection platforms:
     * metaads, tiktokads, googleads, xads, linkedinads, …). Organic
     * connections (facebook, instagram, googlebusiness, …) keep the plain
     * network name — use zernioPlatformSegment() for those.
     */
    public static function zernioAdsConnectionPlatform(string $network): ?string
    {
        $n = strtolower(trim($network));
        return match ($n) {
            'facebook', 'meta', 'instagram', 'whatsapp', 'ctwa' => 'metaads',
            'tiktok' => 'tiktokads',
            'google', 'google_ads', 'googleads', 'google-ad' => 'googleads',
            'linkedin', 'linkedin_ads', 'linkedinads' => 'linkedinads',
            'pinterest', 'pinterest_ads', 'pinterestads' => 'pinterestads',
            'twitter', 'x', 'x_ads', 'xads' => 'xads',
            'reddit', 'reddit_ads', 'redditads' => 'redditads',
            'microsoft', 'microsoft_ads', 'microsoftads' => 'microsoftads',
            'snapchat', 'snapchat_ads', 'snapchatads' => 'snapchatads',
            'openai', 'chatgpt' => 'openaiads',
            'amazon', 'amazon_ads', 'amazonads' => 'amazonads',
            'apple', 'apple_ads', 'appleads' => 'appleads',
            default => $n !== '' ? $n : null,
        };
    }

    /**
     * Canonical network name for comparing a stored account's platform with
     * a requested one across the V1/V2 naming split (meta↔facebook,
     * googleads↔google, x↔twitter, trailing "ads" stripped).
     */
    private static function zernioPlatformCanonical(string $platform): string
    {
        $n = strtolower(trim($platform));
        // metaads→meta, googleads→google, tiktokads→tiktok, xads→x, …
        if (str_ends_with($n, 'ads') && strlen($n) > 4) {
            $n = substr($n, 0, -3);
        }
        return match ($n) {
            'meta' => 'facebook',
            'x' => 'twitter',
            default => $n,
        };
    }

    /**
     * Build the Zernio ad-connect URL for one network.
     *
     * V2 flow (verified against the V2 OpenAPI spec):
     *  1. Ensure a profile exists for the user (POST /v2/profiles with
     *     externalId 'adsbooster_user_{id}'; duplicate → GET ?externalId=…).
     *  2. POST /v2/connections with the ads platform (metaads, tiktokads,
     *     googleads, …), profileId and redirectUrl.
     *  Response: status 'awaiting_authorization' + authUrl (send the user
     *  there), or status 'connected' + accountIds when the network already
     *  carries ad scopes (no OAuth needed).
     *
     * There is NO code/state completion step on Adsbooster's side: Zernio
     * completes the OAuth on its own callback and redirects the browser to
     * `redirectUrl` as-is (or with ?error= appended). Our signed state rides
     * inside the redirect_url query so dashboard.php can still validate it.
     *
     * @return string The authUrl (or an already-connected marker URL; '' on refusal).
     */
    public static function getZernioAdConnectUrl(int $userId, string $network, string $returnPath = 'dashboard.php'): string
    {
        $safeReturn = preg_replace('~[^\w\-]~', '', pathinfo($returnPath, PATHINFO_FILENAME)) ?: 'dashboard';
        self::$lastConnectFailure = null;
        $segment = self::zernioAdsConnectionPlatform($network);
        if ($segment === null) {
            self::recordConnectFailure("unsupported ads platform \"{$network}\"");
            return '';
        }

        $profileId = self::ensureZernioProfileId($userId, 'ads');
        if ($profileId === '') {
            return '';
        }

        // --- Step 2: start the ads connection (V2 POST /connections).
        $state = self::issueGatewayState('zernio', $userId, $network);
        // Clean URL (no .php): the provider lands directly on the canonical
        // route — no explicit-.php 301 hop.
        $redirectUrl = BASE_URL . "/" . $safeReturn . "?action=zernio_connected&state=" . urlencode($state);

        $res = self::makeV2Request('connections', 'POST', [
            'platform'    => $segment,
            'profileId'   => $profileId,
            'redirectUrl' => $redirectUrl,
        ]);

        if (!empty($res['success']) && is_array($res['data'])) {
            $status = (string)($res['data']['status'] ?? '');
            if (!empty($res['data']['authUrl']) && $status !== 'connected') {
                return (string)$res['data']['authUrl'];
            }
            if ($status === 'connected' || !empty($res['data']['accountIds'])) {
                // Same account already carries ad scopes — nothing to
                // OAuth. Send the user straight to the (state-validated)
                // connection confirmation on the dashboard.
                return $redirectUrl . '&already=1';
            }
        }

        self::recordConnectFailure(self::describeFailure('zernio', $res));
        return '';
    }

    /**
     * Build the Zernio Google Business Profile OAuth URL using the user's
     * own Zernio profile. Google Business is a publishing account, not an ad
     * account, so it uses the standard /connect/googlebusiness route.
     */
    public static function getZernioGoogleBusinessConnectUrl(int $userId, string $returnPath = 'social-connect.php'): string
    {
        self::$lastConnectFailure = null;
        $profileId = self::ensureZernioProfileId($userId, 'Google Business');
        if ($profileId === '') {
            return '';
        }

        $safeReturn = preg_replace('~[^\w\-]~', '', pathinfo($returnPath, PATHINFO_FILENAME)) ?: 'social-connect';
        $state = self::issueGatewayState('zernio', $userId, 'google_business');
        $redirectUrl = BASE_URL . '/' . $safeReturn . '?action=zernio_connected&state=' . urlencode($state);
        $res = self::makeV2Request('connections', 'POST', [
            'platform'    => 'googlebusiness',
            'profileId'   => $profileId,
            'redirectUrl' => $redirectUrl,
        ]);

        if (!empty($res['success']) && is_array($res['data'])) {
            $status = (string)($res['data']['status'] ?? '');
            if (!empty($res['data']['authUrl']) && $status !== 'connected') {
                return (string)$res['data']['authUrl'];
            }
            if ($status === 'connected' || !empty($res['data']['accountIds'])) {
                return $redirectUrl . '&already=1';
            }
        }

        self::recordConnectFailure(self::describeFailure('zernio', $res));
        return '';
    }

    private static function ensureZernioProfileId(int $userId, string $journey): string
    {
        $externalId = 'adsbooster_user_' . $userId;
        $res = self::makeV2Request('profiles', 'POST', [
            'name'       => 'Adsbooster User ' . $userId,
            'externalId' => $externalId,
        ]);

        // Sandbox first: a simulated profile must never be used as if it
        // were a real workspace (sentinel consumed by callers below).
        if (!empty($res['data']['simulated'])) {
            return 'sim_profile';
        }

        $profile = is_array($res['data'] ?? null) ? $res['data'] : [];
        $profileId = (string)($profile['id'] ?? '');
        if ($profileId === '' && is_array($res['data'] ?? null)) {
            $profileId = (string)($res['data']['details']['existingProfileId'] ?? '');
        }
        if ($profileId === '') {
            // 409 duplicate_external_id (or any refusal): resolve the existing
            // profile by its external id instead — POST /v2/profiles is unique
            // on externalId.
            $find = self::makeV2Request('profiles', 'GET', [], ['query' => ['externalId' => $externalId, 'limit' => 1]]);
            $items = is_array($find['data'] ?? null)
                ? ((array)($find['data']['data'] ?? ($find['data']['profiles'] ?? [])))
                : [];
            foreach ($items as $first) {
                if (is_array($first) && !empty($first['id'])) {
                    $profileId = (string)$first['id'];
                    break;
                }
            }
        }
        if ($profileId === '') {
            self::recordConnectFailure(self::describeFailure('zernio', $res) . ' Could not resolve a Zernio profile for the ' . $journey . ' journey.');
        }
        return $profileId;
    }

    /**
     * Launch a paid campaign via POST /v1/ads/create (legacy single-creative
     * shape, works on every supported ad platform).
     *
     * Documented required fields: accountId (Zernio connection id) and
     * adAccountId (platform ad account, e.g. act_…). For Meta the legacy
     * creative shape additionally requires budgetAmount, headline, body,
     * callToAction, exactly one of imageUrl/video, and linkUrl.
     *
     * $adPayload keys (legacy contract preserved):
     *  - ad_account_id / zernio_account_id: Zernio connection id (accountId)
     *  - platform_ad_account_id: platform ad account (adAccountId); resolved
     *    via GET /v1/ads/accounts when omitted
     *  - platforms: ['facebook'|'instagram'|…] (first entry picks the CTA
     *    platform prefix for status writes)
     *  - title/objective/budget_amount/budget_type/headline/primary_text/
     *    destination_url/creative_media_url/media_type/targeting
     */
    public static function launchPaidCampaign(array $adPayload): array
    {
        $accountId = trim((string)($adPayload['ad_account_id'] ?? ($adPayload['zernio_account_id'] ?? '')));
        $platforms = array_values(array_filter(array_map(
            static fn ($value): string => strtolower(trim((string)$value)),
            (array)($adPayload['platforms'] ?? [])
        )));
        $requestedPlatform = $platforms[0] ?? '';
        if ($accountId === '') {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'No verified Zernio account is assigned to this campaign. Connect the selected platform and retry.'],
            ];
        }

        $mediaUrl = (string)($adPayload['creative_media_url'] ?? ($adPayload['media_url'] ?? ''));
        if ($mediaUrl !== '' && !str_starts_with($mediaUrl, 'http')) {
            $mediaUrl = BASE_URL . '/' . ltrim($mediaUrl, '/');
        }
        $isVideo = str_contains(strtolower((string)($adPayload['media_type'] ?? '')), 'video')
            || (bool)preg_match('~\.(mp4|mov|webm|m4v)(\?|$)~i', $mediaUrl);

        $goal = strtolower((string)($adPayload['objective'] ?? 'conversions'));
        $cta  = (string)($adPayload['call_to_action'] ?? 'LEARN_MORE');

        $body = [
            'accountId'    => $accountId,
            'adAccountId'  => (string)($adPayload['platform_ad_account_id'] ?? ''),
            'name'         => (string)($adPayload['campaign_name'] ?? ($adPayload['title'] ?? 'Adsbooster Campaign')),
            'campaignName' => (string)($adPayload['title'] ?? 'Adsbooster Campaign'),
            'goal'         => $goal,
            'budgetAmount' => (float)($adPayload['budget_amount'] ?? 10.0),
            'budgetType'   => (string)($adPayload['budget_type'] ?? 'daily'),
            'headline'     => (string)($adPayload['headline'] ?? ''),
            'body'         => (string)($adPayload['primary_text'] ?? ''),
            'callToAction' => $cta,
            'linkUrl'      => (string)($adPayload['destination_url'] ?? BASE_URL),
        ];
        // accountId self-heal: locally stored connection ids may be stale or
        // placeholder rows (pre-verification). Resolve a REAL connection id
        // from GET /v1/accounts, whose items carry `_id`. Prefer a real
        // account whose platform matches the campaign's platforms.
        $accPlatform = '';
        $accName     = '';
        $userId = (int)($adPayload['user_id'] ?? 0);
        $realAccounts = $userId > 0 ? self::zernioListAccountsForUser($userId) : [];
        if ($userId <= 0) {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'A campaign owner is required to verify its Zernio account.'],
            ];
        }
        foreach ($realAccounts as $realAccount) {
            if ((string)($realAccount['id'] ?? '') === $accountId) {
                $accPlatform = (string)($realAccount['platform'] ?? '');
                $accName = (string)($realAccount['name'] ?? '');
                break;
            }
        }
        if ($realAccounts !== [] && $accPlatform === '') {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'The stored Zernio account is no longer available. Reconnect this platform before launching.'],
            ];
        }
        if ($realAccounts === [] && !self::isSandboxMode('zernio')) {
            return [
                'success' => false,
                'status_code' => 502,
                'data' => ['error' => 'Zernio accounts could not be verified; campaign dispatch was stopped.'],
            ];
        }
        $expectedPlatform = $requestedPlatform !== '' ? self::zernioPlatformSegment($requestedPlatform) : null;
        if ($expectedPlatform !== null && $accPlatform !== ''
            && self::zernioPlatformCanonical($accPlatform) !== self::zernioPlatformCanonical($expectedPlatform)) {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'The connected Zernio account does not match the selected campaign network.'],
            ];
        }
        if ($accPlatform === '' && $requestedPlatform !== '') {
            $accPlatform = (string)(self::zernioPlatformSegment($requestedPlatform) ?? '');
        }

        // Goal validation is per platform: googleads only accepts
        // engagement | traffic | awareness | video_views — remap the
        // internal objective honestly instead of letting the launch die.
        if ($accPlatform === 'googleads') {
            $goalMap = [
                'conversions' => 'traffic', 'conversion' => 'traffic',
                'sales'       => 'traffic', 'leads'      => 'traffic',
                'clicks'      => 'traffic', 'link_clicks'=> 'traffic',
                'reach'       => 'awareness',
                'video'       => 'video_views', 'views' => 'video_views',
            ];
            $goal = $goalMap[$goal] ?? (in_array($goal, ['engagement', 'traffic', 'awareness', 'video_views'], true) ? $goal : 'traffic');
            $body['goal'] = $goal;
        }

        // Creative media: only TikTok takes the `video` field; Google Ads
        // (and every other platform) rejects it with INVALID_FIELD_VALUE and
        // takes the media URL via the documented `imageUrl` overload.
        if ($isVideo && $mediaUrl !== '') {
            if ($accPlatform === 'tiktok') {
                $body['video'] = ['url' => $mediaUrl];
            } else {
                $body['imageUrl'] = $mediaUrl;
            }
        } elseif ($mediaUrl !== '') {
            $body['imageUrl'] = $mediaUrl;
        }
        if ($accPlatform === 'googleads' && !empty($body['imageUrl'])) {
            // Google Display requires BOTH a landscape (1.91:1) and a square
            // (1:1) image — supplying only one is rejected as "Too few."
            // With a single creative source we send the same URL for both
            // slots so the launch is accepted (Google re-checks aspect ratios
            // at review time).
            $body['images'] = ['landscape' => $mediaUrl, 'square' => $mediaUrl];
        }
        if ($accPlatform === 'googleads' && empty($body['businessName'])) {
            $body['businessName'] = $accName !== '' ? $accName : get_setting('site_name', 'Adsbooster');
        }

        // adAccountId is required but the caller may not know it: resolve the
        // connection's first ad account once — V2 GET /ad-accounts lists every
        // ad account the key reaches (cursor list, items carry `id`).
        if ($body['adAccountId'] === '') {
            $accs = self::getZernioAdAccounts($accountId);
            $items = (array)($accs['data']['accounts'] ?? ($accs['data']['ad_accounts'] ?? ($accs['data']['items'] ?? [])));
            foreach ($items as $acc) {
                if (is_array($acc) && !empty($acc['id'])) {
                    $body['adAccountId'] = (string)$acc['id'];
                    break;
                }
            }
        }
        if ($body['adAccountId'] === '' && !self::isSandboxMode('zernio')) {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'No ad account is available on the connected Zernio account. Reconnect the platform and retry.'],
            ];
        }

        if (!empty($adPayload['targeting']) && is_array($adPayload['targeting'])) {
            // Zernio rejects unknown fields (INVALID_FIELD_VALUE) and the
            // internal targeting_spec is snake_case housekeeping + comma
            // strings — normalize to the clean TargetingSpec contract.
            $normalized = self::zernioNormalizeTargeting($adPayload['targeting'], (string)$body['adAccountId']);
            if ($normalized) {
                $body['targeting'] = $normalized;
            }
        }

        unset($body['id']);

        // V2: the ad account rides in the PATH (POST /v2/ad-accounts/
        // {adAccountId}/ads) — it never appears in the body.
        $adAccountId = (string)$body['adAccountId'];
        unset($body['accountId'], $body['adAccountId']);

        $endpoint = 'ad-accounts/' . rawurlencode($adAccountId) . '/ads';
        if ($requestedPlatform === 'whatsapp') {
            // V2 click-to-WhatsApp ads live on their own operation with an
            // explicit destination list. V2 has NO wa_message_template_id —
            // the welcome message/prefill mechanism replaces it, so the
            // template id is dropped honestly instead of being faked.
            $body = [
                'name'         => (string)$body['name'],
                'campaignName' => (string)$body['campaignName'],
                'objective'    => 'OUTCOME_ENGAGEMENT',
                'destinations' => ['whatsapp'],
                'budgetAmount' => (float)$body['budgetAmount'],
                'budgetType'   => (string)$body['budgetType'],
                'headline'     => (string)$body['headline'],
                'body'         => (string)$body['body'],
            ];
            $targetingSpec = is_array($adPayload['targeting'] ?? null) ? $adPayload['targeting'] : [];
            $templateValue = $targetingSpec['wa_message_template_id'] ?? '';
            if (!is_scalar($templateValue)) {
                return [
                    'success' => false,
                    'status_code' => 400,
                    'data' => ['error' => 'The WhatsApp message template ID must be text.'],
                ];
            }
            if ($isVideo && $mediaUrl !== '') {
                $body['video'] = ['url' => $mediaUrl];
            } elseif ($mediaUrl !== '') {
                $body['imageUrl'] = $mediaUrl;
            } else {
                return [
                    'success' => false,
                    'status_code' => 400,
                    'data' => ['error' => 'Click-to-WhatsApp ads require an uploaded image or video creative.'],
                ];
            }
            if (!empty($adPayload['targeting']) && is_array($adPayload['targeting'])) {
                $targeting = self::zernioNormalizeTargeting($adPayload['targeting'], $adAccountId);
                if ($targeting !== []) {
                    $body['targeting'] = $targeting;
                }
            }
            $endpoint = 'ad-accounts/' . rawurlencode($adAccountId) . '/messaging-ads';
        }

        $internalCampaignId = (int)($adPayload['internal_campaign_id'] ?? 0);
        $idempotencyKey = $internalCampaignId > 0
            ? 'adsbooster_campaign_' . $internalCampaignId
            : 'zern_launch_' . bin2hex(random_bytes(12));
        $result = self::makeV2Request($endpoint, 'POST', $body, [
            'headers' => ['Idempotency-Key: ' . $idempotencyKey],
        ]);

        // V2 answers 202 + a job for ad creation: follow the job (bounded)
        // so the caller receives a settled campaign id instead of a ticket.
        if (!empty($result['success']) && (int)($result['status_code'] ?? 0) === 202 && is_array($result['data'] ?? null)) {
            $job = $result['data'];
            $jobId = (string)($job['id'] ?? '');
            if ($jobId === '' && !empty($result['location'])) {
                $jobId = basename((string)$result['location']);
            }
            if (!in_array((string)($job['status'] ?? ''), ['succeeded', 'failed'], true) && $jobId !== '') {
                $job = self::awaitV2Job($jobId);
            }
            if ((string)($job['status'] ?? '') === 'failed') {
                $messages = [];
                foreach ((array)($job['errors'] ?? []) as $err) {
                    if (is_array($err) && !empty($err['message'])) {
                        $messages[] = (string)$err['message'];
                    }
                }
                $message = $messages !== []
                    ? implode('; ', $messages)
                    : 'Zernio reported the ad creation job as failed.';
                return [
                    'success'     => false,
                    'status_code' => 502,
                    'error'       => $message,
                    'data'        => ['error' => $message, 'job' => $job],
                ];
            }
            // Surface the settled job result (campaignId / platformCampaignId
            // / ads[]) at the top of data for the legacy mapping below.
            $merged = array_merge((array)($job['result'] ?? []), is_array($result['data']) ? $result['data'] : []);
            $merged['job'] = $job;
            $result['data'] = $merged;
        }

        // Legacy contract: surface the campaign id under data.campaign_id.
        if (!empty($result['success']) && is_array($result['data']) && !isset($result['data']['campaign_id'])) {
            $d = $result['data'];
            $campaignId = (string)
                ($d['platformCampaignId']
                ?? ($d['campaign']['id'] ?? '')
                ?? ($d['ad']['platformCampaignId'] ?? '')
                ?? ($d['campaignId'] ?? '')
                ?? ($d['ad']['id'] ?? '')
                ?? '');
            if ($campaignId !== '') {
                $d['campaign_id'] = $campaignId;
            }
            $result['data'] = $d;
        }

        return $result;
    }

    /**
     * Pause / Resume Ad Campaign Status via Zernio API
     * (V2: PATCH /v2/campaigns/{campaignId} with body {status: active|paused};
     * the campaign id accepts a Zernio or a platform id, and a non-staged
     * patch answers 200 with the updated campaign — a SYNCHRONOUS
     * confirmation, which the "persist only on gateway confirmation" contract
     * requires).
     *
     * @param string $zernioCampaignId Platform campaign id (platformCampaignId)
     * @param string $status           'active' | 'paused'
     * @param string $platform         Posting platform segment (kept for the
     *                                 call signature; V2 needs no disambiguator)
     */
    public static function setAdCampaignStatus(string $zernioCampaignId, string $status, string $platform = 'facebook'): array
    {
        $status = strtolower(trim($status));
        if (!in_array($status, ['active', 'paused'], true)) {
            throw new \InvalidArgumentException("Unsupported campaign status '{$status}' (allowed: active, paused).");
        }

        $result = self::makeV2Request('campaigns/' . rawurlencode($zernioCampaignId), 'PATCH', [
            'status' => $status,
        ]);
        // Legacy contract: callers read data.status / data.updated.
        if (!empty($result['success']) && is_array($result['data'])) {
            $result['data']['updated'] = 1;
            $result['data']['skipped'] = 0;
        }
        return $result;
    }


    /**
     * Fetch Real-Time Campaign Performance Metrics via Zernio API
     * (V2: GET /v2/metrics/campaigns?campaignId=…&granularity=total —
     * stored campaign metrics; the campaign id accepts a Zernio or a
     * platform id).
     */
    public static function getCampaignMetrics(string $zernioCampaignId, string $platform = ''): array
    {
        $res = self::makeV2Request('metrics/campaigns', 'GET', [], [
            'query' => [
                'campaignId'  => $zernioCampaignId,
                'granularity' => 'total',
            ],
        ]);

        // Flatten the V2 rows ({data:[{metrics:{…}}]}) into the legacy
        // metrics keys callers read (AdMetrics vocabulary: spend,
        // impressions, clicks, ctr, cpc, conversions, roas, purchaseValue …).
        if (!empty($res['success']) && is_array($res['data']) && !isset($res['data']['simulated'])) {
            $d = $res['data'];
            $metrics = $d['metrics'] ?? null;
            if (!is_array($metrics)) {
                $rows = (array)($d['data'] ?? []);
                foreach ($rows as $row) {
                    if (is_array($row) && is_array($row['metrics'] ?? null)) {
                        $metrics = $row['metrics'];
                        break;
                    }
                }
            }
            if (is_array($metrics)) {
                $d['metrics'] = $metrics;
                foreach (['spend', 'impressions', 'reach', 'clicks', 'ctr', 'cpc', 'cpm', 'conversions', 'purchaseValue', 'roas'] as $k) {
                    if (isset($metrics[$k])) {
                        $d[$k] = is_numeric($metrics[$k]) ? (float)$metrics[$k] : $metrics[$k];
                    }
                }
                $res['data'] = $d;
            }
        }
        return $res;
    }

    /**
     * Delete Ad Campaign via Zernio API
     * (V2: DELETE /v2/campaigns/{campaignId} — accepts a Zernio or a
     * platform id; 202 when the delete is staged, 204 when immediate).
     */
    public static function deleteAdCampaign(string $zernioCampaignId): array
    {
        return self::makeV2Request('campaigns/' . rawurlencode($zernioCampaignId), 'DELETE');
    }

    /**
     * List all connected Zernio ad accounts (real endpoint:
     * GET /v1/ads/accounts?accountId={connectionId} — verified live: the
     * connection `accountId` is REQUIRED and the response carries
     * {accounts: [{id: "act_…", name, currency, selected, …}]}).
     *
     * @param string|null $zernioAccountId A Zernio ads connection id. When
     *        omitted, every `connected_accounts` row routed through Zernio
     *        (gateway_provider = 'zernio') is queried in turn.
     * @return array Legacy envelope; data.ad_accounts carries the flattened
     *         platform ad account list.
     */
    /**
     * REAL Zernio connected accounts (GET /v2/accounts), normalized to
     * [{id, platform, isActive, name, profile_id}]. The provider's own list
     * is the source of truth — locally stored connection ids may be stale or
     * placeholder rows that never resolve.
     *
     * Simulated-data guard (fail-closed): a placeholder API key must never
     * surface sandbox accounts as verified Zernio connections — the
     * ad-account OAuth callbacks iterate THIS list and persist the matched
     * id into `connected_accounts`. An empty list makes every caller refuse
     * honestly instead of recording a fabricated account.
     */
    public static function zernioListAccounts(?string $profileId = null): array
    {
        $query = ['limit' => 100];
        if ($profileId !== null && $profileId !== '') {
            // Server-side scoping: Zernio filters the list to the profile's
            // own accounts (the V2 /accounts contract), so one workspace
            // user's accounts can never be borrowed by another.
            $query['profileId'] = $profileId;
        }
        $res = self::makeV2Request('accounts', 'GET', [], ['query' => $query]);
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            return [];
        }
        if (!empty($res['data']['simulated'])) {
            return [];
        }
        $items = $res['data']['data'] ?? ($res['data']['accounts'] ?? ($res['data']['items'] ?? []));
        if (!is_array($items)) {
            return [];
        }
        $out = [];
        foreach ($items as $it) {
            if (!is_array($it)) {
                continue;
            }
            $itemProfileId = $it['profileId'] ?? ($it['profile_id'] ?? '');
            if (is_array($itemProfileId)) {
                $itemProfileId = $itemProfileId['id'] ?? ($itemProfileId['_id'] ?? '');
            }
            $itemProfileId = is_scalar($itemProfileId) ? (string)$itemProfileId : '';
            // Defense in depth: when the item carries its profile, it must
            // match the requested one even if the API-side filter missed it.
            if ($profileId !== null && $itemProfileId !== '' && !hash_equals($profileId, $itemProfileId)) {
                continue;
            }
            $id = (string)($it['id'] ?? ($it['_id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $status = (string)($it['status'] ?? '');
            $out[] = [
                'id'         => $id,
                'platform'   => (string)($it['platform'] ?? ''),
                // V2 status: connected | disconnected | parked.
                'isActive'   => $status === '' ? !empty($it['isActive']) : $status === 'connected',
                'name'       => (string)($it['displayName'] ?? ($it['username'] ?? '')),
                'profile_id' => $itemProfileId !== '' ? $itemProfileId : (string)($query['profileId'] ?? ''),
                'status'     => $status,
            ];
        }
        return $out;
    }

    /**
     * List only accounts assigned to this Adsbooster user's Zernio profile.
     * Missing profile metadata fails closed instead of borrowing another
     * workspace user's account during callback or campaign dispatch.
     */
    public static function zernioListAccountsForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $profileId = self::ensureZernioProfileId($userId, 'account verification');
        if ($profileId === '' || $profileId === 'sim_profile') {
            return [];
        }
        return self::zernioListAccounts($profileId);
    }

    /**
     * Convert the internal targeting_spec (snake_case form fields from
     * create-ad.php plus housekeeping keys written by the queue worker) into
     * the clean Zernio TargetingSpec contract:
     *   - camelCase ageMin/ageMax (ints clamped to 13–65, min <= max)
     *   - countries: ISO-3166-1 alpha-2 codes, resolved via V2
     *     GET /ad-accounts/{adAccountId}/targeting/search (dimension=geo,
     *     exact country-type name match); 2-letter codes pass through
     *   - interests: array of {id, name} resolved via the same V2 search
     *     (dimension=interest, interestKeyword fallback); unresolvable names
     *     are DROPPED rather than sent — Zernio rejects unknown values with
     *     INVALID_FIELD_VALUE, which kills the entire launch
     *   - every internal/unrecognized key is dropped (whitelist contract)
     *
     * @param string $adAccountId Platform ad account id (V2 search lives on
     *        the ad account, not the connection).
     */
    private static function zernioNormalizeTargeting(array $raw, string $adAccountId): array
    {
        $out = [];
        $accId = $adAccountId !== '' ? $adAccountId : 'default';

        // ageMin / ageMax.
        $ageMin = $raw['ageMin'] ?? ($raw['age_min'] ?? null);
        $ageMax = $raw['ageMax'] ?? ($raw['age_max'] ?? null);
        if ($ageMin !== null && $ageMin !== '') {
            $ageMin = max(13, min(65, (int)$ageMin));
            $out['ageMin'] = $ageMin;
        }
        if ($ageMax !== null && $ageMax !== '') {
            $ageMax = max(13, min(65, (int)$ageMax));
            if (isset($out['ageMin']) && $ageMax < $out['ageMin']) {
                $ageMax = $out['ageMin'];
            }
            $out['ageMax'] = $ageMax;
        }

        // countries: "United States, United Kingdom" | ["US","GB"] | mixed.
        $countries = [];
        $geoNames  = [];
        $geoRaw    = $raw['countries'] ?? ($raw['geo'] ?? '');
        $geoParts  = is_array($geoRaw)
            ? $geoRaw
            : (preg_split('~[,;]\s*~', trim((string)$geoRaw)) ?: []);
        foreach ($geoParts as $g) {
            $g = trim((string)$g);
            if ($g === '') {
                continue;
            }
            if (preg_match('~^[A-Za-z]{2}$~', $g)) {
                $countries[] = strtoupper($g);
            } else {
                $geoNames[] = $g;
            }
        }
        foreach (array_unique($geoNames) as $nm) {
            try {
                $r = self::makeV2Request('ad-accounts/' . rawurlencode($accId) . '/targeting/search', 'GET', [], [
                    'query' => ['dimension' => 'geo', 'q' => $nm],
                ]);
            } catch (\Throwable $e) {
                continue;
            }
            $hits = (array)($r['data']['results'] ?? ($r['data']['data'] ?? []));
            foreach ($hits as $hit) {
                if (is_array($hit)
                    && ($hit['type'] ?? '') === 'country'
                    && strcasecmp((string)($hit['name'] ?? ''), $nm) === 0
                    && !empty($hit['id'])) {
                    $countries[] = strtoupper((string)$hit['id']);
                    break;
                }
            }
        }
        $countries = array_values(array_unique($countries));
        if ($countries) {
            $out['countries'] = $countries;
        }

        // interests: "A, B" | ["A","B"] | [{id,name},...].
        $resolved  = [];
        $intNames  = [];
        $intRaw    = $raw['interests'] ?? [];
        $intParts  = is_array($intRaw)
            ? $intRaw
            : (preg_split('~[,;]\s*~', trim((string)$intRaw)) ?: []);
        foreach ($intParts as $it) {
            if (is_array($it)) {
                if (!empty($it['id'])) {
                    $resolved[] = ['id' => (string)$it['id'], 'name' => (string)($it['name'] ?? '')];
                }
            } else {
                $n = trim((string)$it);
                if ($n !== '') {
                    $intNames[] = $n;
                }
            }
        }
        foreach (array_unique($intNames) as $nm) {
            $hit = null;
            foreach (['interest', 'interestKeyword'] as $dim) {
                try {
                    $r = self::makeV2Request('ad-accounts/' . rawurlencode($accId) . '/targeting/search', 'GET', [], [
                        'query' => ['dimension' => $dim, 'q' => $nm],
                    ]);
                } catch (\Throwable $e) {
                    continue;
                }
                $results = (array)($r['data']['results'] ?? ($r['data']['data'] ?? []));
                if ($results) {
                    $candidate = reset($results);
                    if (is_array($candidate) && !empty($candidate['id'])) {
                        $hit = $candidate;
                    }
                    break;
                }
            }
            if ($hit !== null) {
                $resolved[] = ['id' => (string)$hit['id'], 'name' => (string)($hit['name'] ?? $nm)];
            }
            // Unresolvable interests are dropped silently — sending them
            // invalidates the whole launch (INVALID_FIELD_VALUE).
        }
        if ($resolved) {
            $out['interests'] = $resolved;
        }

        // gender passthrough (all|male|female → 0|1|2), ints pass through.
        $gender = $raw['gender'] ?? null;
        if ($gender !== null && $gender !== '' && $gender !== 'all') {
            $map = ['male' => 1, 'female' => 2];
            $out['gender'] = is_string($gender) && isset($map[strtolower($gender)])
                ? $map[strtolower($gender)]
                : (int)$gender;
        }

        return $out;
    }

    public static function getZernioAdAccounts(?string $zernioAccountId = null): array
    {
        // V2: GET /ad-accounts lists every ad account the key reaches
        // (cursor list; optional connectionId/profileId/platform filters).
        // The V1 per-connection loop is gone — the provider's own list is
        // the single source of truth, unioned with locally stored ids so a
        // stale row can never silently hide a real account.
        $query = ['limit' => 100];
        if ($zernioAccountId !== null && $zernioAccountId !== '') {
            $query['connectionId'] = $zernioAccountId;
        }

        $res = self::makeV2Request('ad-accounts', 'GET', [], ['query' => $query]);
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            // Honest failure: surface the provider's refusal (or sandbox
            // envelope) instead of fabricating an empty list.
            return $res;
        }

        $items = (array)($res['data']['data'] ?? ($res['data']['accounts'] ?? ($res['data']['items'] ?? [])));
        $allAccounts = [];
        foreach ($items as $acc) {
            if (is_array($acc) && !empty($acc['id'])) {
                if ($zernioAccountId !== null && $zernioAccountId !== '') {
                    $acc['zernioAccount'] = $zernioAccountId;
                }
                $allAccounts[] = $acc;
            }
        }

        // Locally stored connection ids (kept for callers that read
        // data.connections as the candidate connection list).
        $connectionIds = [];
        if ($zernioAccountId !== null && $zernioAccountId !== '') {
            $connectionIds[] = $zernioAccountId;
        } else {
            try {
                $rows = db()->fetchAll(
                    "SELECT DISTINCT external_account_id FROM connected_accounts
                     WHERE gateway_provider = 'zernio' AND status = 'connected'
                       AND external_account_id <> ''"
                );
                foreach ($rows as $r) {
                    $cid = (string)($r['external_account_id'] ?? '');
                    if ($cid !== '') {
                        $connectionIds[] = $cid;
                    }
                }
            } catch (\Throwable $e) {
                $connectionIds = [];
            }
        }

        return [
            'success'     => true,
            'status_code' => 200,
            'data'        => [
                'accounts'    => $allAccounts,
                'ad_accounts' => $allAccounts,
                'connections' => $connectionIds,
                // Propagated so no caller can persist sandbox rows as real.
                'simulated'   => !empty($res['data']['simulated']),
            ],
            'raw'         => (string)($res['raw'] ?? ''),
        ];
    }

    /**
     * Retrieve full campaign detail (settings, budget, delivery)
     * from the Zernio Ads Engine
     * (V2: GET /v2/campaigns/{campaignId} — accepts a Zernio or a platform
     * id; an ambiguous platform id answers 400 listing the Zernio ids).
     */
    public static function getCampaignDetail(string $zernioCampaignId): array
    {
        return self::makeV2Request('campaigns/' . rawurlencode($zernioCampaignId), 'GET');
    }

    /**
     * Adjust a live campaign budget (manual scaling; auto-budget scaling
     * lives in the performance cron via the same endpoint).
     * (V2: PATCH /v2/campaigns/{campaignId} with budget {amount,type};
     * fields left out are kept, and a non-staged patch answers 200 with the
     * updated campaign — synchronous confirmation.)
     *
     * @param int|float $amount New budget amount (whole currency units)
     * @param string    $type   'daily' | 'lifetime' (V2 AdBudget.type)
     * @param string    $platform Posting platform (kept for the signature)
     */
    public static function setCampaignBudget(string $zernioCampaignId, $amount, string $type = 'daily', string $platform = ''): array
    {
        $amount = (float)$amount;
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Budget amount must be greater than zero.');
        }
        $type = in_array(strtolower($type), ['daily', 'lifetime'], true) ? strtolower($type) : 'daily';

        $result = self::makeV2Request('campaigns/' . rawurlencode($zernioCampaignId), 'PATCH', [
            'budget' => ['amount' => $amount, 'type' => $type],
        ]);

        // Legacy contract: callers read data.budget as the new numeric amount;
        // the provider's structured AdBudget {amount, type} is preserved
        // alongside under data.budget_detail.
        if (!empty($result['success']) && is_array($result['data'])) {
            $d = $result['data'];
            if (isset($d['budget']) && is_array($d['budget'])) {
                $d['budget_detail'] = $d['budget'];
            }
            $d['budget'] = $amount;
            $result['data'] = $d;
        }

        return $result;
    }

    /**
     * Deliver a conversion through the official Zernio V2 Tracking API.
     * V2 uses a Zernio SocialAccount ID plus its configured destination ID;
     * network and pixel ids alone are not sufficient to route an event.
     */
    public static function sendConversionEvent(array $eventPayload): array
    {
        $accountId = trim((string)($eventPayload['account_id'] ?? ''));
        $destinationId = trim((string)($eventPayload['pixel_id'] ?? ''));
        if ($accountId === '' || $destinationId === '') {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'A verified Zernio account_id and conversion destination pixel_id are required.'],
            ];
        }

        $config = self::getGatewayConfig('zernio');
        $apiKey = (string)($config['api_key'] ?? '');
        if (self::isPlaceholderKey($apiKey)) {
            return self::simulateResponse('zernio', 'tracking/conversions', 'POST', [
                'accountId' => $accountId,
                'destinationId' => $destinationId,
                'events' => [['eventName' => (string)($eventPayload['event'] ?? 'PageView')]],
            ]);
        }

        $eventInput = [
            'event_name' => (string)($eventPayload['event'] ?? 'PageView'),
            'event_time' => (float)($eventPayload['event_time'] ?? time()),
            'action_source' => 'website',
        ];
        if (!empty($eventPayload['event_id'])) {
            $eventInput['event_id'] = (string)$eventPayload['event_id'];
        }
        if (!empty($eventPayload['event_source_url'])) {
            $eventInput['source_url'] = (string)$eventPayload['event_source_url'];
        }

        $userData = is_array($eventPayload['user_data'] ?? null) ? $eventPayload['user_data'] : [];
        $userInput = [];
        foreach ([
            'em' => 'email',
            'ph' => 'phone',
            'client_ip_address' => 'ip_address',
            'client_user_agent' => 'user_agent',
            'external_id' => 'external_id',
        ] as $source => $target) {
            if (isset($userData[$source]) && is_scalar($userData[$source]) && (string)$userData[$source] !== '') {
                $userInput[$target] = (string)$userData[$source];
            }
        }
        if ($userInput !== []) {
            $eventInput['user'] = new \Zernio\V2\Model\CreateConversionsRequestEventsInnerAnyOfUser($userInput);
        }

        $customData = is_array($eventPayload['custom_data'] ?? null) ? $eventPayload['custom_data'] : [];
        if (isset($customData['value']) && is_numeric($customData['value'])) {
            $eventInput['value'] = (float)$customData['value'];
        }
        if (isset($customData['currency']) && is_scalar($customData['currency'])) {
            $eventInput['currency'] = strtoupper(trim((string)$customData['currency']));
        }
        if (isset($customData['order_id']) && is_scalar($customData['order_id'])) {
            $userInput['order_id'] = (string)$customData['order_id'];
            $eventInput['user'] = new \Zernio\V2\Model\CreateConversionsRequestEventsInnerAnyOfUser($userInput);
        }

        $request = new \Zernio\V2\Model\CreateConversionsRequest([
            'account_id' => $accountId,
            'destination_id' => $destinationId,
            'events' => [new \Zernio\V2\Model\CreateConversionsRequestEventsInner($eventInput)],
        ]);
        if (!empty($eventPayload['test_event_code'])) {
            $request->setTestCode((string)$eventPayload['test_event_code']);
        }

        try {
            $client = new \Zernio\V2\Client\ZernioV2Client(['apiKey' => $apiKey]);
            $api = $client->api(\Zernio\V2\Api\TrackingApi::class);
            [$response, $statusCode] = $api->createConversionsWithHttpInfo($request);
            $data = is_object($response) && method_exists($response, 'jsonSerialize')
                ? $response->jsonSerialize()
                : $response;
            return [
                'success' => true,
                'status_code' => (int)$statusCode,
                'data' => is_array($data) ? $data : ['response' => $data],
            ];
        } catch (\Throwable $e) {
            $statusCode = (int)$e->getCode();
            return [
                'success' => false,
                'status_code' => $statusCode > 0 ? $statusCode : 0,
                'error' => $e->getMessage(),
                'data' => ['error' => $e->getMessage()],
            ];
        }
    }

    /**
     * Publish one Google Business Profile update through Zernio V2.
     * This method is called only by the CLI queue worker.
     */
    public static function createGoogleBusinessPost(string $accountId, string $content, string $idempotencyKey): array
    {
        $accountId = trim($accountId);
        $content = trim($content);
        if ($accountId === '' || $content === '') {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'A verified Google Business account and post content are required.'],
            ];
        }

        $config = self::getGatewayConfig('zernio');
        $apiKey = (string)($config['api_key'] ?? '');
        if (self::isPlaceholderKey($apiKey)) {
            return [
                'success' => true,
                'status_code' => 202,
                'data' => ['simulated' => true, 'message' => 'Google Business post held in Zernio sandbox; no post was published.'],
            ];
        }

        $request = new \Zernio\V2\Model\CreatePostRequest([
            'content' => $content,
            'publish_now' => true,
            'platforms' => [
                new \Zernio\V2\Model\CreatePostRequestPlatformsInner([
                    'platform' => 'googlebusiness',
                    'account_id' => $accountId,
                ]),
            ],
        ]);

        try {
            $client = new \Zernio\V2\Client\ZernioV2Client(['apiKey' => $apiKey]);
            $api = $client->api(\Zernio\V2\Api\PostsApi::class);
            [$response, $statusCode] = $api->createPostWithHttpInfo($request, $idempotencyKey);
            $data = is_object($response) && method_exists($response, 'jsonSerialize')
                ? $response->jsonSerialize()
                : $response;
            return [
                'success' => true,
                'status_code' => (int)$statusCode,
                'data' => is_array($data) ? $data : ['response' => $data],
            ];
        } catch (\Throwable $e) {
            $statusCode = (int)$e->getCode();
            return [
                'success' => false,
                'status_code' => $statusCode > 0 ? $statusCode : 0,
                'error' => $e->getMessage(),
                'data' => ['error' => $e->getMessage()],
            ];
        }
    }
}
