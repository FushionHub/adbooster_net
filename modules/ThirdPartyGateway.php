<?php
declare(strict_types=1);

/**
 * Unified Third-Party Service Gateway — Adsbooster.net
 *
 * Zernio API V2 (https://api.zernio.com/v2, Bearer key, official SDK
 * zernio-dev/zernio-php / Zernio\V2\ZernioV2Client via makeV2Request())
 *    -> Sole external provider: Paid Advertising + Organic Publishing +
 *       Calendar + Tracking + Google Business
 *    (connections POST /v2/connections, accounts GET /v2/accounts,
 *     profiles POST|GET /v2/profiles, posts POST|GET|DELETE /v2/posts,
 *     ad create POST /v2/ad-accounts/{id}/ads [202 + job → awaitV2Job],
 *     campaign PATCH|GET|DELETE /v2/campaigns/{id},
 *     metrics GET /v2/metrics/campaigns and /v2/metrics/posts,
 *     ad accounts GET /v2/ad-accounts,
 *     tracking events POST /v2/tracking/events (profileId + Idempotency-Key),
 *     forwarding rules POST /v2/tracking/forwarding-rules,
 *     reviews GET /v2/replies POST /v2/reviews/{id}/replies,
 *     destinations GET /v2/accounts/{id}/destinations,
 *     calendar POST|DELETE /v2/calendars/events)
 *
 * Bundle.social was REMOVED as a provider (architecture decision, 2026):
 * organic connect/publish/analytics/verify moved onto Zernio V2, per-user
 * Bundle teams became per-user Zernio profiles, and the comment/DM features
 * were dropped with it (product scope excludes comments and DMs). No
 * Bundle.social endpoint may be reintroduced.
 *
 * SPEC SOURCES (verified against the providers' live docs):
 *  - Zernio V2: https://zernio.com/openapi-v2.json (994 paths, OpenAPI 3.1)
 *    + docs.zernio.com + the bundled spec inside the official SDK package.
 *    V1 (zernio.com/api/v1) is deprecated and stops receiving features on
 *    2027-03-07 — no new V1 call may be added.
 *
 * NO DIRECT PLATFORM API REMNANTS: this class is the ONLY external-call
 * surface outside cron/queue_worker.php, and no segment ever contacts
 * platform endpoints (graph.facebook.com, business-api.tiktok.com, …)
 * directly — the gateway holds all platform credentials.
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../config/apikeys.php';
require_once __DIR__ . '/ad_destination.php';

class ThirdPartyGateway
{
    /** Canonical provider base URL (real, documented V2 endpoint). */
    private const ZERNIO_BASE = 'https://api.zernio.com/v2';

    /**
     * The most recent provider job id handed to awaitV2Job() in this
     * process (null when none). The queue worker copies it onto the
     * async_job_queue row (zernio_job_id) after the handler completes,
     * so a job's provider-side trace survives the HTTP 202 -> poll hop.
     */
    public static ?string $lastAwaitedJobId = null;

    /** Human-readable reason the last connect-URL build refused (null when none). */
    private static ?string $lastConnectFailure = null;

    /**
     * Provider-advised retry delay (seconds) from the most recent error —
     * the queue worker resets this before each job and reads it in failJob
     * so a 429's Retry-After wins over the generic exponential backoff.
     */
    public static ?int $lastRetryAfterSeconds = null;

    /** Pull retry_after_seconds / retryAfter out of a V2 error details tree. */
    private static function extractRetryAfter(mixed $node): ?int
    {
        if (is_array($node)) {
            foreach (['retry_after_seconds', 'retryAfterSeconds', 'retry_after', 'retryAfter'] as $key) {
                if (isset($node[$key]) && is_numeric($node[$key]) && (float)$node[$key] > 0) {
                    return (int)ceil((float)$node[$key]);
                }
            }
            foreach ($node as $value) {
                $found = self::extractRetryAfter($value);
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /**
     * Follow V2 cursor pagination (cursor / limit / pagination.nextCursor /
     * hasMore) across pages and concatenate the items. Bounded by
     * $maxPages so a pathological provider answer can never loop forever.
     * Simulated answers keep their flag and yield no items.
     *
     * @return array{success:bool,status_code:int,items:array,simulated:bool,error:?string}
     */
    public static function fetchAllPages(string $endpoint, array $query = [], int $maxPages = 10, int $limit = 100): array
    {
        $items = [];
        $cursor = '';
        $statusCode = 200;
        for ($page = 0; $page < max(1, $maxPages); $page++) {
            $q = $query;
            $q['limit'] = max(1, min(100, $limit));
            if ($cursor !== '') {
                $q['cursor'] = $cursor;
            }
            $res = self::makeV2Request($endpoint, 'GET', [], ['query' => $q]);
            $statusCode = (int)($res['status_code'] ?? 0);
            if (empty($res['success'])) {
                return [
                    'success' => false, 'status_code' => $statusCode, 'items' => $items,
                    'simulated' => !empty($res['data']['simulated']),
                    'error' => (string)($res['error'] ?? 'Zernio refused the paged list request.'),
                ];
            }
            $data = $res['data'];
            $pageItems = [];
            $nextCursor = '';
            $hasMore = false;
            if (is_array($data)) {
                if (isset($data['pagination']) && is_array($data['pagination'])) {
                    $nextCursor = (string)($data['pagination']['nextCursor'] ?? '');
                    $hasMore = (bool)($data['pagination']['hasMore'] ?? ($nextCursor !== ''));
                }
                $list = $data['data'] ?? ($data['items'] ?? null);
                if (is_array($list)) {
                    $pageItems = $list;
                } elseif (array_is_list($data)) {
                    $pageItems = $data;
                }
            }
            if (is_array($res['data'] ?? null) && !empty($res['data']['simulated'])) {
                // Sandbox page: never surface its rows as real items.
                return [
                    'success' => true, 'status_code' => $statusCode, 'items' => [],
                    'simulated' => true, 'error' => null,
                ];
            }
            $items = array_merge($items, $pageItems);
            if (!$hasMore || $nextCursor === '' || $nextCursor === $cursor) {
                break;
            }
            $cursor = $nextCursor;
        }
        $simulated = false;
        return [
            'success' => true, 'status_code' => $statusCode, 'items' => $items,
            'simulated' => $simulated, 'error' => null,
        ];
    }

    /** Why did the last getOrganicConnectUrl/getZernioAdConnectUrl call return ''? */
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
     * @param array<string,mixed> $res The gateway envelope from makeV2Request().
     */
    public static function describeFailure(string $provider, array $res): string
    {
        $providerLabel = $provider === 'zernio' ? 'Zernio' : ucfirst(str_replace('_', ' ', $provider));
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
     * Health of the Zernio gateway journey for status displays
     * (mode = live/sandbox). Zernio is the sole provider: organic, ads,
     * calendar and tracking all resolve through the same key.
     */
    public static function connectionHealth(): array
    {
        $health = [];
        foreach (['zernio'] as $provider) {
            try {
                $key = (string)(self::getGatewayConfig($provider)['api_key'] ?? '');
            } catch (\Throwable $e) {
                $key = '';
            }
            $health[$provider] = [
                'mode'       => (!self::isForceSandbox() && $key !== '' && !self::isPlaceholderKey($key)) ? 'live' : 'sandbox',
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
        if ($provider === 'zernio') {
            if ($apiKey === '') {
                $apiKey = api_key('ZERNIO_API_KEY', 'zernio_api_key', 'YOUR_ZERNIO_API_KEY');
            }
            return ['api_key' => $apiKey, 'base_url' => self::ZERNIO_BASE];
        }

        // Bundle.social was removed as a provider (Zernio is the sole
        // gateway) — a stale 'bundle_social' lookup must fail loudly
        // instead of silently reviving the retired integration.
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
        // Resolve first so an unknown provider still fails loudly even when
        // the sandbox is forced (the removed bundle_social must never
        // silently resolve again).
        $config = self::getGatewayConfig($provider);
        return self::isForceSandbox() || self::isPlaceholderKey((string)($config['api_key'] ?? ''));
    }

    /**
     * Verification seam: ADBOOSTER_FORCE_SANDBOX=1 (environment) forces every
     * gateway answer through the sandbox simulation even when the database
     * carries a live key. Used by database/smoke_simulated_guards.php so the
     * fail-closed simulated-data guards can be exercised deterministically —
     * and without ever making a live provider call — against any database,
     * including a production dump with real credentials. Never set it in a
     * production environment.
     */
    private static function isForceSandbox(): bool
    {
        $v = getenv('ADBOOSTER_FORCE_SANDBOX');
        return $v !== false && $v !== '' && $v !== '0';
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
     * One Zernio V2 request answering in the envelope shape every caller
     * expects — {success, status_code, data, error, raw} — so the queue
     * worker, cron and smoke suite keep their contract.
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
        if (self::isForceSandbox() || self::isPlaceholderKey($apiKey)) {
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
            // Preserve the full unified error surface (code / retryable /
            // requestId / details) and the provider's retry guidance: the
            // queue worker reads $lastRetryAfterSeconds to honour Retry-After
            // on 429s instead of guessing its own backoff.
            $retryAfter = self::extractRetryAfter($e->details);
            if ($retryAfter === null && (int)$e->status === 429) {
                $retryAfter = 60;
            }
            if ($retryAfter !== null) {
                self::$lastRetryAfterSeconds = $retryAfter;
            }
            return [
                'success'     => false,
                'status_code' => $e->status,
                'error'       => $e->getMessage(),
                'code'        => $e->errorCode,
                'retryable'   => $e->retryable,
                'request_id'  => $e->requestId,
                'details'     => $e->details,
                'retry_after_seconds' => $retryAfter,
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
        self::$lastAwaitedJobId = $jobId !== '' ? $jobId : self::$lastAwaitedJobId;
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

        // Async jobs (publish / ad create follow-ups) ---------------
        if (str_starts_with($ep, 'jobs/') && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'id'         => basename($ep),
                    'status'     => 'succeeded',
                    'result'     => [],
                    'simulated'  => true,
                ],
            ];
        }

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

        // Post boosts (POST ad-accounts/{id}/boosts) → settled job -------
        if (str_starts_with($ep, 'ad-accounts/') && $m === 'POST' && str_ends_with($ep, '/boosts')) {
            return [
                'success'     => true,
                'status_code' => 202,
                'data'        => [
                    'id'        => 'zern_sim_job_' . $id,
                    'status'    => 'succeeded',
                    'type'      => 'boost_create',
                    'result'    => [
                        'campaignId' => 'zern_cmp_' . $id,
                        'simulated'  => true,
                    ],
                    'errors'    => [],
                    'simulated' => true,
                ],
            ];
        }

        // Creator campaigns (list/create) --------------------------------
        if ($ep === 'creator-campaigns' && $m === 'GET') {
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
        if ($ep === 'creator-campaigns' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'id'        => 'zern_sim_cc_' . $id,
                    'name'      => (string)($body['name'] ?? ''),
                    'status'    => 'draft',
                    'simulated' => true,
                ],
            ];
        }

        // Creator moderation reads/actions (sandbox shapes) --------------
        if (preg_match('~^creator-campaigns/[^/]+/(participants|submissions|samples)$~', $ep) && $m === 'GET') {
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
        if ($ep === 'metrics/creator-campaigns' && $m === 'GET') {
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
        if (str_starts_with($ep, 'creator-campaigns/') && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'id'        => basename($ep),
                    'status'    => 'ok',
                    'simulated' => true,
                ],
            ];
        }

        // Managed ad accounts by Zernio (reads + onboarding create) -------
        if ($ep === 'ads/managed-ad-accounts' && $m === 'GET') {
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
        if ($ep === 'ads/managed-capabilities' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['simulated' => true],
            ];
        }
        if ($ep === 'ads/managed-budget' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['state' => 'not_enrolled', 'simulated' => true],
            ];
        }
        if ($ep === 'ads/managed-onboardings' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'enrollment' => ['id' => 'zern_sim_enroll_' . $id, 'status' => 'pending'],
                    'account'    => null,
                    'simulated'  => true,
                ],
            ];
        }
        if (str_starts_with($ep, 'ads/managed-ad-accounts/') && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['id' => basename($ep), 'simulated' => true],
            ];
        }

        // Single account/post reads (truncated-webhook refetch) ----------
        if (preg_match('~^accounts/[^/]+$~', $ep) && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['id' => basename($ep), 'type' => 'account', 'simulated' => true],
            ];
        }
        if (preg_match('~^posts/[^/]+$~', $ep) && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['id' => basename($ep), 'status' => 'published', 'simulated' => true],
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

        // Google Business location insights ------------------------------
        // Keyword mode (groupBy=keyword) answers keyword rows; plain mode
        // answers the documented metric keys. Both flagged simulated.
        if ($ep === 'metrics/insights' && $m === 'GET') {
            $groupBy = (string)($_GET['groupBy'] ?? '');
            if ($groupBy === 'keyword') {
                return [
                    'success'     => true,
                    'status_code' => 200,
                    'data'        => [
                        'data'       => [[
                            'date'             => date('Y-m-01'),
                            'breakdown'        => 'keyword',
                            'dimension'        => 'sandbox keyword (simulated)',
                            'dimensionId'      => null,
                            'metrics'          => ['impressions' => 42, 'impressions_threshold' => null],
                        ]],
                        'pagination' => ['nextCursor' => null, 'hasMore' => false],
                        'meta'       => ['entity' => 'insights', 'platform' => 'googlebusiness', 'granularity' => 'total', 'groupBy' => 'keyword'],
                        'simulated'  => true,
                    ],
                ];
            }
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [[
                        'date'    => date('Y-m-d'),
                        'metrics' => [
                            'WEBSITE_CLICKS'                    => 0,
                            'CALL_CLICKS'                       => 0,
                            'BUSINESS_IMPRESSIONS_MOBILE_SEARCH' => 0,
                            'BUSINESS_DIRECTION_REQUESTS'       => 0,
                        ],
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'meta'       => ['entity' => 'insights', 'platform' => 'googlebusiness', 'granularity' => 'total', 'dataDelay' => 'Data may be delayed 2-3 days'],
                    'simulated'  => true,
                ],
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
                // 201 (created synchronously) so no sandbox publish ever
                // enters the 202 job-polling path against the simulator.
                'success'     => true,
                'status_code' => 201,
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
        if (str_starts_with($ep, 'posts/') && $m === 'PATCH') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'id'        => basename($ep),
                    'status'    => !empty($body['publishNow']) ? 'publishing' : 'scheduled',
                    'content'   => (string)($body['content'] ?? ''),
                    'simulated' => true,
                    'message'   => 'Update held by Zernio (Simulated Sandbox) — nothing was changed on the platform.',
                ],
            ];
        }
        if (preg_match('~/posts/[^/]+/(retries|edits)$~', $ep, $pm) && $m === 'POST') {
            // 202 + job shape: awaitV2Job() then polls the simulated
            // GET jobs/{id}, which answers succeeded with an empty result.
            return [
                'success'     => true,
                'status_code' => 202,
                'data'        => [
                    'id'        => 'job_' . $id,
                    'status'    => 'running',
                    'type'      => $pm[1] === 'retries' ? 'post_retry' : 'post_edit',
                    'simulated' => true,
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
        if ($ep === 'external-posts' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => ['items' => []],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }

        // Inbound webhook subscriptions -----------------------------------
        if ($ep === 'webhooks' && $m === 'GET') {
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
        if ($ep === 'webhooks' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'id'         => 'wh_' . $id,
                    'name'       => (string)($body['name'] ?? ''),
                    'url'        => (string)($body['url'] ?? ''),
                    'events'     => (array)($body['events'] ?? []),
                    'isActive'   => false,
                    'simulated'  => true,
                    // A sandbox secret is never issued: with placeholder keys
                    // nothing is registered and deliveries can never happen.
                    'message'    => 'Subscription held by Zernio (Simulated Sandbox) — no endpoint was registered and no secret was issued.',
                ],
            ];
        }
        if (str_starts_with($ep, 'webhooks/') && $m === 'DELETE') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['id' => basename($ep), 'deleted' => true, 'simulated' => true],
            ];
        }
        if (preg_match('~/webhooks/[^/]+/deliveries$~', $ep) && $m === 'GET') {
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
        if (str_ends_with($ep, '/tests') && str_contains($ep, '/webhooks/') && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'delivered'    => false,
                    'errorMessage' => 'Simulated sandbox — no test event was delivered to the receiver.',
                    'simulated'    => true,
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

        // Google Business destinations + reviews --------------------------
        if (preg_match('#^accounts/[^/]+/destinations$#', $ep) && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [[
                        'id'            => 'sim_location_' . $id,
                        'name'          => 'Sandbox location (simulated)',
                        'isDefault'     => true,
                        'kind'          => 'location',
                        'address'       => '1 Simulated St',
                        'category'      => 'Local business',
                        'websiteUrl'    => null,
                        'placeId'       => null,
                        'isVerified'    => true,
                        'averageRating' => null,
                        'totalReviewCount' => null,
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }
        if ($ep === 'reviews' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [[
                        'id'          => 'sim_account:sim_review_' . $id,
                        'platform'    => 'googlebusiness',
                        'locationId'  => 'locations/sim_location_' . $id,
                        'rating'      => 5,
                        'text'        => 'Sandbox review (simulated) — never shown as real.',
                        'reviewer'    => ['displayName' => 'Simulated reviewer'],
                        'hasReply'    => false,
                        'createdAt'   => date('c'),
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }
        if (str_starts_with($ep, 'reviews/') && str_ends_with($ep, '/replies') && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => ['id' => basename($ep, '/replies'), 'simulated' => true, 'message' => 'Review reply held in Zernio sandbox; nothing was posted to Google.'],
            ];
        }

        // Tracking / conversions ----------------------------------------
        // List reads answer list envelopes (not the POST 202 shape) so
        // callers can walk data[] while still seeing simulated: true.
        if ($ep === 'tracking/ad-accounts' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [[
                        'accountId'    => 'zern_sim_login_' . $id,
                        'platform'     => 'meta',
                        'adAccountId'  => 'act_sim' . $id,
                        'name'         => 'Sandbox ad account (simulated)',
                        'destinations' => [],
                        'canCreate'    => true,
                        'picked'       => null,
                        'rules'        => [],
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }
        if ($ep === 'tracking/destinations' && $m === 'GET') {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => [
                    'data'       => [[
                        'id'   => 'zern_sim_dest_' . $id,
                        'name' => 'Sandbox destination (simulated)',
                        'type' => 'Purchase',
                    ]],
                    'pagination' => ['nextCursor' => null, 'hasMore' => false],
                    'simulated'  => true,
                ],
            ];
        }
        if ($ep === 'tracking/destinations' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'id'        => 'zern_sim_dest_' . $id,
                    'name'      => (string)($body['name'] ?? 'Sandbox destination'),
                    'type'      => (string)($body['type'] ?? 'Purchase'),
                    'simulated' => true,
                ],
            ];
        }
        if ($ep === 'tracking/forwarding-rules' && $m === 'POST') {
            return [
                'success'     => true,
                'status_code' => 201,
                'data'        => [
                    'id'            => 'zern_sim_rule_' . $id,
                    'profileId'     => (string)($body['profileId'] ?? ''),
                    'accountId'     => (string)($body['accountId'] ?? ''),
                    'destinationId' => (string)($body['destinationId'] ?? ''),
                    'sources'       => (array)($body['sources'] ?? ['web']),
                    'simulated'     => true,
                ],
            ];
        }
        if (str_starts_with($ep, 'tracking/forwarding-rules') && $m === 'GET') {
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
    // The organic ('zernio_organic') and paid-ads ('zernio') authentication
    // journeys each issue their own HMAC-signed connect state. The provider
    // name and the user id are inside the signature payload and every state
    // is single-use, so an organic state can never be replayed against the
    // ad-account flow (or vice versa), and connect callbacks cannot be
    // forged via URL editing.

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
    // 1. ORGANIC SOCIAL — Zernio V2 (connect, publish, analytics, verify)
    //    Bundle.social was removed as a provider: Zernio is now the sole
    //    gateway for organic publishing too (POST /v2/posts, GET /v2/accounts,
    //    GET /v2/metrics/posts). Organic connections use the plain network
    //    platform names (facebook, instagram, tiktok, twitter, linkedin,
    //    pinterest, youtube); the per-user Bundle teams are replaced by
    //    per-user Zernio profiles (ensureZernioProfileId). Comment
    //    moderation/reply features were removed with Bundle.social — the
    //    product scope deliberately excludes comments and DMs.
    // =========================================================================

    /**
     * Map an Adsbooster platform key to the V2 organic connection platform
     * (POST /v2/connections `platform` / POST /v2/posts destination
     * `platform`). Organic platform names are the plain network names;
     * 'meta' and 'x' are UI aliases. Unsupported keys answer null so the
     * caller can refuse honestly instead of dispatching to a dead channel.
     */
    public static function organicConnectionPlatform(string $platform): ?string
    {
        $p = strtolower(trim($platform));
        return match ($p) {
            'meta', 'facebook' => 'facebook',
            'instagram' => 'instagram',
            'tiktok' => 'tiktok',
            'twitter', 'x' => 'twitter',
            'linkedin' => 'linkedin',
            'pinterest' => 'pinterest',
            'youtube' => 'youtube',
            'threads' => 'threads',
            'reddit' => 'reddit',
            'bluesky' => 'bluesky',
            'snapchat' => 'snapchat',
            'google_business', 'googlebusiness' => 'googlebusiness',
            default => null,
        };
    }

    /**
     * Generate the organic social-account connection URL (Zernio V2).
     *
     * Real flow (verified against the V2 OpenAPI spec):
     *  1. Ensure a profile for the user (POST /v2/profiles with externalId
     *     'adsbooster_user_{id}'; duplicate → GET ?externalId=…).
     *  2. POST /v2/connections {platform, profileId, redirectUrl} →
     *     status 'awaiting_authorization' + authUrl (send the user there),
     *     or status 'connected' + accountIds when the network is already
     *     authorized (no OAuth needed).
     *
     * The signed state rides inside redirectUrl so the return page's
     * `social_connected` handler can validate it. The organic and ads
     * journeys use DIFFERENT state provider labels ('zernio_organic' vs
     * 'zernio') so a state issued for one journey can never be replayed on
     * the other (the provider-bound state boundary).
     *
     * @param string $returnPath Optional page basename the provider lands back on.
     * @return string The OAuth URL (or '' when the gateway refused).
     */
    public static function getOrganicConnectUrl(int $userId, string $platform, string $returnPath = 'dashboard.php'): string
    {
        $safeReturn = preg_replace('~[^\w\-]~', '', pathinfo($returnPath, PATHINFO_FILENAME)) ?: 'dashboard';
        self::$lastConnectFailure = null;

        $network = self::organicConnectionPlatform($platform);
        if ($network === null) {
            self::recordConnectFailure("unsupported organic platform \"{$platform}\"");
            return '';
        }

        $profileId = self::ensureZernioProfileId($userId, 'organic');
        if ($profileId === '') {
            return '';
        }

        $state = self::issueGatewayState('zernio_organic', $userId, $platform);
        // Clean URL (no .php): with a literal `?` query the provider lands
        // directly on the canonical route — no explicit-.php 301 hop.
        $redirectUrl = BASE_URL . "/" . $safeReturn . "?action=social_connected&state=" . urlencode($state);

        $res = self::makeV2Request('connections', 'POST', [
            'platform'    => $network,
            'profileId'   => $profileId,
            'redirectUrl' => $redirectUrl,
        ]);

        if (!empty($res['success']) && is_array($res['data'])) {
            $status = (string)($res['data']['status'] ?? '');
            if (!empty($res['data']['authUrl']) && $status !== 'connected') {
                return (string)$res['data']['authUrl'];
            }
            if ($status === 'connected' || !empty($res['data']['accountIds'])) {
                // Already authorized — send the user straight to the
                // (state-validated) connection confirmation.
                return $redirectUrl . '&already=1';
            }
        }

        self::recordConnectFailure(self::describeFailure('zernio', $res));
        return '';
    }

    /**
     * Publish or schedule an organic post across connected channels
     * (Zernio V2).
     *
     * Real API: POST /v2/posts with body {content, platforms:[{platform,
     * accountId}], mediaItems:[{type,url}], scheduledFor | publishNow,
     * isDraft, profileId} — 201 = created, 202 = accepted (Location job).
     *
     * $postPayload keys: account_ids[] | social_account_types[] |
     * platforms[], caption, media_urls[], scheduled_at (ISO8601|null),
     * user_id, is_draft, first_comment.
     *
     * Honesty rules:
     *  - placeholder key → the sandbox answer, flagged simulated:true;
     *  - live mode resolves every destination accountId from GET /v2/accounts
     *    (the provider is the source of truth); platforms without a connected
     *    account are dropped with a warning, and when NO destination has an
     *    account the post is REFUSED — never dispatched to a fabricated one;
     *  - first_comment has no V2 equivalent and is reported as dropped
     *    instead of silently ignored.
     */
    public static function createOrganicPost(array $postPayload): array
    {
        $caption    = (string)($postPayload['caption'] ?? ($postPayload['text'] ?? ''));
        $mediaUrls  = (array)($postPayload['media_urls'] ?? ($postPayload['media'] ?? []));
        $scheduledAt = $postPayload['scheduled_at'] ?? null;
        $userId     = (int)($postPayload['user_id'] ?? 0);
        $sandbox    = self::isSandboxMode('zernio');
        $warnings   = [];

        // --- Target platforms: explicit list → account-id hints (gateway-
        // shaped ids like 'zern_facebook_123' carry the network name) →
        // the user's connected organic rows as the last resort.
        $platforms = [];
        $addPlatform = static function (string $candidate) use (&$platforms): void {
            $net = self::organicConnectionPlatform($candidate);
            if ($net !== null && !in_array($net, $platforms, true)) {
                $platforms[] = $net;
            }
        };
        foreach ((array)($postPayload['platforms'] ?? []) as $p) {
            $addPlatform((string)$p);
        }
        foreach ((array)($postPayload['social_account_types'] ?? []) as $t) {
            $addPlatform((string)$t);
        }
        if (!$platforms) {
            foreach ((array)($postPayload['account_ids'] ?? []) as $id) {
                $haystack = strtolower((string)$id);
                foreach (['facebook', 'instagram', 'tiktok', 'twitter', 'linkedin', 'pinterest', 'youtube', 'threads', 'reddit', 'bluesky'] as $name) {
                    if (str_contains($haystack, $name)) {
                        $addPlatform($name);
                        break;
                    }
                }
            }
        }
        if (!$platforms) {
            try {
                $sql = "SELECT DISTINCT platform_name FROM connected_accounts
                        WHERE gateway_provider = 'zernio' AND account_type = 'organic_profile'
                          AND status = 'connected'";
                $params = [];
                if ($userId > 0) {
                    $sql .= " AND user_id = ?";
                    $params[] = $userId;
                }
                foreach (db()->fetchAll($sql, $params) as $r) {
                    $addPlatform((string)($r['platform_name'] ?? ''));
                }
            } catch (\Throwable $e) {
                // fall through — the refusal below explains the outcome
            }
        }
        if (!$platforms && !$sandbox) {
            return [
                'success'     => false,
                'status_code' => 422,
                'error'       => 'No organic platform could be derived from the payload or your connected accounts.',
                'data'        => null,
            ];
        }

        // --- Destinations: the caller's stored gateway account ids are
        // honoured 1:1 when they line up with the resolved platforms; the
        // remaining cases resolve the accountId from GET /v2/accounts in
        // live mode. The sandbox skips the lookup (the simulated answer
        // never leaves the request scope and is flagged simulated).
        $destinations = [];
        if ($sandbox) {
            foreach ($platforms as $net) {
                $destinations[] = ['platform' => $net, 'accountId' => ''];
            }
        } else {
            $explicit = [];
            foreach ((array)($postPayload['account_ids'] ?? []) as $aid) {
                $aid = trim((string)$aid);
                if ($aid !== '') {
                    $explicit[] = $aid;
                }
            }
            if ($explicit !== [] && count($explicit) === count($platforms)) {
                foreach ($platforms as $i => $net) {
                    $destinations[] = ['platform' => $net, 'accountId' => $explicit[$i]];
                }
            } else {
            $query = ['status' => 'connected', 'limit' => 100];
            if ($userId > 0) {
                $profileId = self::ensureZernioProfileId($userId, 'organic');
                if ($profileId !== '' && $profileId !== 'sim_profile') {
                    $query['profileId'] = $profileId;
                }
            }
            $remote = self::makeV2Request('accounts', 'GET', [], ['query' => $query]);
            if (empty($remote['success']) || !is_array($remote['data'] ?? null)) {
                $reason = trim((string)($remote['error'] ?? ''));
                return [
                    'success'     => false,
                    'status_code' => (int)($remote['status_code'] ?? 0),
                    'error'       => 'Could not list your connected Zernio accounts — post not dispatched'
                        . ($reason !== '' ? ': ' . $reason : '.'),
                    'data'        => null,
                ];
            }
            $byPlatform = [];
            foreach ((array)($remote['data']['data'] ?? []) as $acc) {
                if (is_array($acc) && !empty($acc['id']) && !empty($acc['platform'])) {
                    $net = (string)$acc['platform'];
                    if (!isset($byPlatform[$net])) {
                        $byPlatform[$net] = (string)$acc['id'];
                    }
                }
            }
            $missing = [];
            foreach ($platforms as $net) {
                if (isset($byPlatform[$net])) {
                    $destinations[] = ['platform' => $net, 'accountId' => $byPlatform[$net]];
                } else {
                    $missing[] = $net;
                }
            }
            if ($missing !== []) {
                $warnings[] = 'No connected Zernio account for: ' . implode(', ', $missing) . ' — those channels were skipped.';
            }
            if ($destinations === []) {
                return [
                    'success'     => false,
                    'status_code' => 422,
                    'error'       => 'None of the selected channels has a connected Zernio account — connect the channel first, then retry.',
                    'data'        => ['warnings' => $warnings],
                ];
            }
            }
        }

        // --- Media: absolute URLs with an image/video type per V2 item.
        $mediaItems = [];
        foreach ($mediaUrls as $mu) {
            $mu = trim((string)$mu);
            if ($mu === '') {
                continue;
            }
            $url = str_starts_with($mu, 'http') ? $mu : (BASE_URL . '/' . ltrim($mu, '/'));
            $path = (string)parse_url($url, PHP_URL_PATH);
            $ext  = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $type = in_array($ext, ['mp4', 'mov', 'webm', 'm4v'], true) ? 'video' : 'image';
            $mediaItems[] = ['type' => $type, 'url' => $url];
        }

        $body = [
            'content'    => $caption,
            'platforms'  => $destinations,
        ];
        if ($mediaItems !== []) {
            $body['mediaItems'] = $mediaItems;
        }
        if ($userId > 0) {
            $profileId = self::ensureZernioProfileId($userId, 'organic');
            if ($profileId !== '' && $profileId !== 'sim_profile') {
                $body['profileId'] = $profileId;
            }
        }
        $ts = $scheduledAt !== null ? (int)(strtotime((string)$scheduledAt) ?: 0) : 0;
        if ($ts > time() + 5) {
            $body['scheduledFor'] = gmdate('Y-m-d\TH:i:s\Z', $ts);
        } else {
            $body['publishNow'] = true;
        }
        if (!empty($postPayload['is_draft'])) {
            $body['isDraft'] = true;
        }
        if (!empty($postPayload['first_comment'])) {
            // V2 has no first-comment field — report it instead of dropping
            // the operator's intent on the floor.
            $warnings[] = 'first_comment is not supported by the Zernio V2 API and was not applied.';
        }

        $result = self::makeV2Request('posts', 'POST', $body);

        // 202 + Location job → follow it (bounded) so the queue worker gets
        // a settled post id instead of a ticket.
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
                $message = $messages !== [] ? implode('; ', $messages) : 'Zernio reported the publish job as failed.';
                return [
                    'success'     => false,
                    'status_code' => 502,
                    'error'       => $message,
                    'data'        => ['error' => $message, 'job' => $job, 'warnings' => $warnings],
                ];
            }
            $merged = array_merge((array)($job['result'] ?? []), is_array($result['data']) ? $result['data'] : []);
            $merged['job'] = $job;
            $result['data'] = $merged;
        }

        // Legacy compatibility: carry the returned post id under 'post_id'.
        if (!empty($result['success']) && is_array($result['data'])) {
            $postData = $result['data'];
            if (empty($postData['post_id'])) {
                $postData['post_id'] = (string)($postData['id'] ?? ($postData['postId'] ?? ''));
            }
            if ($warnings !== []) {
                $postData['warnings'] = $warnings;
            }
            $result['data'] = $postData;
        }

        return $result;
    }

    /**
     * Retrieve post analytics (Zernio V2).
     * GET /v2/metrics/posts?postId=…&granularity=total → cursor rows whose
     * `metrics` object carries the per-post counters (likes, comments,
     * shares, impressions, …); the first row is flattened onto the top-level
     * envelope keys the dashboard reads.
     */
    public static function getOrganicPostAnalytics(string $postId): array
    {
        $res = self::makeV2Request('metrics/posts', 'GET', [], [
            'query' => ['postId' => $postId, 'granularity' => 'total'],
        ]);

        // Simulated answers stay untouched (their simulated flag is the
        // contract callers assert on).
        if (!empty($res['success']) && is_array($res['data']) && empty($res['data']['simulated'])) {
            $d = $res['data'];
            foreach ((array)($d['data'] ?? []) as $row) {
                if (is_array($row) && is_array($row['metrics'] ?? null)) {
                    foreach ($row['metrics'] as $k => $v) {
                        if (!isset($d[$k])) {
                            $d[$k] = is_numeric($v) ? $v + 0 : $v;
                        }
                    }
                    $d['row'] = $row;
                    break;
                }
            }
            $res['data'] = $d;
        }
        return $res;
    }

    /**
     * Delete / cancel a scheduled organic post (Zernio V2).
     * DELETE /v2/posts/{postId} — 200 when deleted, 202 when the platform
     * deletion is staged.
     */
    public static function deleteOrganicPost(string $postId): array
    {
        return self::makeV2Request('posts/' . rawurlencode($postId), 'DELETE');
    }

    /**
     * Update a post that has NOT reached the platforms yet (draft/scheduled).
     * PATCH /v2/posts/{postId} — whitelisted fields only (Zernio rejects
     * unknown fields with INVALID_FIELD_VALUE).
     *
     * $payload keys: content, title, scheduledFor (ISO8601), publishNow (bool).
     */
    public static function updateOrganicPost(string $postId, array $payload): array
    {
        $body = [];
        if (isset($payload['content']) && is_string($payload['content']) && trim($payload['content']) !== '') {
            $body['content'] = trim($payload['content']);
        }
        if (isset($payload['title']) && is_string($payload['title']) && trim($payload['title']) !== '') {
            $body['title'] = trim($payload['title']);
        }
        if (!empty($payload['scheduledFor']) && is_string($payload['scheduledFor'])) {
            $body['scheduledFor'] = $payload['scheduledFor'];
        }
        if (array_key_exists('publishNow', $payload)) {
            $body['publishNow'] = (bool)$payload['publishNow'];
        }
        if ($body === []) {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'Nothing to update on the post.']];
        }
        return self::makeV2Request('posts/' . rawurlencode($postId), 'PATCH', $body);
    }

    /**
     * Retry the failed platform publications of a post.
     * POST /v2/posts/{postId}/retries {platforms} → 202 + job (awaited).
     */
    public static function retryOrganicPost(string $postId, array $platforms = []): array
    {
        $body = [];
        $platforms = array_values(array_filter(array_map(
            static fn ($p): string => strtolower(trim((string)$p)),
            $platforms
        )));
        if ($platforms !== []) {
            $body['platforms'] = $platforms;
        }
        $res = self::makeV2Request('posts/' . rawurlencode($postId) . '/retries', 'POST', $body);
        return self::settleV2PostAction($res, 'retry');
    }

    /**
     * Edit the content of an ALREADY-published post on one platform.
     * POST /v2/posts/{postId}/edits {platform, accountId, content} →
     * 202 + job (awaited). Platforms limit which posts may be edited —
     * a refusal is surfaced honestly, never reported as landed.
     */
    public static function editPublishedOrganicPost(
        string $postId,
        string $platform,
        string $accountId,
        string $content,
        array $platformOptions = []
    ): array {
        $platform  = trim($platform);
        $accountId = trim($accountId);
        $content   = trim($content);
        if ($platform === '' || $accountId === '' || $content === '') {
            return [
                'success'     => false,
                'status_code' => 400,
                'data'        => ['error' => 'Platform, account and the new content are all required to edit a published post.'],
            ];
        }
        $body = ['platform' => $platform, 'accountId' => $accountId, 'content' => $content];
        if ($platformOptions !== []) {
            $body['platformOptions'] = $platformOptions;
        }
        $res = self::makeV2Request('posts/' . rawurlencode($postId) . '/edits', 'POST', $body);
        return self::settleV2PostAction($res, 'edit');
    }

    /**
     * Posts discovered on the connected platforms — publishing history that
     * was NOT created through Adsbooster. GET /v2/external-posts.
     * Callers must label these as externally discovered (never as
     * Adsbooster-created) and must not persist simulated payloads.
     */
    public static function listExternalPosts(array $opts = []): array
    {
        $query = [];
        foreach (['accountId', 'profileId', 'platform', 'fromDate', 'toDate', 'timezone', 'cursor'] as $key) {
            $value = trim((string)($opts[$key] ?? ''));
            if ($value !== '') {
                $query[$key] = $value;
            }
        }
        $query['limit'] = max(1, min(100, (int)($opts['limit'] ?? 25)));
        if (!empty($opts['includeZernioPosts'])) {
            $query['includeZernioPosts'] = 'true';
        }
        if (!empty($opts['allPages'])) {
            // Cursor-follow the full list; the merged rows ride back in the
            // same envelope shape callers already read.
            $pageQuery = $query;
            unset($pageQuery['cursor']);
            $paged = self::fetchAllPages('external-posts', $pageQuery, (int)($opts['maxPages'] ?? 10), (int)$query['limit']);
            if (!$paged['success']) {
                return ['success' => false, 'status_code' => $paged['status_code'], 'data' => ['error' => $paged['error']], 'error' => $paged['error']];
            }
            return [
                'success' => true, 'status_code' => $paged['status_code'],
                'data' => ['data' => $paged['items'], 'simulated' => $paged['simulated']],
            ];
        }
        return self::makeV2Request('external-posts', 'GET', [], ['query' => $query]);
    }

    /**
     * Batched per-post engagement metrics — GET /v2/metrics/posts?postId=…
     * (up to 100 ids, granularity=total). Rows are keyed by `postId` so the
     * caller can join real numbers onto its own rows. Simulated answers keep
     * their simulated flag and are never merged into local data.
     *
     * @param string[] $postIds
     * @return array{success:bool,status_code:int,data:mixed,error?:string}
     */
    public static function getOrganicPostsMetrics(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map(
            static fn ($id): string => trim((string)$id),
            $postIds
        ))));
        if ($ids === []) {
            return ['success' => true, 'status_code' => 200, 'data' => ['rows' => []]];
        }
        return self::makeV2Request('metrics/posts', 'GET', [], [
            'query' => ['postId' => implode(',', array_slice($ids, 0, 100)), 'granularity' => 'total'],
        ]);
    }

    /**
     * Await the 202 job of a post lifecycle action (retry / edit) and merge
     * the settled result into the envelope, mirroring the launch flow.
     */
    private static function settleV2PostAction(array $res, string $action): array
    {
        if (empty($res['success']) || (int)($res['status_code'] ?? 0) !== 202 || !is_array($res['data'] ?? null)) {
            return $res;
        }
        $job = $res['data'];
        $jobId = (string)($job['id'] ?? '');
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
                : "Zernio reported the post {$action} job as failed.";
            return ['success' => false, 'status_code' => 502, 'error' => $message, 'data' => ['error' => $message, 'job' => $job]];
        }
        $merged = array_merge((array)($job['result'] ?? []), is_array($res['data']) ? $res['data'] : []);
        $merged['job'] = $job;
        $res['data'] = $merged;
        return $res;
    }

    // =========================================================================
    // INBOUND WEBHOOK SUBSCRIPTIONS (Zernio → Adsbooster)
    //    V2 /webhooks management + delivery inspection. The RECEIVER lives in
    //    api/v1/zernio-webhook.php (Standard Webhooks signature verification,
    //    dedupe on the event id, processing on the queue worker).
    // =========================================================================

    /** Every webhook endpoint registered on the team. GET /v2/webhooks. */
    public static function listZernioWebhooks(): array
    {
        return self::makeV2Request('webhooks', 'GET');
    }

    /**
     * Create the inbound subscription. POST /v2/webhooks → 201.
     *
     * The answer carries the signing `secret` exactly once (write-only
     * resource; re-readable only via GET /webhooks/{id}/credentials): the
     * caller must persist it through the credential chain immediately and
     * must never log or re-render it.
     *
     * $opts keys: profileIds[], accountIds[] (scoping), customHeaders (map).
     */
    public static function createZernioWebhook(string $name, string $url, array $events, array $opts = []): array
    {
        $name   = trim($name);
        $url    = trim($url);
        $events = array_values(array_unique(array_filter(array_map(
            static fn ($e): string => strtolower(trim((string)$e)),
            $events
        ))));
        if ($name === '' || $events === []) {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A name and at least one event are required.']];
        }
        if (!filter_var($url, FILTER_VALIDATE_URL) || !str_starts_with(strtolower($url), 'https://')) {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'The receiver URL must be a valid https:// address.']];
        }
        $body = ['name' => $name, 'url' => $url, 'events' => $events, 'isActive' => true];
        foreach (['profileIds', 'accountIds'] as $listKey) {
            $list = array_values(array_filter(array_map('strval', (array)($opts[$listKey] ?? []))));
            if ($list !== []) {
                $body[$listKey] = $list;
            }
        }
        if (is_array($opts['customHeaders'] ?? null) && ($opts['customHeaders']) !== []) {
            $body['customHeaders'] = $opts['customHeaders'];
        }
        return self::makeV2Request('webhooks', 'POST', $body, [
            'headers' => ['Idempotency-Key: zernio_webhook_create_' . bin2hex(random_bytes(8))],
        ]);
    }

    /** Delete the inbound subscription. DELETE /v2/webhooks/{id}. */
    public static function deleteZernioWebhook(string $webhookId): array
    {
        $webhookId = trim($webhookId);
        if ($webhookId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A webhook id is required.']];
        }
        return self::makeV2Request('webhooks/' . rawurlencode($webhookId), 'DELETE');
    }

    /**
     * Delivery attempts for one endpoint (each row = one attempt).
     * GET /v2/webhooks/{id}/deliveries — last 24 h by default; pass
     * fromDate to reach further back.
     */
    public static function getZernioWebhookDeliveries(string $webhookId, array $opts = []): array
    {
        $webhookId = trim($webhookId);
        if ($webhookId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A webhook id is required.']];
        }
        $query = ['limit' => max(1, min(100, (int)($opts['limit'] ?? 20)))];
        foreach (['cursor', 'fromDate', 'toDate'] as $key) {
            $value = trim((string)($opts[$key] ?? ''));
            if ($value !== '') {
                $query[$key] = $value;
            }
        }
        return self::makeV2Request('webhooks/' . rawurlencode($webhookId) . '/deliveries', 'GET', [], ['query' => $query]);
    }

    /**
     * Send the webhook.test event to the endpoint.
     * POST /v2/webhooks/{id}/tests → 200 {delivered, errorMessage?}.
     * `delivered: false` with an error message is an HONEST result — the
     * endpoint did not accept the event; never reported as success.
     */
    public static function testZernioWebhook(string $webhookId): array
    {
        $webhookId = trim($webhookId);
        if ($webhookId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A webhook id is required.']];
        }
        return self::makeV2Request('webhooks/' . rawurlencode($webhookId) . '/tests', 'POST', []);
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
     * Verify an organic connection is REAL: GET /v2/accounts must hold a
     * connected account of this network (server-side, provider-truth).
     * OAuth callback query params are never trusted — earlier code
     * fabricated ids like 'bndl_facebook_…' and marked accounts connected
     * that did not exist on the gateway.
     *
     * @param string $platform Adsbooster platform key (or its uppercase
     *        legacy type — 'FACEBOOK' maps like 'facebook').
     * @param int    $userId   Owning Adsbooster user — verified inside the
     *        user's OWN Zernio profile (0 = key-level scope).
     * @return array{success:bool, error?:string, account?:array{id:string,name:string,avatar:string}}
     */
    public static function verifyOrganicAccount(string $platform, int $userId = 0): array
    {
        $network = self::organicConnectionPlatform($platform);
        if ($network === null) {
            return ['success' => false, 'error' => "platform \"{$platform}\" is not a supported organic channel"];
        }

        $query = ['platform' => $network, 'status' => 'connected', 'limit' => 50];
        if ($userId > 0) {
            $profileId = self::ensureZernioProfileId($userId, 'organic');
            if ($profileId !== '' && $profileId !== 'sim_profile') {
                $query['profileId'] = $profileId;
            }
        }

        $res = self::makeV2Request('accounts', 'GET', [], ['query' => $query]);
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
        $candidates = is_array($data) ? ($data['data'] ?? ($data['accounts'] ?? (isset($data['id']) ? [$data] : []))) : [];
        foreach ((array)$candidates as $acc) {
            if (is_array($acc) && !empty($acc['id'])) {
                return [
                    'success' => true,
                    'account' => [
                        'id'     => (string)$acc['id'],
                        'name'   => (string)($acc['displayName'] ?? ($acc['username'] ?? ($acc['name'] ?? ''))),
                        'avatar' => (string)($acc['profilePicture'] ?? ($acc['avatarUrl'] ?? ($acc['avatar'] ?? ''))),
                    ],
                ];
            }
        }
        return ['success' => false, 'error' => 'the gateway returned no usable account for this platform'];
    }

    /**
     * List the connected organic accounts (Zernio social-category accounts)
     * — GET /v2/accounts?category=social&status=connected, one provider call
     * instead of the old per-type team lookups.
     *
     * @return array Legacy envelope; data.accounts carries the flattened
     *         account list (empty in sandbox — simulated rows are never
     *         presented as connected channels).
     */
    public static function getOrganicConnectedAccounts(): array
    {
        $res = self::makeV2Request('accounts', 'GET', [], [
            'query' => ['category' => 'social', 'status' => 'connected', 'limit' => 100],
        ]);
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            return $res;
        }
        if (!empty($res['data']['simulated'])) {
            return [
                'success'     => true,
                'status_code' => 200,
                'data'        => ['accounts' => [], 'simulated' => true],
            ];
        }

        $accounts = [];
        foreach ((array)($res['data']['data'] ?? []) as $acc) {
            if (is_array($acc) && !empty($acc['id'])) {
                $accounts[] = $acc;
            }
        }
        return [
            'success'     => true,
            'status_code' => 200,
            'data'        => ['accounts' => $accounts, 'simulated' => false],
        ];
    }

    // =========================================================================
    // 2. ZERNIO API METHODS (PAID ADVERTISING MANAGEMENT)
    //    Real API: base https://api.zernio.com/v2 (makeV2Request), Bearer key.
    // =========================================================================

    /** Zernio posting-platform alias → V2 `POST /v2/connections` platform segment name. */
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
            'trade_desk', 'tradedesk', 'trade_desk_ads' => 'tradedesk',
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
            'trade_desk', 'tradedesk', 'trade_desk_ads', 'tradedeskads' => 'tradedeskads',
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

    public static function ensureZernioProfileId(int $userId, string $journey): string
    {
        // Profile cache (zernio_profiles, §6): Zernio stays the source of
        // truth — the cache is consulted first only outside sandbox mode,
        // and is written below only from confirmed, non-simulated answers.
        // Journey labels at call sites are free-form ('Google Business',
        // 'account verification', ...); normalize to the two stored ones.
        $cacheJourney = str_starts_with(strtolower($journey), 'ads') ? 'ads' : 'organic';
        $inSandbox = false;
        try {
            $inSandbox = self::isSandboxMode('zernio');
        } catch (\Throwable $e) {
            $inSandbox = false;
        }
        if (!$inSandbox) {
            try {
                $cached = db()->fetchOne(
                    'SELECT profile_id FROM zernio_profiles WHERE user_id = ? AND journey = ?',
                    [$userId, $cacheJourney]
                );
                if (is_array($cached) && !empty($cached['profile_id']) && $cached['profile_id'] !== 'sim_profile') {
                    return (string)$cached['profile_id'];
                }
            } catch (\Throwable $e) {
                // Table absent (pre-migration deploy) — resolve live below.
            }
        }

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
            return $profileId;
        }

        // Cache the confirmed mapping (never a simulated sentinel, handled
        // by the early return above). Best-effort: a cache write failure
        // must not break the caller's gateway flow.
        try {
            $existing = db()->fetchOne(
                'SELECT id FROM zernio_profiles WHERE user_id = ? AND journey = ?',
                [$userId, $cacheJourney]
            );
            if (is_array($existing) && isset($existing['id'])) {
                db()->update('zernio_profiles', ['profile_id' => $profileId], 'id = ?', [(int)$existing['id']]);
            } else {
                db()->insert('zernio_profiles', [
                    'user_id'    => $userId,
                    'journey'    => $cacheJourney,
                    'profile_id' => $profileId,
                ]);
            }
        } catch (\Throwable $e) {
            error_log('[gateway] zernio_profiles cache write failed user=' . $userId . ': ' . $e->getMessage());
        }
        return $profileId;
    }

    /**
     * The destination contract (endpoint kind, V2 `destinations`, fixed
     * `goal`, `destinationType`, labels) lives in modules/ad_destination.php
     * as AdDestination — one source shared by the create-ad page, this
     * gateway and the queue worker. (The former metaDestinationContract()/
     * metaDestinationLabels() pair was consolidated there, 2026-12.)
     */

    /**
     * Pre-submission validation (V2 `POST /v2/ad-accounts/{id}/…/validations`).
     *
     * A 200 answer means every node validated (`validated|skipped|unverified`
     * — none of which is a refusal). A 4xx answer means the platform refused
     * the payload as sent, so the launch must NOT proceed. A 5xx/transport
     * failure is inconclusive — the launch itself will surface its own honest
     * error, so we do not block on it.
     *
     * @return array|null null when validation passed (or was skipped in the
     *     sandbox), otherwise an honest failure envelope.
     */
    private static function validateAdCreation(string $endpoint, array $body): ?array
    {
        if (self::isSandboxMode('zernio')) {
            return null; // the sandbox holds the launch anyway
        }
        $res = self::makeV2Request(rtrim($endpoint, '/') . '/validations', 'POST', $body);
        $code = (int)($res['status_code'] ?? 0);
        if ($code >= 400 && $code < 500) {
            $err = (string)($res['data']['error'] ?? ($res['error'] ?? json_encode($res['data'] ?? [])));
            $message = 'The ad network refused this campaign before submission: ' . mb_substr($err, 0, 400);
            return ['success' => false, 'status_code' => $code, 'error' => $message, 'data' => ['error' => $message, 'validation' => $res['data'] ?? null]];
        }
        return null;
    }

    /**
     * Launch a paid campaign via V2 `POST /v2/ad-accounts/{id}/ads`
     * (or `…/messaging-ads` for messaging CTAs) — HTTP 202 + job, which is
     * awaited so the caller receives a settled campaign id, not a ticket.
     *
     * Documented required fields: accountId (Zernio connection id) and
     * adAccountId (platform ad account, e.g. act_…). For Meta the legacy
     * creative shape additionally requires budgetAmount, headline, body,
     * callToAction, exactly one of imageUrl/video, and linkUrl.
     *
     * $adPayload keys (legacy contract preserved):
     *  - ad_account_id / zernio_account_id: Zernio connection id (accountId)
     *  - platform_ad_account_id: platform ad account (adAccountId); resolved
     *    via GET /v2/ad-accounts when omitted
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
        $cta  = AdDestination::normalizeCta((string)($adPayload['call_to_action'] ?? 'LEARN_MORE'));

        // ── Destination resolution (single contract: modules/ad_destination.php) ──
        // The destination decides what a click opens. Legacy callers that only
        // set the 'whatsapp' platform chip keep working; new campaigns carry
        // destination_type in targeting_spec (AdDestination::specBlock) and the
        // older `destination` key is accepted as an alias.
        $targeting = is_array($adPayload['targeting'] ?? null) ? $adPayload['targeting'] : [];
        $destRaw = trim((string)($adPayload['destination']
            ?? ($targeting['destination'] ?? ($targeting['destination_type'] ?? ''))));
        if ($destRaw === '' && $requestedPlatform === 'whatsapp') {
            $destRaw = 'whatsapp';
        }
        $destType = AdDestination::normalize($destRaw);
        // An explicitly-named destination that maps to nothing is a client
        // error — never silently degrade it to a website campaign.
        if ($destRaw !== '' && $destType === 'website' && strtolower($destRaw) !== 'website') {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'Unknown advertising destination "' . $destRaw . '". Supported: '
                    . implode(', ', array_keys(AdDestination::labels())) . '.'],
            ];
        }
        if ($destType === 'website' && $requestedPlatform === 'whatsapp') {
            $destType = 'whatsapp'; // the WhatsApp network is CTWA by definition
        }
        // Destinations other than website are network-gated: messaging/call
        // (and page destinations) are Meta-only — another network has no
        // WhatsApp/Messenger click-through semantics — while instant lead
        // forms also run on LinkedIn (platform: 'linkedin' on the V2
        // lead-forms endpoint).
        $destNetworks = $destType === 'lead_form'
            ? ['meta', 'whatsapp', 'linkedin', '']
            : ['meta', 'whatsapp', ''];
        if ($destType !== 'website' && !in_array($requestedPlatform, $destNetworks, true)) {
            return [
                'success' => false,
                'status_code' => 400,
                'data' => ['error' => 'The "' . (AdDestination::labels()[$destType] ?? $destType)
                    . '" destination is not available on the ' . ($requestedPlatform ?: 'selected')
                    . ' network — select ' . ($destType === 'lead_form' ? 'Meta or LinkedIn' : 'Meta') . ' to use it.'],
            ];
        }
        $messagingDest = AdDestination::messagingDestination($destType);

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

        // Optional bidding policy + flight window (documented V2 fields on
        // both the ads and messaging-ads creates). Only whitelisted values
        // are forwarded; an invalid strategy is dropped, never guessed.
        $bidStrategy = strtoupper(trim((string)($adPayload['bid_strategy'] ?? '')));
        if (in_array($bidStrategy, self::BID_STRATEGIES, true)) {
            $body['bidStrategy'] = $bidStrategy;
        }
        $bidAmount = (float)($adPayload['bid_amount'] ?? 0);
        if ($bidAmount > 0) {
            $body['bidAmount'] = $bidAmount;
        }
        $roasFloor = (float)($adPayload['roas_average_floor'] ?? 0);
        if ($roasFloor > 0) {
            $body['roasAverageFloor'] = $roasFloor;
        }
        foreach (['start_date' => 'startDate', 'end_date' => 'endDate'] as $inKey => $outKey) {
            $when = trim((string)($adPayload[$inKey] ?? ''));
            if ($when !== '' && (is_numeric($when) || strtotime($when) !== false)) {
                $body[$outKey] = $when;
            }
        }
        $placements = self::normalizePlacements(is_array($adPayload['placements'] ?? null) ? $adPayload['placements'] : []);
        if ($placements !== [] && in_array($requestedPlatform, ['meta', 'whatsapp', 'facebook', 'instagram', ''], true)) {
            $body['placements'] = $placements;
        }

        // Destination-dictated bindings on the ads request: page destinations
        // force goal page_visits + their destinationType; instant forms force
        // lead_generation (the block below adds the form id itself).
        if ($messagingDest === null) {
            $destGoal = AdDestination::goalFor($destType);
            if ($destGoal !== null) {
                $body['goal'] = $destGoal;
            }
            $destPageType = AdDestination::destinationTypeFor($destType);
            if ($destPageType !== null) {
                $body['destinationType'] = $destPageType;
            }
        }

        // Instant lead form: the ad carries the form id created by the
        // worker (zernio_launch_ad) and Meta's lead_generation goal.
        if ($destType === 'lead_form') {
            $leadFormId = trim((string)($targeting['lead_form_id'] ?? ''));
            if ($leadFormId === '' && !self::isSandboxMode('zernio')) {
                return [
                    'success'     => false,
                    'status_code' => 409,
                    'data'        => ['error' => 'The lead form has not been confirmed on Meta yet — the campaign launches as soon as the form exists.'],
                ];
            }
            $body['goal'] = 'lead_generation';
            if ($leadFormId !== '') {
                $body['leadGenFormId'] = $leadFormId;
            }
        }

        // Conversion tracking bindings (pixel / catalog / custom conversion)
        // ride in promotedObject on the V2 ads request. Only documented keys,
        // scalar values — Zernio rejects unknown fields outright.
        if (is_array($targeting['conversion'] ?? null)) {
            $allowedPromoted = [
                'pixelId', 'customEventType', 'customEventStr', 'pageId',
                'applicationId', 'objectStoreUrl', 'customConversionId',
                'productCatalogId', 'productSetId', 'offlineConversionDataSetId',
                'whatsappPhoneNumber',
            ];
            $promoted = [];
            foreach ($targeting['conversion'] as $pKey => $pValue) {
                if (in_array((string)$pKey, $allowedPromoted, true) && is_scalar($pValue) && trim((string)$pValue) !== '') {
                    $promoted[(string)$pKey] = trim((string)$pValue);
                }
            }
            if ($promoted !== []) {
                $body['promotedObject'] = $promoted;
            }
        }
        // accountId self-heal: locally stored connection ids may be stale or
        // placeholder rows (pre-verification). Resolve a REAL connection id
        // from GET /v2/accounts (the provider's own list). Prefer a real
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
        if ($messagingDest !== null) {
            // Conversation and dial ads live on their own operation with an
            // explicit destination list (V2 …/messaging-ads). The CTA and the
            // ad-set destination_type follow the destination — Meta picks
            // WHATSAPP_MESSAGE / MESSAGE_PAGE / INSTAGRAM_MESSAGE / CALL_NOW.
            // Carry the bidding/flight/placement choices onto the
            // messaging-ads request (same documented fields there).
            $carry = array_intersect_key($body, array_flip(['bidStrategy', 'bidAmount', 'roasAverageFloor', 'startDate', 'endDate', 'placements']));
            $body = [
                'name'         => (string)$body['name'],
                'campaignName' => (string)$body['campaignName'],
                'destinations' => [$messagingDest],
                'budgetAmount' => (float)$body['budgetAmount'],
                'budgetType'   => (string)$body['budgetType'],
                'headline'     => (string)$body['headline'],
                'body'         => (string)$body['body'],
            ];
            $body = array_merge($body, $carry);
            if ($messagingDest === 'call') {
                // Call ads: `call` goes alone in destinations, phoneNumber
                // must be E.164, and linkUrl is a REQUIRED real landing page
                // (Meta rejects tel: URIs with subcode 2061006). The
                // campaign objective stays unset so it defaults to
                // OUTCOME_LEADS with PHONE_CALL / QUALITY_CALL on the ad set.
                $phone = (string)preg_replace('/[\s\-().]/', '', (string)($targeting['phone_number'] ?? ''));
                if (!preg_match('/^\+?[1-9][0-9]{6,14}$/', $phone)) {
                    return [
                        'success'     => false,
                        'status_code' => 400,
                        'data'        => ['error' => 'A valid phone number in international format (e.g. +15551234567) is required for call ads.'],
                    ];
                }
                if (!filter_var((string)$body['linkUrl'] ?? '', FILTER_VALIDATE_URL)) {
                    return [
                        'success'     => false,
                        'status_code' => 400,
                        'data'        => ['error' => 'A landing page URL is required alongside the phone number for call ads.'],
                    ];
                }
                $body['phoneNumber'] = $phone;
                $body['linkUrl']     = (string)$body['linkUrl'];
            } else {
                // Conversation ads default to OUTCOME_ENGAGEMENT.
                $body['objective'] = 'OUTCOME_ENGAGEMENT';
            }
            $welcome = trim((string)($targeting['welcome_message'] ?? ''));
            if ($welcome !== '' && $messagingDest !== 'call') {
                $welcome = mb_substr($welcome, 0, 500);
                // text = the Page greeting in the opened chat; prefillText
                // sits in the user's input box ready to send (V2 welcome
                // message contract: text required, prefillText steers the
                // first message).
                $body['welcomeMessage'] = ['text' => $welcome, 'prefillText' => $welcome];
            }
            // V2 has NO wa_message_template_id — the welcome message/prefill
            // mechanism replaces it, so the template id is dropped honestly
            // instead of being faked.
            if ($messagingDest === 'whatsapp') {
                $templateValue = $targeting['wa_message_template_id'] ?? '';
                if (!is_scalar($templateValue)) {
                    return [
                        'success'     => false,
                        'status_code' => 400,
                        'data'        => ['error' => 'The WhatsApp message template ID must be text.'],
                    ];
                }
            }
            if ($isVideo && $mediaUrl !== '') {
                $body['video'] = ['url' => $mediaUrl];
            } elseif ($mediaUrl !== '') {
                $body['imageUrl'] = $mediaUrl;
            } else {
                return [
                    'success'     => false,
                    'status_code' => 400,
                    'data'        => ['error' => 'Messaging and call ads require an uploaded image or video creative.'],
                ];
            }
            if ($targeting !== []) {
                $targetingNorm = self::zernioNormalizeTargeting($targeting, $adAccountId);
                if ($targetingNorm !== []) {
                    $body['targeting'] = $targetingNorm;
                }
            }
            $endpoint = 'ad-accounts/' . rawurlencode($adAccountId) . '/messaging-ads';
        }

        $internalCampaignId = (int)($adPayload['internal_campaign_id'] ?? 0);
        $idempotencyKey = $internalCampaignId > 0
            ? 'adsbooster_campaign_' . $internalCampaignId
            : 'zern_launch_' . bin2hex(random_bytes(12));
        // Documented pre-submission validation (POST …/validations): a 4xx
        // answer means the platform refused this payload — stop before the
        // create call. 5xx/transport is inconclusive and does not block.
        if (($validationFailure = self::validateAdCreation($endpoint, $body)) !== null) {
            return $validationFailure;
        }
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
     * Create a Meta instant lead form (V2 `POST /v2/accounts/{accountId}/lead-forms`).
     *
     * The form is Page-scoped: $accountId is the Zernio connection id (the
     * same id the launch path uses as `accountId`). Prefilled question types
     * (EMAIL / PHONE / FULL_NAME …) carry only `type`; CUSTOM questions need
     * key + label (+ options).
     *
     * @param array  $spec {name, privacy_policy_url, questions: string[]}
     * @param string $platform Form network — 'meta' or 'linkedin' (the V2
     *                 endpoint requires platform to match accountId's network)
     * @return array{success:bool, data:array} data.lead_form_id set on success
     */
    public static function createLeadForm(string $accountId, array $spec, string $idempotencyKey, string $platform = 'meta'): array
    {
        $accountId = trim($accountId);
        $name = trim((string)($spec['name'] ?? ''));
        $privacy = trim((string)($spec['privacy_policy_url'] ?? ''));
        if ($accountId === '' || $name === '' || $privacy === '') {
            return [
                'success'     => false,
                'status_code' => 400,
                'data'        => ['error' => 'Lead form creation needs a connection id, a form name and a privacy policy URL.'],
            ];
        }
        $platform = strtolower(trim($platform)) === 'linkedin' ? 'linkedin' : 'meta';

        $questions = [];
        foreach ((array)($spec['questions'] ?? []) as $qEntry) {
            // Custom questions ride as {label} entries (key derived from the
            // label): the V2 contract for CUSTOM is key + label.
            if (is_array($qEntry)) {
                $label = trim((string)($qEntry['label'] ?? ''));
                if ($label === '') {
                    continue;
                }
                $key = strtolower((string)preg_replace('/[^a-z0-9]+/', '_', strtolower($label)));
                $key = trim($key, '_') ?: 'custom_question';
                $questions[] = ['type' => 'CUSTOM', 'key' => $key, 'label' => mb_substr($label, 0, 120)];
                continue;
            }
            if (!is_scalar($qEntry)) {
                continue;
            }
            $qType = strtoupper(trim((string)$qEntry));
            if (in_array($qType, AdDestination::LEAD_QUESTIONS, true)) {
                $questions[] = ['type' => $qType];
            }
        }
        if ($questions === []) {
            $questions[] = ['type' => 'EMAIL'];
        }

        $body = [
            'platform'        => $platform,
            'name'            => mb_substr($name, 0, 200),
            'privacyPolicyUrl' => $privacy,
            'questions'       => $questions,
        ];

        $result = self::makeV2Request(
            'accounts/' . rawurlencode($accountId) . '/lead-forms',
            'POST',
            $body,
            ['headers' => ['Idempotency-Key: ' . mb_substr($idempotencyKey, 0, 255)]]
        );

        // Normalize the created form id onto data.lead_form_id so the worker
        // persists one stable key regardless of the response envelope.
        if (!empty($result['success']) && is_array($result['data'] ?? null)) {
            $formId = (string)($result['data']['id']
                ?? ($result['data']['formId'] ?? '')
                ?? ($result['data']['leadFormId'] ?? '')
                ?? (($result['data']['form']['id'] ?? '')));
            if ($formId !== '') {
                $result['data']['lead_form_id'] = $formId;
            }
        }
        return $result;
    }

    /**
     * List leads collected by a lead form (V2 `GET /v2/lead-forms/{formId}/leads`).
     * Cursor-paginated: follows `nextCursor` up to a bounded page count.
     *
     * @return array{success:bool, leads:array, simulated:bool}
     */
    public static function listLeadFormLeads(string $formId, int $maxPages = 5): array
    {
        $formId = trim($formId);
        if ($formId === '') {
            return ['success' => false, 'leads' => [], 'simulated' => false];
        }

        $leads = [];
        $cursor = '';
        $simulated = false;
        for ($page = 0; $page < max(1, $maxPages); $page++) {
            $query = $cursor !== '' ? '?cursor=' . rawurlencode($cursor) : '';
            $res = self::makeV2Request('lead-forms/' . rawurlencode($formId) . '/leads' . $query, 'GET');
            if (empty($res['success'])) {
                return ['success' => false, 'leads' => $leads, 'simulated' => false];
            }
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];
            if (!empty($data['simulated'])) {
                $simulated = true;
            }
            $items = (array)($data['items'] ?? ($data['leads'] ?? ($data['data'] ?? [])));
            foreach ($items as $item) {
                if (is_array($item)) {
                    $leads[] = $item;
                }
            }
            $next = (string)($data['nextCursor'] ?? ($data['next_cursor'] ?? ''));
            $hasMore = (bool)($data['hasMore'] ?? ($data['has_more'] ?? false));
            if ($next === '' || !$hasMore) {
                break;
            }
            $cursor = $next;
        }
        return ['success' => true, 'leads' => $leads, 'simulated' => $simulated];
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

    /** Documented V2 bid strategies (PATCH /v2/campaigns/{id} + ad create). */
    public const BID_STRATEGIES = ['LOWEST_COST_WITHOUT_CAP', 'LOWEST_COST_WITH_BID_CAP', 'COST_CAP', 'LOWEST_COST_WITH_MIN_ROAS'];

    /**
     * Patch a live campaign's name / bidding (PATCH /v2/campaigns/{id}).
     * Only whitelisted fields are forwarded; anything else is dropped
     * rather than guessed at. Worker-only (job zernio_update_campaign) —
     * budget changes keep their own priced path (setCampaignBudget).
     *
     * @param array{name?:string,bid_strategy?:string,bid_amount?:float,roas_average_floor?:float} $fields
     */
    public static function updateCampaign(string $zernioCampaignId, array $fields): array
    {
        $zernioCampaignId = trim($zernioCampaignId);
        if ($zernioCampaignId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A Zernio campaign id is required.']];
        }
        $body = [];
        $name = trim((string)($fields['name'] ?? ''));
        if ($name !== '') {
            $body['name'] = mb_substr($name, 0, 255);
        }
        $strategy = strtoupper(trim((string)($fields['bid_strategy'] ?? '')));
        if ($strategy !== '' && in_array($strategy, self::BID_STRATEGIES, true)) {
            $body['bidStrategy'] = $strategy;
        }
        $bid = (float)($fields['bid_amount'] ?? 0);
        if ($bid > 0) {
            $body['bidAmount'] = $bid;
        }
        $roasFloor = (float)($fields['roas_average_floor'] ?? 0);
        if ($roasFloor > 0) {
            $body['roasAverageFloor'] = $roasFloor;
        }
        if ($body === []) {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'No updatable campaign fields were provided.']];
        }
        return self::makeV2Request('campaigns/' . rawurlencode($zernioCampaignId), 'PATCH', $body);
    }

    /**
     * Patch a live campaign's targeting (PATCH /v2/campaigns/{id}/targeting).
     * Only structured values the endpoint documents are forwarded — country
     * codes, devices, languages, audience include/exclude ids. Free-text
     * locations from the legacy form are NOT guessed into codes.
     *
     * @param array{country_codes?:string[],devices?:string[],languages?:string[],audience_include?:string[],audience_exclude?:string[]} $targeting
     */
    public static function patchCampaignTargeting(string $zernioCampaignId, array $targeting): array
    {
        $zernioCampaignId = trim($zernioCampaignId);
        if ($zernioCampaignId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A Zernio campaign id is required.']];
        }
        $body = [];
        $codes = array_values(array_filter(array_map(
            static fn ($c): string => strtoupper(trim((string)$c)),
            (array)($targeting['country_codes'] ?? [])
        ), static fn (string $c): bool => (bool)preg_match('/^[A-Z]{2}$/', $c)));
        if ($codes !== []) {
            $body['locations'] = ['countries' => $codes];
        }
        $devices = array_values(array_intersect(
            array_map(static fn ($d): string => strtoupper(trim((string)$d)), (array)($targeting['devices'] ?? [])),
            ['MOBILE', 'DESKTOP', 'TABLET', 'CONNECTED_TV']
        ));
        if ($devices !== []) {
            $body['devices'] = $devices;
        }
        $languages = array_values(array_filter(array_map(
            static fn ($l): string => trim((string)$l),
            (array)($targeting['languages'] ?? [])
        )));
        if ($languages !== []) {
            $body['languages'] = $languages;
        }
        foreach (['audience_include' => 'audienceInclude', 'audience_exclude' => 'audienceExclude'] as $in => $out) {
            $ids = array_values(array_filter(array_map(
                static fn ($i): string => trim((string)$i),
                (array)($targeting[$in] ?? [])
            )));
            if ($ids !== []) {
                $body[$out] = $ids;
            }
        }
        if ($body === []) {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'No structured targeting fields to patch.']];
        }
        return self::makeV2Request('campaigns/' . rawurlencode($zernioCampaignId) . '/targeting', 'PATCH', $body);
    }

    // =========================================================================
    // WHATSAPP BUSINESS CHANNEL (Zernio V2 /channels/whatsapp/{accountId}/* →
    // templates, business profile, flows). Connection/registration itself
    // still happens through the Zernio account connect flow; these are the
    // management reads/writes on an already-connected channel. Worker-only
    // for writes.
    // =========================================================================

    public static function listWhatsAppTemplates(string $accountId): array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A connected WhatsApp channel account id is required.']];
        }
        return self::makeV2Request('channels/whatsapp/' . rawurlencode($accountId) . '/templates', 'GET');
    }

    /**
     * Create a WhatsApp message template. $spec: name (snake_case),
     * category AUTHENTICATION|MARKETING|UTILITY, language (e.g. en_US),
     * body_text (the template body; {{1}}-style params allowed when
     * examples are supplied via parameterFormat).
     *
     * @param array{name?:string,category?:string,language?:string,body_text?:string} $spec
     */
    public static function createWhatsAppTemplate(string $accountId, array $spec): array
    {
        $accountId = trim($accountId);
        $name = trim((string)($spec['name'] ?? ''));
        $category = strtoupper(trim((string)($spec['category'] ?? '')));
        $language = trim((string)($spec['language'] ?? 'en_US'));
        $bodyText = trim((string)($spec['body_text'] ?? ''));
        if ($accountId === '' || !preg_match('/^[a-z0-9_]+$/', $name)
            || !in_array($category, ['AUTHENTICATION', 'MARKETING', 'UTILITY'], true)
            || $bodyText === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'Template creation needs a channel id, a snake_case name, a category (AUTHENTICATION|MARKETING|UTILITY) and body text.']];
        }
        return self::makeV2Request('channels/whatsapp/' . rawurlencode($accountId) . '/templates', 'POST', [
            'name' => $name,
            'category' => $category,
            'language' => $language,
            'components' => [['type' => 'body', 'text' => $bodyText]],
        ]);
    }

    public static function getWhatsAppBusinessProfile(string $accountId): array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A connected WhatsApp channel account id is required.']];
        }
        return self::makeV2Request('channels/whatsapp/' . rawurlencode($accountId) . '/business-profile', 'GET');
    }

    public static function listWhatsAppFlows(string $accountId): array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return ['success' => false, 'status_code' => 400, 'data' => ['error' => 'A connected WhatsApp channel account id is required.']];
        }
        return self::makeV2Request('channels/whatsapp/' . rawurlencode($accountId) . '/flows', 'GET');
    }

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
    /**
     * Whitelist-normalize a Meta placements block against the documented
     * V2 enums (pure, unit tested). Unknown keys/values are dropped;
     * an empty result means "automatic placements" (field omitted).
     *
     * @param array<string,mixed> $raw
     * @return array<string,string[]>
     */
    public static function normalizePlacements(array $raw): array
    {
        $allowed = [
            'publisherPlatforms'      => ['facebook', 'instagram', 'threads', 'messenger', 'audience_network', 'whatsapp'],
            'facebookPositions'       => ['feed', 'right_hand_column', 'marketplace', 'story', 'search', 'instream_video', 'facebook_reels', 'facebook_reels_overlay', 'profile_feed', 'notification'],
            'instagramPositions'      => ['stream', 'story', 'explore', 'explore_home', 'reels', 'profile_feed', 'ig_search', 'profile_reels'],
            'messengerPositions'      => ['messenger_home', 'sponsored_messages', 'story'],
            'audienceNetworkPositions' => ['classic', 'rewarded_video'],
            'threadsPositions'        => ['threads_stream'],
            'whatsappPositions'       => ['status'],
            'devicePlatforms'         => ['mobile', 'desktop'],
        ];
        $out = [];
        foreach ($allowed as $key => $enum) {
            $values = array_values(array_intersect(
                array_map(static fn ($v): string => strtolower(trim((string)$v)), (array)($raw[$key] ?? [])),
                $enum
            ));
            if ($values !== []) {
                $out[$key] = $values;
            }
        }
        return $out;
    }

    public static function zernioNormalizeTargeting(array $raw, string $adAccountId): array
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
        if (self::isForceSandbox() || self::isPlaceholderKey($apiKey)) {
            return self::simulateV2Response('tracking/conversions', 'POST', [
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
     * Public accessor for the owner's Zernio profile id (the per-user
     * workspace every V2 call resolves against). Journey 'organic' for
     * publishing/tracking, 'ads' for ad-account work. Returns the sandbox
     * sentinel 'sim_profile' while the configured key is a placeholder —
     * callers must treat that as simulated, never as a real workspace.
     */
    public static function userZernioProfileId(int $userId, string $journey = 'organic'): string
    {
        if ($userId <= 0) {
            return '';
        }
        return self::ensureZernioProfileId($userId, $journey);
    }

    /**
     * Build ONE event object for POST /v2/tracking/events (pure, unit
     * tested). Contract per docs.zernio.com/products/conversions-api/send:
     * eventName + eventTime (unix SECONDS) + eventId + user are required;
     * click ids live in user.clickIds; the WhatsApp click id (ctwa_clid)
     * rides there too, and business_messaging events carry messaging.
     *
     * @param array{
     *   event_name?:string, event_time?:int|float, event_id?:string,
     *   user?:array, click_ids?:array, visitor_id?:string,
     *   value?:int|float, currency?:string, source_url?:string,
     *   action_source?:string, messaging?:array, campaign?:array,
     *   items?:array
     * } $p
     */
    public static function buildTrackingEvent(array $p): array
    {
        $eventTime = (float)($p['event_time'] ?? time());
        // A millisecond timestamp is the classic mistake; Zernio refuses it
        // per destination with INVALID_EVENT_TIME — normalise here.
        if ($eventTime > 1e12) {
            $eventTime = $eventTime / 1000;
        }

        $event = [
            'eventName' => mb_substr(trim((string)($p['event_name'] ?? 'PageView')), 0, 256) ?: 'PageView',
            'eventTime' => (int)floor($eventTime),
            'eventId'   => mb_substr(trim((string)($p['event_id'] ?? '')), 0, 256),
            'user'      => [],
        ];

        $user = is_array($p['user'] ?? null) ? $p['user'] : [];
        foreach ([
            'email', 'phone', 'firstName', 'lastName', 'externalId',
            'ipAddress', 'userAgent', 'country', 'city', 'state', 'zip',
            'visitorId', 'leadId', 'orderId',
        ] as $field) {
            if (isset($user[$field]) && is_scalar($user[$field]) && (string)$user[$field] !== '') {
                $event['user'][$field] = (string)$user[$field];
            }
        }
        // Top-level visitor_id (the tag's first-party id) joins backend
        // events to the site visits that carried the ad click ids.
        if (empty($event['user']['visitorId']) && isset($p['visitor_id']) && trim((string)$p['visitor_id']) !== '') {
            $event['user']['visitorId'] = mb_substr(trim((string)$p['visitor_id']), 0, 64);
        }

        // Click ids: fbclid/gclid/ttclid/… and ctwa_clid, keyed by the
        // platform's own click-id name (propertyNames max 32 chars).
        $clickIds = [];
        foreach ([$p['click_ids'] ?? [], $user['clickIds'] ?? []] as $source) {
            if (!is_array($source)) {
                continue;
            }
            foreach ($source as $key => $value) {
                $key = mb_substr(trim((string)$key), 0, 32);
                if ($key === '' || !is_scalar($value)) {
                    continue;
                }
                $value = trim((string)$value);
                if ($value !== '') {
                    $clickIds[$key] = mb_substr($value, 0, 256);
                }
            }
        }
        if ($clickIds !== []) {
            $event['user']['clickIds'] = $clickIds;
        }

        $event['user'] = array_filter(
            $event['user'],
            static fn ($v): bool => $v !== null && $v !== ''
        );

        foreach (['value', 'currency', 'sourceUrl', 'actionSource', 'items'] as $field) {
            $map = ['value' => 'value', 'currency' => 'currency', 'sourceUrl' => 'source_url', 'actionSource' => 'action_source', 'items' => 'items'];
            $source = $map[$field];
            if (isset($p[$source]) && $p[$source] !== '' && $p[$source] !== null) {
                $event[$field] = $p[$source];
            }
        }
        if (isset($event['value'])) {
            $event['value'] = (float)$event['value'];
        }
        if (isset($event['currency'])) {
            $event['currency'] = strtoupper(trim((string)$event['currency']));
        }
        if (isset($event['sourceUrl'])) {
            $event['sourceUrl'] = (string)$event['sourceUrl'];
        }
        if (isset($event['actionSource'])) {
            // Documented enum: web|app|offline|crm|phone_call|system_generated|business_messaging.
            $allowed = ['web', 'app', 'offline', 'crm', 'phone_call', 'system_generated', 'business_messaging'];
            $event['actionSource'] = in_array($event['actionSource'], $allowed, true) ? $event['actionSource'] : 'web';
        }
        if (!empty($event['items']) && is_array($event['items'])) {
            $event['items'] = array_values(array_filter($event['items'], 'is_array'));
            if ($event['items'] === []) {
                unset($event['items']);
            }
        } else {
            unset($event['items']);
        }

        if (!empty($p['messaging']) && is_array($p['messaging'])) {
            // Meta business_messaging events: channel is mandatory or the
            // request is refused with 400 (docs: send page + ctwa ids here).
            $messaging = array_intersect_key(
                $p['messaging'],
                array_flip(['channel', 'wabaId', 'pageId', 'pageScopedUserId', 'instagramScopedUserId', 'instagramBusinessAccountId', 'ctwaClid', 'conversationId'])
            );
            if (!empty($messaging['channel'])) {
                $event['messaging'] = $messaging;
                $event['actionSource'] = 'business_messaging';
            }
        }

        if (!empty($p['campaign']) && is_array($p['campaign'])) {
            $campaign = array_intersect_key($p['campaign'], array_flip(['id', 'name']));
            if ($campaign !== []) {
                $event['campaign'] = $campaign;
            }
        }

        if ($event['eventId'] === '') {
            $event['eventId'] = 'evt_' . bin2hex(random_bytes(12));
        }

        return $event;
    }

    /**
     * Deliver conversions the documented V2 way: POST /v2/tracking/events
     * with the owner's profileId. Zernio hashes the identifiers, dedupes on
     * eventId and fans the event out to the profile's forwarding rules
     * (Meta, TikTok, Google Ads, LinkedIn … — whichever ad accounts the
     * profile routes website events to). The request needs an
     * Idempotency-Key so a retry never double-counts a conversion.
     *
     * @param array{
     *   profile_id?:string, events?:array<array>, event?:array,
     *   destinations?:array<string>, consent?:array, test_code?:string,
     *   mode?:string
     * } $payload
     */
    public static function sendTrackingEvent(array $payload): array
    {
        $profileId = trim((string)($payload['profile_id'] ?? ''));
        if ($profileId === '') {
            return [
                'success'     => false,
                'status_code' => 400,
                'error'       => 'A Zernio profileId is required to send conversion events (the profile owns the forwarding rules).',
                'data'        => ['error' => 'A Zernio profileId is required to send conversion events (the profile owns the forwarding rules).'],
            ];
        }

        $events = is_array($payload['events'] ?? null) ? $payload['events'] : [];
        if ($events === [] && is_array($payload['event'] ?? null)) {
            $events = [self::buildTrackingEvent($payload['event'])];
        }
        $events = array_values(array_filter($events, 'is_array'));
        if ($events === []) {
            return [
                'success'     => false,
                'status_code' => 400,
                'error'       => 'At least one conversion event is required.',
                'data'        => ['error' => 'At least one conversion event is required.'],
            ];
        }

        $body = ['profileId' => $profileId, 'events' => $events];
        foreach (['destinations', 'consent'] as $key) {
            if (!empty($payload[$key]) && is_array($payload[$key])) {
                $body[$key] = $payload[$key];
            }
        }
        if (!empty($payload['test_code'])) {
            $body['testCode'] = (string)$payload['test_code'];
        }
        if (!empty($payload['mode'])) {
            $body['mode'] = (string)$payload['mode'];
        }

        // Idempotency-Key = the event id plus its time (documented recipe):
        // a retry with the same key and body is not sent twice.
        $first = $events[0];
        $idempotencyKey = mb_substr(
            (string)($first['eventId'] ?? 'evt') . '-' . (string)($first['eventTime'] ?? time()),
            0, 255
        );

        return self::makeV2Request('tracking/events', 'POST', $body, [
            'headers' => ['Idempotency-Key: ' . $idempotencyKey],
        ]);
    }

    /**
     * Ad accounts whose conversions the profile can receive
     * (GET /v2/tracking/ad-accounts?profileId=…): login id, network id,
     * the destinations already available and any rules that exist.
     */
    public static function listTrackingAdAccounts(string $profileId): array
    {
        $profileId = trim($profileId);
        if ($profileId === '') {
            return ['success' => false, 'status_code' => 400, 'error' => 'A profileId is required.', 'data' => null];
        }
        // Documented params ONLY (profileId required, scope optional): the
        // live API rejects unknown fields with 400 — a stray 'limit' here
        // broke this call against the real API while sandbox tests passed
        // (found by live verification, 2026-12-30).
        return self::makeV2Request('tracking/ad-accounts', 'GET', [], ['query' => ['profileId' => $profileId]]);
    }

    /**
     * Existing conversion destinations (pixels, datasets, conversion
     * actions) for one login: GET /v2/tracking/destinations?accountId=…
     */
    public static function listTrackingDestinations(array $query = []): array
    {
        return self::makeV2Request('tracking/destinations', 'GET', [], ['query' => $query + ['limit' => 50]]);
    }

    /**
     * Create the destination a conversion lands in (Meta dataset / Google
     * conversion action / LinkedIn rule) when the account has none:
     * POST /v2/tracking/destinations. Confirmed ids only are persisted by
     * the caller — simulated answers are never stored as real.
     */
    public static function createTrackingDestination(array $payload): array
    {
        $body = array_intersect_key($payload, array_flip([
            'accountId', 'adAccountId', 'connectionId', 'name', 'type',
            'attributionType', 'valueType', 'countingType', 'primaryForGoal', 'value',
        ]));
        if (empty($body['accountId']) && empty($body['adAccountId'])) {
            return [
                'success'     => false,
                'status_code' => 400,
                'error'       => 'A destination needs either the login accountId or the adAccountId.',
                'data'        => ['error' => 'A destination needs either the login accountId or the adAccountId.'],
            ];
        }
        return self::makeV2Request('tracking/destinations', 'POST', $body, [
            'headers' => ['Idempotency-Key: dest-' . bin2hex(random_bytes(12))],
        ]);
    }

    /**
     * Route the profile's website events into one ad account's destination:
     * POST /v2/tracking/forwarding-rules {profileId, accountId,
     * destinationId, sources:['web']} — the documented no-code path the
     * dashboard's "Turn on" performs.
     */
    public static function createForwardingRule(array $payload): array
    {
        $body = array_intersect_key($payload, array_flip([
            'profileId', 'accountId', 'destinationId', 'eventNames',
            'sources', 'eventNameMap', 'valueOverride', 'valueCondition',
            'eventValues', 'agentPolicy', 'agentEventName', 'excludedUserFields',
        ]));
        foreach (['profileId', 'accountId', 'destinationId'] as $required) {
            if (empty($body[$required])) {
                return [
                    'success'     => false,
                    'status_code' => 400,
                    'error'       => "A forwarding rule needs {$required}.",
                    'data'        => ['error' => "A forwarding rule needs {$required}."],
                ];
            }
        }
        if (empty($body['sources'])) {
            $body['sources'] = ['web'];
        }
        return self::makeV2Request('tracking/forwarding-rules', 'POST', $body, [
            'headers' => ['Idempotency-Key: rule-' . bin2hex(random_bytes(12))],
        ]);
    }

    /**
     * List the locations a connected Google Business account manages
     * (GET /v2/accounts/{accountId}/destinations): id, name, isDefault,
     * isVerified, address, category, websiteUrl, placeId — and with
     * include=rating, averageRating and totalReviewCount. READ-ONLY.
     */
    public static function listAccountDestinations(string $accountId, array $query = []): array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return ['success' => false, 'status_code' => 400, 'error' => 'An account id is required.', 'data' => null];
        }
        return self::makeV2Request('accounts/' . rawurlencode($accountId) . '/destinations', 'GET', [], [
            'query' => $query + ['limit' => 100],
        ]);
    }

    /**
     * Read a Google Business location's stored copy (GET
     * /v2/accounts/{accountId}/locations/{locationId}: hours, description,
     * phone, website, categories) with the time of the last read. READ-ONLY.
     */
    public static function getGoogleBusinessLocation(string $accountId, string $locationId): array
    {
        $accountId = trim($accountId);
        $locationId = trim($locationId);
        if ($accountId === '' || $locationId === '') {
            return ['success' => false, 'status_code' => 400, 'error' => 'An account id and location id are required.', 'data' => null];
        }
        return self::makeV2Request(
            'accounts/' . rawurlencode($accountId) . '/locations/' . rawurlencode($locationId),
            'GET'
        );
    }

    /**
     * List reviews (GET /v2/reviews) for one connected account — genuine
     * platform reviews for Google Business (platform=googlebusiness),
     * Facebook and the App Store. READ-ONLY.
     *
     * @param array{
     *   account_id?:string, platform?:string, locations?:string,
     *   sort?:string, limit?:int, cursor?:string, updated_since?:string,
     *   min_rating?:int, has_reply?:bool
     * } $filters
     */
    public static function listReviews(array $filters = []): array
    {
        $query = [];
        foreach ([
            'account_id'    => 'accountId',
            'platform'      => 'platform',
            'locations'     => 'locations',
            'sort'          => 'sort',
            'cursor'        => 'cursor',
            'updated_since' => 'updatedSince',
        ] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        if (isset($filters['min_rating']) && (int)$filters['min_rating'] > 0) {
            $query['minRating'] = (int)$filters['min_rating'];
        }
        if (isset($filters['has_reply'])) {
            $query['hasReply'] = $filters['has_reply'] ? 'true' : 'false';
        }
        if (!isset($query['platform']) && isset($query['accountId'])) {
            // Default the platform when an account is scoped: Google Business
            // reviews are the Adsbooster use case.
            $query['platform'] = 'googlebusiness';
        }
        return self::makeV2Request('reviews', 'GET', [], ['query' => $query]);
    }

    // ------------------------------------------------------------------
    // Unified inbox (§7F) — documented V2 surfaces (docs.zernio.com/v2):
    //   GET  /v2/conversations (profileId/accountId/platform/status/unread)
    //   GET  /v2/conversations/{conversationId}/messages
    //   GET  /v2/comments?accountId=&postId=|adId=
    //   POST /v2/comments/{commentId}/private-replies  (comment-to-DM)
    //   POST /v2/messages                              (DM send, worker-only)
    // Reads may run in-request (no mutation); sends are worker-only jobs.
    // ------------------------------------------------------------------

    /** List inbox conversations, newest message first. READ-ONLY. */
    public static function listInboxConversations(array $filters = []): array
    {
        $query = [];
        foreach ([
            'profile_id' => 'profileId',
            'account_id' => 'accountId',
            'platform'   => 'platform',
            'status'     => 'status',
            'cursor'     => 'cursor',
        ] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        if (isset($filters['unread'])) {
            $query['unread'] = $filters['unread'] ? 'true' : 'false';
        }
        if (!empty($filters['tags']) && is_array($filters['tags'])) {
            $query['tags'] = implode(',', array_slice(array_map('strval', $filters['tags']), 0, 20));
        }
        return self::makeV2Request('conversations', 'GET', [], ['query' => $query]);
    }

    /** Documented boost goals (docs.zernio.com/v2 ads boosts; network-specific subsets may refuse some values — the gateway answer is surfaced by the worker, never guessed around). */
    public const BOOST_GOALS = ['engagement', 'traffic', 'awareness', 'conversions', 'video_views', 'lead_generation'];

    /**
     * Boost an existing post as an ad (POST /v2/ad-accounts/{id}/boosts,
     * documented; 202 + job). MUTATING — worker-only (job
     * zernio_boost_post). Required by the endpoint: name, goal, and a
     * budget {amount, type daily|lifetime} unless joining an existing ad
     * set; the post is referenced by postId (Zernio post id) or
     * platformPostId. Amounts are read in the AD ACCOUNT's currency
     * (Meta takes it from Meta) — callers must not assume USD/NGN.
     * Idempotency-Key is required by the endpoint (kept 24h per credential).
     *
     * @param array{post_id?:string, platform_post_id?:string, name?:string, goal?:string, budget_amount?:float, budget_type?:string, link_url?:string, destination_type?:string, idempotency_key?:string} $spec
     */
    public static function createBoost(string $adAccountId, array $spec): array
    {
        $adAccountId = trim($adAccountId);
        $goal = trim((string)($spec['goal'] ?? ''));
        $amount = (float)($spec['budget_amount'] ?? 0);
        $budgetType = trim((string)($spec['budget_type'] ?? 'daily'));
        if ($adAccountId === '' || $goal === '' || $amount <= 0 || !in_array($budgetType, ['daily', 'lifetime'], true)) {
            return [
                'success'     => false,
                'status_code' => 400,
                'data'        => ['error' => 'Boost needs an ad account id, a goal, and a positive budget amount with type daily|lifetime.'],
            ];
        }
        $body = [
            'name'   => mb_substr(trim((string)($spec['name'] ?? 'Boosted post')), 0, 255),
            'goal'   => $goal,
            'budget' => ['amount' => $amount, 'type' => $budgetType],
        ];
        if (!empty($spec['post_id'])) {
            $body['postId'] = trim((string)$spec['post_id']);
        }
        if (!empty($spec['platform_post_id'])) {
            $body['platformPostId'] = trim((string)$spec['platform_post_id']);
        }
        if (!empty($spec['link_url'])) {
            $body['linkUrl'] = trim((string)$spec['link_url']);
        }
        if (!empty($spec['destination_type'])) {
            $body['destinationType'] = trim((string)$spec['destination_type']);
        }
        $key = trim((string)($spec['idempotency_key'] ?? ''));
        if ($key === '') {
            $key = 'boost-' . substr(hash('sha256', $adAccountId . '|' . json_encode($body)), 0, 48);
        }

        // Pre-flight: documented POST …/boosts/validations (spec-verified);
        // a 4xx refusal returns before any spend is created.
        $endpoint = 'ad-accounts/' . rawurlencode($adAccountId) . '/boosts';
        if (($validationFailure = self::validateAdCreation($endpoint, $body)) !== null) {
            return $validationFailure;
        }

        $result = self::makeV2Request($endpoint, 'POST', $body, [
            'headers' => ['Idempotency-Key: ' . mb_substr($key, 0, 255)],
        ]);

        // 202 + job: follow it bounded, mirroring ad creation.
        if (!empty($result['success']) && (int)($result['status_code'] ?? 0) === 202 && is_array($result['data'] ?? null)) {
            $job = $result['data'];
            $jobId = (string)($job['id'] ?? '');
            if ($jobId === '' && !empty($result['location'])) {
                $jobId = basename((string)$result['location']);
            }
            $simulated = !empty($job['simulated']);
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
                return [
                    'success'     => false,
                    'status_code' => 502,
                    'data'        => ['error' => $messages !== [] ? implode('; ', $messages) : 'Zernio reported the boost job as failed.'],
                ];
            }
            $data = is_array($job['result'] ?? null) && $job['result'] !== [] ? $job['result'] : $job;
            if ($simulated && is_array($data)) {
                $data['simulated'] = true;
            }
            return ['success' => true, 'status_code' => 202, 'data' => $data];
        }
        return $result;
    }

    // ------------------------------------------------------------------
    // Creator campaigns (documented V2: /v2/creator-campaigns, OpenAPI
    // spec verified 2026-12-31). Reads are in-request safe; creation is a
    // worker-only job (zernio_create_creator_campaign). Payout settlement
    // stays `none`/`external` in our UI — `treasury` (Zernio pays by card,
    // needs a saved payout card) is deliberately not offered.
    // ------------------------------------------------------------------

    /** List creator campaigns. READ-ONLY. */
    public static function listCreatorCampaigns(array $filters = []): array
    {
        $query = [];
        foreach (['profile_id' => 'profileId', 'status' => 'status', 'search' => 'search', 'cursor' => 'cursor', 'include' => 'include'] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        return self::makeV2Request('creator-campaigns', 'GET', [], ['query' => $query]);
    }

    // ------------------------------------------------------------------
    // Managed ad accounts by Zernio (documented V2: /v2/ads/managed-*)
    // Zernio opens the ad account on the network and pays it from the
    // customer's Zernio balance (0% fee on ad spend per
    // zernio.com/ad-accounts-by-zernio). Reads here; opening an account
    // is a worker-only job (zernio_create_managed_onboarding).
    // ------------------------------------------------------------------

    /** List managed ad accounts. READ-ONLY. */
    public static function listManagedAdAccounts(array $filters = []): array
    {
        $query = [];
        foreach (['profile_id' => 'profileId', 'platform' => 'platform', 'cursor' => 'cursor'] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        return self::makeV2Request('ads/managed-ad-accounts', 'GET', [], ['query' => $query]);
    }

    /** One managed ad account. READ-ONLY. */
    public static function getManagedAdAccount(string $managedAdAccountId): array
    {
        return self::makeV2Request('ads/managed-ad-accounts/' . rawurlencode(trim($managedAdAccountId)), 'GET');
    }

    /** Managed-ads capability limits (unavailable categories/countries etc.). READ-ONLY. */
    public static function getManagedCapabilities(): array
    {
        return self::makeV2Request('ads/managed-capabilities', 'GET');
    }

    /** Managed budget/balance state (documented filters). READ-ONLY. */
    public static function getManagedBudget(array $filters = []): array
    {
        $query = [];
        foreach (['enrollment_id' => 'enrollmentId', 'account_id' => 'accountId', 'profile_id' => 'profileId', 'status' => 'status', 'cursor' => 'cursor'] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        return self::makeV2Request('ads/managed-budget', 'GET', [], ['query' => $query]);
    }

    /**
     * Pure onboarding body builder (spec fields only). Required by the
     * endpoint: legalName, website, profileId, platform, timeZone.
     * Optional fields pass through only when non-empty.
     *
     * @throws \InvalidArgumentException on missing/invalid required fields
     */
    public static function buildManagedOnboardingBody(array $in, string $profileId): array
    {
        $legalName = trim((string)($in['legal_name'] ?? ''));
        $website = trim((string)($in['website'] ?? ''));
        $platform = trim((string)($in['platform'] ?? ''));
        $timeZone = trim((string)($in['time_zone'] ?? 'Africa/Lagos')) ?: 'Africa/Lagos';
        if (trim($profileId) === '' || $legalName === '' || $website === '') {
            throw new \InvalidArgumentException('Managed onboarding needs profileId, legalName and website.');
        }
        if (!in_array($platform, ['metaads', 'googleads', 'microsoftads', 'linkedinads', 'pinterestads', 'snapchatads', 'tiktokads'], true)) {
            throw new \InvalidArgumentException('Managed onboarding platform must be one of the documented ad-account platforms.');
        }
        $body = [
            'profileId' => trim($profileId),
            'legalName' => $legalName,
            'website' => $website,
            'platform' => $platform,
            'timeZone' => $timeZone,
        ];
        $entityType = trim((string)($in['entity_type'] ?? ''));
        if (in_array($entityType, ['business', 'individual'], true)) {
            $body['entityType'] = $entityType;
        }
        foreach ([
            'industry' => 'industry', 'country' => 'country', 'currency' => 'currency',
            'contact_name' => 'contactName', 'contact_email' => 'contactEmail', 'contact_phone' => 'contactPhone',
            'registered_address' => 'registeredAddress', 'name' => 'name', 'alert_email' => 'alertEmail',
            'vat_id' => 'vatId', 'company_number' => 'companyNumber', 'brand_name' => 'brandName',
        ] as $key => $param) {
            $v = trim((string)($in[$key] ?? ''));
            if ($v !== '') {
                $body[$param] = $v;
            }
        }
        if (isset($in['accept_fee'])) {
            $body['acceptFee'] = (bool)$in['accept_fee'];
        }
        return $body;
    }

    /**
     * Open a managed ad account onboarding (POST /v2/ads/managed-onboardings).
     * MUTATING — worker-only. Idempotency-Key required by the endpoint.
     *
     * @param array<string,mixed> $body from buildManagedOnboardingBody()
     */
    public static function createManagedOnboarding(array $body): array
    {
        $key = 'managed-onboarding-' . substr(hash('sha256', json_encode($body)), 0, 48);
        return self::makeV2Request('ads/managed-onboardings', 'POST', $body, [
            'headers' => ['Idempotency-Key: ' . $key],
        ]);
    }

    /** One Zernio account by id (GET /v2/accounts/{id}) — truncated-webhook refetch. READ-ONLY. */
    public static function getZernioAccount(string $accountId): array
    {
        return self::makeV2Request('accounts/' . rawurlencode(trim($accountId)), 'GET');
    }

    /** One Zernio post by id (GET /v2/posts/{postId}) — truncated-webhook refetch. READ-ONLY. */
    public static function getZernioPost(string $postId): array
    {
        return self::makeV2Request('posts/' . rawurlencode(trim($postId)), 'GET');
    }

    /**
     * Per-client agency profile (externalId adsbooster_user_{agency}_client_{client}).
     * Sandbox: sentinel 'sim_profile', nothing persisted (fail-closed).
     * Live: resolves/creates via POST|GET /v2/profiles and caches only
     * confirmed, non-simulated answers in zernio_profiles (client-scoped).
     *
     * @return string profile id (or the sim_profile sentinel in sandbox)
     */
    public static function ensureZernioClientProfileId(int $agencyUserId, int $clientAccountId, string $journey): string
    {
        if ($agencyUserId <= 0 || $clientAccountId <= 0) {
            return 'sim_profile';
        }
        $cacheJourney = str_starts_with(strtolower($journey), 'ads') ? 'ads' : 'organic';
        $cached = self::cachedClientProfileId($agencyUserId, $clientAccountId, $cacheJourney);
        if ($cached !== null) {
            return $cached;
        }
        $externalId = 'adsbooster_user_' . $agencyUserId . '_client_' . $clientAccountId;
        $res = self::makeV2Request('profiles', 'POST', [
            'name'       => 'Adsbooster Client ' . $clientAccountId . ' (agency ' . $agencyUserId . ')',
            'externalId' => $externalId,
        ]);
        if (!empty($res['data']['simulated'])) {
            return 'sim_profile'; // never cached, never persisted
        }
        $profileId = (string)($res['data']['id'] ?? '');
        if ($profileId === '') {
            $find = self::makeV2Request('profiles', 'GET', [], ['query' => ['externalId' => $externalId, 'limit' => 1]]);
            $items = is_array($find['data'] ?? null) ? ((array)($find['data']['data'] ?? [])) : [];
            foreach ($items as $first) {
                if (is_array($first) && !empty($first['id'])) {
                    $profileId = (string)$first['id'];
                    break;
                }
            }
        }
        if ($profileId === '') {
            return 'sim_profile';
        }
        try {
            db()->insert('zernio_profiles', [
                'user_id'    => $agencyUserId,
                'journey'    => $cacheJourney,
                'profile_id' => $profileId,
                'client_id'  => $clientAccountId,
            ]);
        } catch (\Throwable $e) {
            error_log('[gateway] client profile cache write failed agency=' . $agencyUserId . ' client=' . $clientAccountId . ': ' . $e->getMessage());
        }
        return $profileId;
    }

    /** Cached client-scoped profile id (null on miss / sandbox sentinel). */
    public static function cachedClientProfileId(int $agencyUserId, int $clientAccountId, string $journey): ?string
    {
        if ($agencyUserId <= 0 || $clientAccountId <= 0) {
            return null;
        }
        try {
            $row = db()->fetchOne(
                'SELECT profile_id FROM zernio_profiles WHERE user_id = ? AND client_id = ? AND journey = ?',
                [$agencyUserId, $clientAccountId, str_starts_with(strtolower($journey), 'ads') ? 'ads' : 'organic']
            );
        } catch (\Throwable $e) {
            return null;
        }
        $id = is_array($row) ? (string)($row['profile_id'] ?? '') : '';
        return ($id !== '' && $id !== 'sim_profile') ? $id : null;
    }

    /** One creator campaign by id. READ-ONLY. */
    public static function getCreatorCampaign(string $campaignId): array
    {
        return self::makeV2Request('creator-campaigns/' . rawurlencode(trim($campaignId)), 'GET');
    }

    /** Campaign participants (status/limit/cursor filters). READ-ONLY. */
    public static function listCreatorParticipants(string $campaignId, array $filters = []): array
    {
        $query = [];
        foreach (['status' => 'status', 'cursor' => 'cursor', 'include' => 'include'] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        return self::makeV2Request('creator-campaigns/' . rawurlencode(trim($campaignId)) . '/participants', 'GET', [], ['query' => $query]);
    }

    /** Campaign submissions (moderation queue; documented filters). READ-ONLY. */
    public static function listCreatorSubmissions(string $campaignId, array $filters = []): array
    {
        $query = [];
        foreach ([
            'participant_id' => 'participantId', 'status' => 'status', 'flag' => 'flag',
            'platform' => 'platform', 'search' => 'search', 'sort' => 'sort',
            'cursor' => 'cursor', 'include' => 'include',
        ] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        foreach (['min_score' => 'minScore', 'max_score' => 'maxScore'] as $key => $param) {
            if (isset($filters[$key]) && $filters[$key] !== '' && $filters[$key] !== null) {
                $query[$param] = $filters[$key];
            }
        }
        return self::makeV2Request('creator-campaigns/' . rawurlencode(trim($campaignId)) . '/submissions', 'GET', [], ['query' => $query]);
    }

    /** Campaign samples (status/limit/cursor filters). READ-ONLY. */
    public static function listCreatorSamples(string $campaignId, array $filters = []): array
    {
        $query = [];
        foreach (['participant_id' => 'participantId', 'status' => 'status', 'cursor' => 'cursor', 'include' => 'include'] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        return self::makeV2Request('creator-campaigns/' . rawurlencode(trim($campaignId)) . '/samples', 'GET', [], ['query' => $query]);
    }

    /** Creator-campaign metrics (documented filters). READ-ONLY. */
    public static function getCreatorCampaignMetrics(array $filters = []): array
    {
        $query = [];
        foreach ([
            'campaign_id' => 'campaignId', 'group_by' => 'groupBy', 'include' => 'include',
            'from_date' => 'fromDate', 'to_date' => 'toDate', 'period' => 'period',
            'rank_by' => 'rankBy', 'cursor' => 'cursor',
        ] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        return self::makeV2Request('metrics/creator-campaigns', 'GET', [], ['query' => $query]);
    }

    /**
     * One documented creator-campaign moderation/lifecycle action.
     * MUTATING — worker-only (job zernio_creator_action). $action is an
     * allowlisted key mapped to the exact documented path; unknown keys
     * refuse locally. Idempotency-Key is sent on every action that the
     * spec marks required (and harmlessly on the rest) derived from the
     * queue job id by the caller.
     *
     * @return array{success:bool,path:string,data:mixed,status_code:int}
     */
    public static function creatorCampaignAction(string $action, string $campaignId, array $ids = [], array $body = [], string $idempotencyKey = ''): array
    {
        $campaignId = trim($campaignId);
        $routes = [
            'activate'               => ['creator-campaigns/%s/activate', false],
            'pause'                  => ['creator-campaigns/%s/pause', false],
            'close'                  => ['creator-campaigns/%s/close', true],
            'invite_link'            => ['creator-campaigns/%s/invite-links', true],
            'adjustment'             => ['creator-campaigns/%s/adjustments', true],
            'participant_add'        => ['creator-campaigns/%s/participants', true],
            'participant_approve'    => ['creator-campaigns/%s/participants/%s/approve', false],
            'participant_deny'       => ['creator-campaigns/%s/participants/%s/deny', false],
            'participant_remove'     => ['creator-campaigns/%s/participants/%s/remove', false],
            'submission_approve'     => ['creator-campaigns/%s/submissions/%s/approve', true],
            'submission_reject'      => ['creator-campaigns/%s/submissions/%s/reject', true],
            'submission_reopen'      => ['creator-campaigns/%s/submissions/%s/reopen', false],
            'sample_approve'         => ['creator-campaigns/%s/samples/%s/approve', false],
            'sample_decline'         => ['creator-campaigns/%s/samples/%s/decline', false],
            'sample_ship'            => ['creator-campaigns/%s/samples/%s/ship', false],
            'draft_approve'          => ['creator-campaigns/%s/drafts/%s/approve', false],
            'draft_reject'           => ['creator-campaigns/%s/drafts/%s/reject', false],
            'draft_request_revision' => ['creator-campaigns/%s/drafts/%s/request-revision', false],
        ];
        if (!isset($routes[$action]) || $campaignId === '') {
            return ['success' => false, 'status_code' => 400, 'path' => '', 'data' => ['error' => "Unknown creator action '{$action}' (refused locally)."]];
        }
        [$template, $needsId] = $routes[$action];
        $args = [rawurlencode($campaignId)];
        if (str_contains($template, '%s') && substr_count($template, '%s') > 1) {
            $subject = trim((string)($ids['subject_id'] ?? ''));
            if ($subject === '') {
                return ['success' => false, 'status_code' => 400, 'path' => '', 'data' => ['error' => "Creator action {$action} needs a subject id."]];
            }
            $args[] = rawurlencode($subject);
        }
        $path = vsprintf($template, $args);
        $opts = [];
        if ($needsId || $idempotencyKey !== '') {
            $key = $idempotencyKey !== '' ? $idempotencyKey : 'creator-' . $action . '-' . substr(hash('sha256', $path . '|' . json_encode($body)), 0, 48);
            $opts['headers'] = ['Idempotency-Key: ' . mb_substr($key, 0, 255)];
        }
        $res = self::makeV2Request($path, 'POST', $body, $opts);
        $res['path'] = $path;
        return $res;
    }

    /**
     * Build a spec-valid economics object (pure). Only documented fields
     * per variant are emitted (OpenAPI oneOf verified 2026-12-31):
     *   cpm:            type, metric?(views|engagements), ratePer1kCents*, minViewsToEarn*, budgetCents*, organicViewsOnly?
     *   per_post:       type, perApprovedPostCents*, budgetCents*, maxPostsPerParticipant?, maxPostsPeriod?(campaign|week), viewBonuses?
     *   retainer:       type, amountCents*, period*(week|month|once), requiredApprovedPosts*, mode?(standard|smart), budgetCents*
     *   commission:     type, percentOfSalesBps?, perOrderCents?, attribution?(code_or_link|code|link), budgetCents*
     *   pool:           type, budgetCents*, minViewsToQualify*, organicViewsOnly?
     *   ad_performance: type, metric*(spend|purchases|purchase_value|clicks|impressions), rateBps?, centsPerUnit?, maxPayoutPerPostCents?, budgetCents*
     * Optional documented passthroughs (viewBonuses, retainer commission
     * object) are included only when the caller supplies arrays.
     *
     * @throws \InvalidArgumentException on missing/invalid required fields
     */
    public static function buildCreatorEconomics(string $type, array $in): array
    {
        $int = static function (string $k, bool $required, int $min = 0) use ($in, $type): ?int {
            $v = $in[$k] ?? null;
            if ($v === null || $v === '') {
                if ($required) {
                    throw new \InvalidArgumentException("economics.{$k} is required for type {$type}");
                }
                return null;
            }
            $n = (int)$v;
            if ($n < $min) {
                throw new \InvalidArgumentException("economics.{$k} must be >= {$min}");
            }
            return $n;
        };
        $budget = $int('budget_cents', true, 0);
        $econ = ['type' => $type, 'budgetCents' => $budget];

        switch ($type) {
            case 'cpm':
                $metric = trim((string)($in['metric'] ?? 'views')) ?: 'views';
                if (!in_array($metric, ['views', 'engagements'], true)) {
                    throw new \InvalidArgumentException('economics.metric must be views|engagements for cpm');
                }
                $econ['metric'] = $metric;
                $econ['ratePer1kCents'] = $int('rate_per_1k_cents', true, 1);
                $econ['minViewsToEarn'] = $int('min_views_to_earn', true, 0);
                if (isset($in['organic_views_only'])) {
                    $econ['organicViewsOnly'] = (bool)$in['organic_views_only'];
                }
                break;
            case 'per_post':
                $econ['perApprovedPostCents'] = $int('per_approved_post_cents', true, 0);
                if (($v = $int('max_posts_per_participant', false, 1)) !== null) {
                    $econ['maxPostsPerParticipant'] = $v;
                }
                $period = trim((string)($in['max_posts_period'] ?? ''));
                if ($period !== '') {
                    if (!in_array($period, ['campaign', 'week'], true)) {
                        throw new \InvalidArgumentException('economics.maxPostsPeriod must be campaign|week');
                    }
                    $econ['maxPostsPeriod'] = $period;
                }
                if (is_array($in['view_bonuses'] ?? null)) {
                    $econ['viewBonuses'] = $in['view_bonuses'];
                }
                break;
            case 'retainer':
                $econ['amountCents'] = $int('amount_cents', true, 1);
                $period = trim((string)($in['period'] ?? ''));
                if (!in_array($period, ['week', 'month', 'once'], true)) {
                    throw new \InvalidArgumentException('economics.period must be week|month|once for retainer');
                }
                $econ['period'] = $period;
                $econ['requiredApprovedPosts'] = $int('required_approved_posts', true, 0);
                $mode = trim((string)($in['mode'] ?? ''));
                if ($mode !== '') {
                    if (!in_array($mode, ['standard', 'smart'], true)) {
                        throw new \InvalidArgumentException('economics.mode must be standard|smart');
                    }
                    $econ['mode'] = $mode;
                }
                if (is_array($in['commission'] ?? null)) {
                    $econ['commission'] = $in['commission'];
                }
                break;
            case 'commission':
                $bps = $int('percent_of_sales_bps', false, 0);
                $perOrder = $int('per_order_cents', false, 0);
                if ($bps === null && $perOrder === null) {
                    throw new \InvalidArgumentException('economics commission needs percent_of_sales_bps and/or per_order_cents');
                }
                if ($bps !== null) {
                    $econ['percentOfSalesBps'] = $bps;
                }
                if ($perOrder !== null) {
                    $econ['perOrderCents'] = $perOrder;
                }
                $attr = trim((string)($in['attribution'] ?? 'code_or_link')) ?: 'code_or_link';
                if (!in_array($attr, ['code_or_link', 'code', 'link'], true)) {
                    throw new \InvalidArgumentException('economics.attribution must be code_or_link|code|link');
                }
                $econ['attribution'] = $attr;
                break;
            case 'pool':
                $econ['minViewsToQualify'] = $int('min_views_to_qualify', true, 0);
                if (isset($in['organic_views_only'])) {
                    $econ['organicViewsOnly'] = (bool)$in['organic_views_only'];
                }
                break;
            case 'ad_performance':
                $metric = trim((string)($in['metric'] ?? ''));
                if (!in_array($metric, ['spend', 'purchases', 'purchase_value', 'clicks', 'impressions'], true)) {
                    throw new \InvalidArgumentException('economics.metric is required for ad_performance (spend|purchases|purchase_value|clicks|impressions)');
                }
                $econ['metric'] = $metric;
                if (($v = $int('rate_bps', false, 0)) !== null) {
                    $econ['rateBps'] = $v;
                }
                if (($v = $int('cents_per_unit', false, 0)) !== null) {
                    $econ['centsPerUnit'] = $v;
                }
                if (($v = $int('max_payout_per_post_cents', false, 0)) !== null) {
                    $econ['maxPayoutPerPostCents'] = $v;
                }
                break;
            default:
                throw new \InvalidArgumentException("Unknown creator economics type '{$type}'");
        }
        return $econ;
    }

    /**
     * Create a creator campaign (POST /v2/creator-campaigns, 201).
     * MUTATING — worker-only. Required: profileId, name, brandName,
     * economics. Idempotency-Key required by the endpoint.
     *
     * @param array{economics:array, settlement?:string, platforms?:array, store_account_id?:?string, landing_url?:?string, code_discount_percent?:?int, starts_at?:?string, ends_at?:?string} $spec
     */
    public static function createCreatorCampaign(string $profileId, string $name, string $brandName, array $spec): array
    {
        $body = [
            'profileId' => trim($profileId),
            'name'      => mb_substr(trim($name), 0, 200),
            'brandName' => mb_substr(trim($brandName), 0, 200),
            'economics' => $spec['economics'] ?? [],
        ];
        foreach ([
            'settlement' => 'settlement', 'store_account_id' => 'storeAccountId',
            'landing_url' => 'landingUrl', 'code_discount_percent' => 'codeDiscountPercent',
            'starts_at' => 'startsAt', 'ends_at' => 'endsAt',
        ] as $key => $param) {
            if (isset($spec[$key]) && $spec[$key] !== '' && $spec[$key] !== null) {
                $body[$param] = $spec[$key];
            }
        }
        if (!empty($spec['platforms']) && is_array($spec['platforms'])) {
            $body['platforms'] = array_values($spec['platforms']);
        }
        // Our UI never offers treasury (Zernio pays by card from a saved
        // payout card) — force the safe settlements at the gateway layer too.
        if (!in_array((string)($body['settlement'] ?? 'none'), ['none', 'external'], true)) {
            $body['settlement'] = 'none';
        }
        $key = 'creator-campaign-' . substr(hash('sha256', $body['profileId'] . '|' . $body['name'] . '|' . json_encode($body['economics'])), 0, 48);
        return self::makeV2Request('creator-campaigns', 'POST', $body, [
            'headers' => ['Idempotency-Key: ' . $key],
        ]);
    }

    /** List one conversation's messages. READ-ONLY. */
    public static function listConversationMessages(string $conversationId, array $options = []): array
    {
        $query = [];
        $accountId = trim((string)($options['account_id'] ?? ''));
        if ($accountId !== '') {
            $query['accountId'] = $accountId;
        }
        if (!empty($options['limit'])) {
            $query['limit'] = (int)$options['limit'];
        }
        if (!empty($options['cursor'])) {
            $query['cursor'] = (string)$options['cursor'];
        }
        return self::makeV2Request('conversations/' . rawurlencode($conversationId) . '/messages', 'GET', [], ['query' => $query]);
    }

    /** List comments of a post (or ad) read live from the platform. READ-ONLY. */
    public static function listPostComments(array $filters): array
    {
        $query = [];
        foreach (['account_id' => 'accountId', 'post_id' => 'postId', 'ad_id' => 'adId', 'cursor' => 'cursor'] as $key => $param) {
            $value = trim((string)($filters[$key] ?? ''));
            if ($value !== '') {
                $query[$param] = $value;
            }
        }
        if (!empty($filters['limit'])) {
            $query['limit'] = (int)$filters['limit'];
        }
        return self::makeV2Request('comments', 'GET', [], ['query' => $query]);
    }

    /**
     * Answer a comment's author in DM (POST /v2/comments/{id}/private-replies).
     * MUTATING — worker-only (job zernio_comment_private_reply). $commentId
     * is the documented composite id "{accountId}:{platformPostId}:
     * {platformCommentId}". Idempotency-Key is required by the endpoint;
     * derived from the comment id so queue retries send at most once
     * server-side even if the job is re-run.
     */
    public static function replyToCommentPrivate(string $commentId, string $text): array
    {
        $commentId = trim($commentId);
        return self::makeV2Request('comments/' . rawurlencode($commentId) . '/private-replies', 'POST', [
            'text' => $text,
        ], ['headers' => ['Idempotency-Key: comment-dm-' . substr(hash('sha256', $commentId), 0, 48)]]);
    }

    /**
     * Send a DM in a conversation (POST /v2/messages). MUTATING —
     * worker-only. Body per docs: conversationId + message (the account is
     * read from the conversation). Idempotency-Key required by the endpoint.
     */
    public static function sendInboxMessage(string $conversationId, string $message, ?string $accountId = null, ?string $idempotencyKey = null): array
    {
        $body = ['conversationId' => $conversationId, 'message' => $message];
        if ($accountId !== null && trim($accountId) !== '') {
            $body['accountId'] = trim($accountId);
        }
        $key = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : 'inbox-send-' . substr(hash('sha256', $conversationId . '|' . $message . '|' . time()), 0, 48);
        return self::makeV2Request('messages', 'POST', $body, ['headers' => ['Idempotency-Key: ' . $key]]);
    }

    /**
     * Read a Google Business location's daily performance metrics
     * (GET /v2/metrics/insights — impressions, website clicks, call clicks,
     * direction requests, conversations, bookings, food orders). Google
     * delivers this data 2–3 days late and exposes NO per-post analytics —
     * location-level reads are all that exists (documented). READ-ONLY.
     *
     * @param string $granularity 'total' (one summed row) or 'day'
     */
    public static function getLocationInsights(string $accountId, string $fromDate = '', string $toDate = '', string $granularity = 'total'): array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return ['success' => false, 'status_code' => 400, 'error' => 'An account id is required.', 'data' => null];
        }

        $rangeError = self::validateInsightsRange($fromDate, $toDate);
        if ($rangeError !== '') {
            return ['success' => false, 'status_code' => 400, 'error' => $rangeError, 'data' => ['error' => $rangeError]];
        }

        $query = ['accountId' => $accountId];
        if ($fromDate !== '') {
            $query['fromDate'] = $fromDate;
        }
        if ($toDate !== '') {
            $query['toDate'] = $toDate;
        }
        if ($granularity === 'day') {
            $query['granularity'] = 'day';
        }

        return self::makeV2Request('metrics/insights', 'GET', [], ['query' => $query]);
    }

    /**
     * Read the search keywords that triggered impressions for a location
     * (GET /v2/metrics/insights?groupBy=keyword). Google aggregates by
     * month; keywords under Google's threshold report only the threshold
     * (`impressions: null` + `impressions_threshold`) — never invented
     * counts. READ-ONLY.
     */
    public static function listLocationKeywords(string $accountId, string $fromDate = '', string $toDate = ''): array
    {
        $accountId = trim($accountId);
        if ($accountId === '') {
            return ['success' => false, 'status_code' => 400, 'error' => 'An account id is required.', 'data' => null];
        }

        $rangeError = self::validateInsightsRange($fromDate, $toDate);
        if ($rangeError !== '') {
            return ['success' => false, 'status_code' => 400, 'error' => $rangeError, 'data' => ['error' => $rangeError]];
        }

        $query = ['accountId' => $accountId, 'groupBy' => 'keyword'];
        if ($fromDate !== '') {
            $query['fromDate'] = $fromDate;
        }
        if ($toDate !== '') {
            $query['toDate'] = $toDate;
        }

        return self::makeV2Request('metrics/insights', 'GET', [], ['query' => $query]);
    }

    /**
     * Local validation for the insights date range (docs: ≥1 date,
     * days go back at most 18 months). Returns '' when valid.
     */
    private static function validateInsightsRange(string $fromDate, string $toDate): string
    {
        foreach (['fromDate' => $fromDate, 'toDate' => $toDate] as $name => $value) {
            if ($value !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return 'The insights ' . $name . ' must be a YYYY-MM-DD date.';
            }
        }
        if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
            return 'The insights end date cannot be before its start date.';
        }
        $anchor = $toDate !== '' ? $toDate : $fromDate;
        if ($anchor !== '' && strtotime($anchor) < strtotime('-18 months')) {
            return 'Google Business insights go back at most 18 months.';
        }
        return '';
    }

    /**
     * Reply to one review (POST /v2/reviews/{reviewId}/replies {text}).
     * WORKER-ONLY: the async boundary forbids mutations from request
     * handlers — enqueue a zernio_review_reply job instead.
     */
    public static function replyToReview(string $reviewId, string $text): array
    {
        $reviewId = trim($reviewId);
        $text = trim($text);
        if ($reviewId === '' || $text === '') {
            return [
                'success'     => false,
                'status_code' => 400,
                'error'       => 'A review id and reply text are required.',
                'data'        => ['error' => 'A review id and reply text are required.'],
            ];
        }
        if (mb_strlen($text) > 4000) {
            return [
                'success'     => false,
                'status_code' => 400,
                'error'       => 'Google caps review replies near 4,096 characters; keep the reply within 4,000.',
                'data'        => ['error' => 'Google caps review replies near 4,096 characters; keep the reply within 4,000.'],
            ];
        }
        return self::makeV2Request('reviews/' . rawurlencode($reviewId) . '/replies', 'POST', ['text' => $text], [
            'headers' => ['Idempotency-Key: reply-' . bin2hex(random_bytes(12))],
        ]);
    }

    /**
     * Build the platformOptions object for a Google Business Profile post
     * (pure, unit tested). Contract per docs.zernio.com/platforms/
     * google-business/events-offers: topicType STANDARD|EVENT|OFFER|ALERT;
     * EVENT/OFFER need an event with title + schedule (dates as
     * {year,month,day} objects so no timezone shifts a business date);
     * callToAction type enum with url required except CALL; offer takes
     * couponCode / redeemOnlineUrl / termsConditions. Returns
     * [null, string] on invalid input (the error message).
     *
     * @param array<string,mixed> $options Raw form input.
     * @return array{0:?array<string,mixed>,1:string} [platformOptions, error]
     */
    public static function buildGoogleBusinessPlatformOptions(array $options): array
    {
        $topicType = strtoupper(trim((string)($options['topic_type'] ?? 'STANDARD')));
        $allowedTopics = ['STANDARD', 'EVENT', 'OFFER', 'ALERT'];
        if (!in_array($topicType, $allowedTopics, true)) {
            return [null, 'Unknown Google Business post type.'];
        }

        $platformOptions = ['topicType' => $topicType];

        // Location: the id from GET /accounts/{id}/destinations, already in
        // 'locations/{id}' shape. Empty = the account's default location.
        $locationId = trim((string)($options['location_id'] ?? ''));
        if ($locationId !== '') {
            $platformOptions['locationId'] = $locationId;
        }

        // Event/Offer schedule. Google rejects EVENT/OFFER without an event
        // object, so validate before submitting (no silent 400s).
        if ($topicType === 'EVENT' || $topicType === 'OFFER') {
            $title = trim((string)($options['event_title'] ?? ''));
            $start = trim((string)($options['event_start'] ?? ''));
            $end = trim((string)($options['event_end'] ?? ''));
            if ($title === '') {
                return [null, 'An event or offer needs a title.'];
            }
            $startTs = strtotime($start);
            $endTs = strtotime($end);
            if ($startTs === false || $endTs === false) {
                return [null, 'Give the event a valid start and end date.'];
            }
            if ($endTs < strtotime('today', $startTs)) {
                return [null, 'The event end date cannot be before its start date.'];
            }
            $schedule = [
                'startDate' => ['year' => (int)date('Y', $startTs), 'month' => (int)date('n', $startTs), 'day' => (int)date('j', $startTs)],
            ];
            $startTime = trim((string)($options['event_start_time'] ?? ''));
            $endTime = trim((string)($options['event_end_time'] ?? ''));
            $sameDay = date('Y-m-d', $startTs) === date('Y-m-d', $endTs);
            if ($startTime !== '' || $endTime !== '') {
                $startHm = $startTime !== '' ? self::hoursMinutes($startTime) : null;
                $endHm = $endTime !== '' ? self::hoursMinutes($endTime) : null;
                if (($startTime !== '' && $startHm === null) || ($endTime !== '' && $endHm === null)) {
                    return [null, 'Event times must be valid 24-hour clock times (e.g. 09:30).'];
                }
                if ($startHm !== null) {
                    $schedule['startTime'] = $startHm;
                }
                if ($endHm !== null) {
                    $schedule['endTime'] = $endHm;
                }
            } elseif ($sameDay) {
                return [null, 'A same-day event needs a start and end time.'];
            }
            $schedule['endDate'] = ['year' => (int)date('Y', $endTs), 'month' => (int)date('n', $endTs), 'day' => (int)date('j', $endTs)];
            $platformOptions['event'] = ['title' => mb_substr($title, 0, 200), 'schedule' => $schedule];

            if ($topicType === 'OFFER') {
                $offer = [];
                foreach ([
                    'offer_coupon'  => 'couponCode',
                    'offer_url'     => 'redeemOnlineUrl',
                    'offer_terms'   => 'termsConditions',
                ] as $key => $field) {
                    $value = trim((string)($options[$key] ?? ''));
                    if ($value !== '') {
                        if ($field === 'redeemOnlineUrl' && !filter_var($value, FILTER_VALIDATE_URL)) {
                            return [null, 'The redeem link must be a valid URL.'];
                        }
                        $offer[$field] = mb_substr($value, 0, $field === 'termsConditions' ? 1000 : 100);
                    }
                }
                if ($offer !== []) {
                    $platformOptions['offer'] = $offer;
                }
            }
        }

        // Call-to-action button: type enum; the URL is required for every
        // action except CALL (which dials the listing's own phone number).
        $ctaType = strtoupper(trim((string)($options['cta_type'] ?? '')));
        $ctaUrl = trim((string)($options['cta_url'] ?? ''));
        if ($ctaType !== '') {
            $allowedCta = ['LEARN_MORE', 'BOOK', 'ORDER', 'SHOP', 'SIGN_UP', 'CALL'];
            if (!in_array($ctaType, $allowedCta, true)) {
                return [null, 'Unknown call-to-action button.'];
            }
            if ($ctaUrl !== '' && !filter_var($ctaUrl, FILTER_VALIDATE_URL)) {
                return [null, 'The call-to-action link must be a valid URL.'];
            }
            if ($ctaUrl === '' && $ctaType !== 'CALL') {
                return [null, 'The "' . $ctaType . '" button needs a link URL (only CALL dials without one).'];
            }
            $cta = ['type' => $ctaType];
            if ($ctaUrl !== '') {
                $cta['url'] = $ctaUrl;
            }
            $platformOptions['callToAction'] = $cta;
        } elseif ($ctaUrl !== '') {
            return [null, 'A link was given without a call-to-action button type.'];
        }

        $language = trim((string)($options['language_code'] ?? ''));
        if ($language !== '' && preg_match('/^[a-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', $language)) {
            $platformOptions['languageCode'] = $language;
        }

        return [$platformOptions, ''];
    }

    /** '9:30' / '09:30' / '0930' → ['hours'=>9,'minutes'=>30], or null. */
    private static function hoursMinutes(string $time): ?array
    {
        if (!preg_match('/^(\d{1,2}):?(\d{2})?$/', $time, $m)) {
            return null;
        }
        $hours = (int)$m[1];
        $minutes = (int)($m[2] ?? 0);
        if ($hours > 23 || $minutes > 59) {
            return null;
        }
        return ['hours' => $hours, 'minutes' => $minutes];
    }

    /**
     * Publish one Google Business Profile update through Zernio V2
     * (POST /v2/posts, platform googlebusiness) with the documented
     * platformOptions (topic type, event/offer schedule, CTA button,
     * target location). Called only by the CLI queue worker.
     *
     * @param array<string,mixed> $platformOptions Built by
     *   buildGoogleBusinessPlatformOptions().
     */
    public static function createGoogleBusinessPost(string $accountId, string $content, string $idempotencyKey, array $platformOptions = []): array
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
        if (self::isForceSandbox() || self::isPlaceholderKey($apiKey)) {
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
                    'platform_options' => $platformOptions !== [] ? $platformOptions : new \stdClass(),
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

// Domain service facades (ZernioClient, ZernioCampaignService, …) — thin
// delegations over this gateway; see modules/ZernioServices.php.
require_once __DIR__ . '/ZernioServices.php';
