<?php
declare(strict_types=1);

/**
 * Server-Side Conversion Tracking — Zernio-Managed Routing
 * Adsbooster.net
 *
 * DIRECT PLATFORM API PURGE: this engine no longer contacts
 * graph.facebook.com (Meta CAPI) or business-api.tiktok.com (TikTok Events)
 * and holds NO platform access tokens. Conversion events are delivered by
 * the Zernio Ads Engine, which carries every platform credential:
 *
 *   1. Request path (page views, client SDK bridge, admin test events)
 *      persists the event row (identifiers, click ids, consent) and
 *      enqueues 'zernio_send_conversion' — the request answers instantly
 *      with no external HTTP.
 *   2. cron/queue_worker.php calls dispatchQueuedEvent() out-of-band, which
 *      makes ONE ThirdPartyGateway::sendTrackingEvent() call
 *      (POST /v2/tracking/events, profileId + Idempotency-Key). Zernio
 *      hashes the identifiers, dedupes on eventId and fans the event out
 *      to the profile's forwarding rules — Meta, TikTok, Google Ads,
 *      LinkedIn … whatever ad accounts were turned on for tracking
 *      (enableAdAccountRouting()).
 *
 * `pixel_token` is Adsbooster's own bridge token (consumed by the SDK
 * endpoint api/v1/capi-bridge.php); it is unrelated to platform tokens.
 * Grandfathered `meta_capi_access_token` / `tiktok_events_access_token`
 * columns are dead code — nothing reads or writes them anymore.
 */

require_once __DIR__ . '/AsyncQueue.php';

class ServerTrackingEngine
{
    /**
     * Landing-page parameter → the canonical click-id key Zernio reads in
     * `user.clickIds` (docs: products/conversions-api/send § Click ids).
     * `fbclid` maps to Meta's `fbc` in the documented `fb.<time>.<id>`
     * shape; ctwa_clid is WhatsApp's referral click id, sent back with the
     * conversion so a WhatsApp ad click can be credited.
     */
    private const CLICK_ID_MAP = [
        'fbclid'     => 'fbc',
        'gclid'      => 'gclid',
        'gbraid'     => 'gbraid',
        'wbraid'     => 'wbraid',
        'dclid'      => 'dclid',
        'ttclid'     => 'ttclid',
        'msclkid'    => 'msclkid',
        'twclid'     => 'twclid',
        'li_fat_id'  => 'li_fat_id',
        'epik'       => 'epik',
        'rdt_cid'    => 'rdt_cid',
        'rdt_uuid'   => 'rdt_uuid',
        'sccid'      => 'sccid',
        'scid'       => 'scid',
        'tdid'       => 'tdid',
        'irclickid'  => 'irclickid',
        'awc'        => 'awc',
        'tblci'      => 'tblci',
        'ob_click_id'=> 'ob_click_id',
        'oppref'     => 'oppref',
        'ctwa_clid'  => 'ctwa_clid',
        'tgclid'     => 'tgclid',
    ];

    /**
     * Pull the ad click ids out of a landing URL plus whatever the client
     * SDK already knew (cookie-derived fbp/ttp, an explicit ctwa_clid …).
     * Pure and unit tested: unknown parameters are ignored, keys are capped
     * at the API's 32-character property-name limit, values at 256.
     *
     * @param array<string, scalar> $extra Click ids the caller already holds.
     * @return array<string, string>
     */
    public static function extractClickIds(string $url, array $extra = []): array
    {
        $clickIds = [];

        $query = (string)parse_url($url, PHP_URL_QUERY);
        if ($query !== '') {
            parse_str($query, $params);
            foreach ($params as $key => $value) {
                if (!is_scalar($value)) {
                    continue;
                }
                $keyLower = strtolower((string)$key);
                $target = self::CLICK_ID_MAP[$keyLower] ?? null;
                if ($target === null) {
                    continue;
                }
                $value = trim((string)$value);
                if ($value === '') {
                    continue;
                }
                if ($target === 'fbc' && !str_contains($value, '.')) {
                    // Meta wants fb.<creation_time>.<fbclid>; Zernio can
                    // also read a raw fbclid, but the documented shape is
                    // the safest default for a server-side event.
                    $value = 'fb.' . (string)time() . '.' . $value;
                }
                $clickIds[$target] = $value;
            }
        }

        foreach ($extra as $key => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            // The tag sends raw URL parameter names, so the same mapping
            // applies to client-supplied ids as to URL-parsed ones.
            $key = strtolower(trim((string)$key));
            $key = mb_substr(self::CLICK_ID_MAP[$key] ?? $key, 0, 32);
            $value = trim((string)$value);
            if ($key === '' || $value === '') {
                continue;
            }
            if ($key === 'fbc' && !str_contains($value, '.')) {
                $value = 'fb.' . (string)time() . '.' . $value;
            }
            $clickIds[$key] = mb_substr($value, 0, 256);
        }

        return $clickIds;
    }
    /**
     * Create a new conversion pixel set. Platform pixel IDs are stored as
     * ROUTING LABELS for the Zernio engine — platform tokens/credentials are
     * held (and rotated) entirely inside the Zernio gateway.
     */
    public static function createPixel(int $userId, array $params): array
    {
        $token = 'px_' . bin2hex(random_bytes(16));
        $name = trim($params['name'] ?? 'Primary Growth Pixel');
        $metaPixelId = trim($params['meta_pixel_id'] ?? '');
        $metaTestCode = trim($params['meta_test_event_code'] ?? '');
        $tiktokPixelId = trim($params['tiktok_pixel_id'] ?? '');
        $tiktokTestCode = trim($params['tiktok_test_event_code'] ?? '');

        $pixelId = db()->insert('server_tracking_pixels', [
            'user_id' => $userId,
            'pixel_token' => $token,
            'name' => $name,
            'meta_pixel_id' => $metaPixelId,
            'meta_test_event_code' => $metaTestCode,
            'tiktok_pixel_id' => $tiktokPixelId,
            'tiktok_test_event_code' => $tiktokTestCode,
            'domain_verified' => $_SERVER['HTTP_HOST'] ?? 'localhost',
            'is_active' => 1
        ]);

        return [
            'id' => $pixelId,
            'token' => $token,
            'name' => $name
        ];
    }

    /**
     * Ingest and queue one conversion event (asynchronous delivery).
     *
     * Persists the event row (identifiers, click ids, consent, messaging
     * context) with statuses 'queued' and enqueues a zernio_send_conversion
     * job; the CLI worker delivers it to the Zernio Ads Engine out-of-band.
     * No external platform call happens here.
     *
     * @param array{
     *   click_ids?:array<string,scalar>, visitor_id?:string,
     *   consent?:array<string,string>, action_source?:string,
     *   messaging?:array<string,scalar>, campaign?:array<string,scalar>
     * } $attribution Ad attribution captured with the event: ad click ids
     *   (including ctwa_clid from a WhatsApp ad click), the tag's visitor id
     *   for backend/tag joins, Google consent signals and — for WhatsApp /
     *   Messenger / Instagram DM conversions — the conversation context.
     */
    public static function trackEvent(string $pixelToken, string $eventName, array $userData = [], array $customData = [], string $sourceUrl = '', array $attribution = []): array
    {
        $pixel = db()->fetch("SELECT * FROM server_tracking_pixels WHERE pixel_token = ? AND is_active = 1", [$pixelToken]);
        if (!$pixel) {
            return ['success' => false, 'error' => 'Invalid or inactive pixel token'];
        }

        // Hash sensitive user data with SHA256 (GDPR / CAPI compliance)
        $hashedUserData = [
            'em' => !empty($userData['email']) ? hash('sha256', strtolower(trim($userData['email']))) : null,
            'ph' => !empty($userData['phone']) ? hash('sha256', preg_replace('/[^0-9]/', '', $userData['phone'])) : null,
            'client_ip_address' => $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1',
            'client_user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0'
        ];

        // Idempotent ingestion: a client-supplied event_id (SDK/server
        // caller) dedupes honest retries — the first row wins, repeats
        // return it flagged duplicate and enqueue nothing. Unsupplied ids
        // stay server-generated exactly as before.
        $clientEventId = trim((string)($attribution['event_id'] ?? ''));
        if ($clientEventId !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9_\-]{7,127}$/', $clientEventId)) {
            $existing = db()->fetchOne(
                "SELECT id, event_id, delivery_status FROM server_tracking_events WHERE pixel_id = ? AND event_id = ? LIMIT 1",
                [(int)$pixel['id'], $clientEventId]
            );
            if ($existing) {
                return [
                    'success' => true, 'queued' => false, 'duplicate' => true,
                    'event_id' => (string)$existing['event_id'], 'event_name' => $eventName,
                    'meta_status' => (string)($existing['delivery_status'] ?? 'queued'),
                    'tiktok_status' => (string)($existing['delivery_status'] ?? 'queued'),
                    'log_id' => (int)$existing['id'], 'job_id' => 0,
                ];
            }
            $eventId = $clientEventId;
        } else {
            $eventId = 'evt_' . bin2hex(random_bytes(12));
        }
        $source  = $sourceUrl ?: ($_SERVER['HTTP_REFERER'] ?? BASE_URL);

        // Ad attribution: click ids from the landing URL (fbclid, gclid,
        // ttclid, ctwa_clid …) merged with anything the client already sent.
        $extraClickIds = is_array($attribution['click_ids'] ?? null) ? $attribution['click_ids'] : [];
        $clickIds = self::extractClickIds($source, $extraClickIds);

        $visitorId = mb_substr(trim((string)($attribution['visitor_id'] ?? '')), 0, 64);
        $actionSource = mb_substr(trim((string)($attribution['action_source'] ?? '')), 0, 40);
        $consent = is_array($attribution['consent'] ?? null) ? $attribution['consent'] : [];
        $messaging = is_array($attribution['messaging'] ?? null) ? $attribution['messaging'] : [];
        $campaign = is_array($attribution['campaign'] ?? null) ? $attribution['campaign'] : [];

        // Event log row: statuses start as 'queued' — the queue worker writes
        // the gateway-derived honest outcomes (gateway_dispatched / simulated
        // / skipped / error:…) once delivery is confirmed.
        $logId = db()->insert('server_tracking_events', [
            'pixel_id' => (int)$pixel['id'],
            'user_id' => (int)$pixel['user_id'],
            'event_name' => $eventName,
            'event_id' => $eventId,
            'event_source_url' => $source,
            'user_data_hashed' => json_encode($hashedUserData),
            'custom_data' => json_encode($customData),
            'click_ids_json' => $clickIds !== [] ? json_encode($clickIds) : null,
            'visitor_id' => $visitorId !== '' ? $visitorId : null,
            'consent_json' => $consent !== [] ? json_encode($consent) : null,
            'action_source' => $actionSource !== '' ? $actionSource : null,
            'messaging_json' => $messaging !== [] ? json_encode($messaging) : null,
            'campaign_json' => $campaign !== [] ? json_encode($campaign) : null,
            'meta_capi_status' => 'queued',
            'tiktok_events_status' => 'queued',
            'delivery_status' => 'queued',
        ]);

        $jobId = AsyncQueue::push(
            (int)$pixel['user_id'],
            'zernio_send_conversion',
            [
                'event_row_id' => (int)$logId,
                'event_id'     => $eventId,
            ],
            null,
            'event:' . $eventId
        );

        if ($jobId <= 0) {
            error_log('ServerTrackingEngine: queue insert failed for event ' . $eventId);
        }

        return [
            'success'       => true,
            'queued'        => $jobId > 0,
            'event_id'      => $eventId,
            'event_name'    => $eventName,
            'meta_status'   => 'queued',
            'tiktok_status' => 'queued',
            'log_id'        => (int)$logId,
            'job_id'        => $jobId,
        ];
    }

    /**
     * WORKER-SIDE delivery of one queued conversion event via the Zernio Ads
     * Engine. Called exclusively by cron/queue_worker.php (or the smoke
     * harness); never from a request loop.
     *
     * ONE ThirdPartyGateway::sendTrackingEvent() call (POST /v2/tracking/
     * events, the owner's profileId + Idempotency-Key) fans the event out to
     * every ad account the profile routes website events to. Status columns
     * receive gateway-derived honest values: 'gateway_dispatched (HTTP ###)'
     * on confirmed acceptance, 'simulated' when the sandbox answered, and
     * 'error: …' on delivery failure — plus an explicit note while no
     * forwarding rule exists yet, so an accepted-but-unrouted event is never
     * read as delivered.
     *
     * @return array{ok:bool,simulated:bool,meta:string,tiktok:string,delivery:string}
     */
    public static function dispatchQueuedEvent(array $eventRow, callable $log): array
    {
        $rowId = (int)$eventRow['id'];
        $pixel = db()->fetch("SELECT * FROM server_tracking_pixels WHERE id = ?", [(int)$eventRow['pixel_id']]);

        $result = ['ok' => false, 'simulated' => false, 'meta' => 'skipped (tracking pixel missing)', 'tiktok' => 'skipped (tracking pixel missing)', 'delivery' => 'skipped (tracking pixel missing)'];

        if (!$pixel || empty($pixel['is_active'])) {
            $result['meta'] = $result['tiktok'] = $result['delivery'] = 'error: source pixel missing or deactivated';
            self::persistStatuses($rowId, $result);
            return $result;
        }

        $userData = json_decode((string)$eventRow['user_data_hashed'], true) ?: [];
        $customData = json_decode((string)$eventRow['custom_data'], true) ?: [];
        $clickIds = json_decode((string)($eventRow['click_ids_json'] ?? ''), true) ?: [];
        $consent = json_decode((string)($eventRow['consent_json'] ?? ''), true) ?: [];
        $messaging = json_decode((string)($eventRow['messaging_json'] ?? ''), true) ?: [];
        $campaign = json_decode((string)($eventRow['campaign_json'] ?? ''), true) ?: [];
        $visitorId = trim((string)($eventRow['visitor_id'] ?? ''));
        $actionSource = trim((string)($eventRow['action_source'] ?? ''));
        $eventId = (string)($eventRow['event_id'] ?? '');
        $eventName = (string)($eventRow['event_name'] ?? 'PageView');
        $sourceUrl = (string)($eventRow['event_source_url'] ?? '');

        $simulated = false;

        $eventTime = !empty($eventRow['created_at'])
            ? strtotime((string)$eventRow['created_at'])
            : false;
        $eventTime = $eventTime !== false ? $eventTime : time();

        // Identifiers: stored SHA-256 digests are sent as digests (Zernio
        // passes a digest through untouched; plain values match best, but
        // this engine never stores raw email/phone).
        $user = [];
        if (!empty($userData['em'])) {
            $user['email'] = (string)$userData['em'];
        }
        if (!empty($userData['ph'])) {
            $user['phone'] = (string)$userData['ph'];
        }
        if (!empty($userData['client_ip_address'])) {
            $user['ipAddress'] = (string)$userData['client_ip_address'];
        }
        if (!empty($userData['client_user_agent'])) {
            $user['userAgent'] = (string)$userData['client_user_agent'];
        }
        if ($visitorId !== '') {
            $user['visitorId'] = $visitorId;
        }

        // The owner's profile owns the forwarding rules; without it there is
        // nothing to deliver to and the refusal must be visible, not silent.
        $profileId = ThirdPartyGateway::userZernioProfileId((int)$pixel['user_id'], 'organic');
        if ($profileId === '') {
            $result['meta'] = $result['tiktok'] = $result['delivery'] = 'error: could not resolve the Zernio profile for this user';
            $result['ok'] = false;
            self::persistStatuses($rowId, $result);
            $log('[Worker] Conversion ' . $eventId . ' not sent: no Zernio profile.');
            return $result;
        }

        $res = ThirdPartyGateway::sendTrackingEvent([
            'profile_id' => $profileId,
            'event'      => [
                'event_name'    => $eventName,
                'event_time'    => $eventTime,
                'event_id'      => $eventId,
                'user'          => $user,
                'click_ids'     => $clickIds,
                'visitor_id'    => $visitorId,
                'source_url'    => $sourceUrl,
                'action_source' => $actionSource !== '' ? $actionSource : 'web',
                'value'         => $customData['value'] ?? null,
                'currency'      => $customData['currency'] ?? null,
                'messaging'     => $messaging,
                'campaign'      => $campaign,
            ],
            'consent' => $consent !== [] ? $consent : null,
        ]);

        $status = self::deriveStatus($res, $simulated);
        if (!$simulated && str_starts_with($status, 'gateway_dispatched')
            && !self::hasConfirmedRouting((int)$pixel['user_id'])) {
            // Honest reading: Zernio accepted the event, but no forwarding
            // rule sends it anywhere yet — never present this as delivered.
            $status .= ' [stored, no routing yet]';
        }

        // The legacy Meta/TikTok columns mirror the profile-wide status:
        // delivery is one profile-level send now, not two per-pixel calls.
        $result['meta'] = $result['tiktok'] = $result['delivery'] = $status;
        $result['simulated'] = $simulated;
        $result['ok'] = true;
        self::persistStatuses($rowId, $result);
        $log('[Worker] Conversion ' . $eventId . ' routed via Zernio profile: ' . $status);

        if ($simulated) {
            // Honest sandbox hold: the row explicitly reads 'simulated' and
            // the job terminal-fails so --retry-failed replays it once a
            // live Zernio key is configured. Nothing is recorded as sent.
            throw new \RuntimeException('SIMULATED: Zernio conversion-event sandbox answer (placeholder API key) — delivery held, statuses honest.');
        }

        return $result;
    }

    /**
     * Has this user ever had a forwarding rule confirmed by the gateway?
     * Used to annotate an accepted-but-unrouted event honestly.
     */
    private static function hasConfirmedRouting(int $userId): bool
    {
        try {
            $row = db()->fetchOne(
                "SELECT id FROM tracking_forwarding_rules WHERE user_id = ? AND status = 'active' LIMIT 1",
                [$userId]
            );
            return $row !== null && $row !== false && $row !== [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Turn website-event routing ON for the user's ad accounts — the API
     * version of the dashboard's "Turn on" (docs: server-side tracking
     * § Choose the ad accounts):
     *
     *   GET  /v2/tracking/ad-accounts?profileId=…      → logins + networks
     *   GET  /v2/tracking/destinations?accountId=…     → pixels / conversion actions
     *   POST /v2/tracking/destinations                 → create one if the account has none
     *   POST /v2/tracking/forwarding-rules             → profileId + accountId + destinationId, sources=['web']
     *
     * Confirmed rows are persisted in tracking_forwarding_rules; a simulated
     * (sandbox) answer persists NOTHING and the report says so — a sandbox
     * id is never stored as if it were real routing.
     *
     * @return array{success:bool,simulated:bool,profile_id:string,turned_on:array,skipped:array,errors:array,message?:string}
     */
    public static function enableAdAccountRouting(int $userId): array
    {
        $report = ['success' => false, 'simulated' => false, 'profile_id' => '', 'turned_on' => [], 'skipped' => [], 'errors' => []];
        if ($userId <= 0) {
            $report['errors'][] = 'A signed-in user is required.';
            return $report;
        }

        $profileId = ThirdPartyGateway::userZernioProfileId($userId, 'organic');
        if ($profileId === '') {
            $report['errors'][] = 'Could not resolve a Zernio profile for this user.';
            return $report;
        }
        $report['profile_id'] = $profileId;

        $res = ThirdPartyGateway::listTrackingAdAccounts($profileId);
        if (!empty($res['data']['simulated'])) {
            $report['success'] = true;
            $report['simulated'] = true;
            $report['message'] = 'Sandbox answer: nothing was turned on. Connect a live Zernio key to configure ad-account routing.';
            return $report;
        }
        if (empty($res['success'])) {
            $report['errors'][] = trim((string)($res['error'] ?? 'The gateway refused to list tracking ad accounts.'));
            return $report;
        }

        $rows = is_array($res['data']['data'] ?? null) ? $res['data']['data'] : [];
        if ($rows === []) {
            $report['success'] = true;
            $report['message'] = 'No ad accounts are reachable from this profile yet — connect an ad account first.';
            return $report;
        }

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $loginId = trim((string)($row['accountId'] ?? ''));
            $networkId = trim((string)($row['adAccountId'] ?? ''));
            $platform = trim((string)($row['platform'] ?? ''));
            $label = ($platform !== '' ? $platform : 'account') . ($networkId !== '' ? ' ' . $networkId : '');

            if ($loginId === '') {
                $report['skipped'][] = $label . ': no login id returned by the gateway.';
                continue;
            }
            if (self::hasConfirmedRoutingFor($userId, $loginId, $networkId)) {
                $report['skipped'][] = $label . ': already turned on.';
                continue;
            }

            // 1. A destination the conversions land in (pixel / dataset /
            //    conversion action). Existing ones win; create one only when
            //    the gateway says the account can have one created.
            $destinationId = self::firstDestinationId($row);
            if ($destinationId === '') {
                // Live API answers 400 "adAccountId is required" when only a
                // login id is given — pass both ids when the network id is
                // known (verified live 2026-12-30; accountId-only form kept
                // for logins whose network id is null).
                $destQuery = ['accountId' => $loginId];
                if ($networkId !== '') {
                    $destQuery['adAccountId'] = $networkId;
                }
                $destRes = ThirdPartyGateway::listTrackingDestinations($destQuery);
                if (!empty($destRes['data']['simulated'])) {
                    $report['simulated'] = true;
                    $report['message'] = 'Sandbox answer: nothing was turned on. Connect a live Zernio key to configure ad-account routing.';
                    return $report;
                }
                $destinationId = self::firstDestinationId(is_array($destRes['data'] ?? null) ? $destRes['data'] : []);
            }
            if ($destinationId === '' && !empty($row['canCreate'])) {
                $createRes = ThirdPartyGateway::createTrackingDestination([
                    'accountId'   => $loginId,
                    'adAccountId' => $networkId !== '' ? $networkId : null,
                    'name'        => 'Adsbooster',
                    'type'        => 'Purchase',
                ]);
                if (!empty($createRes['data']['simulated'])) {
                    $report['simulated'] = true;
                    $report['message'] = 'Sandbox answer: nothing was turned on. Connect a live Zernio key to configure ad-account routing.';
                    return $report;
                }
                $destinationId = trim((string)(is_array($createRes['data'] ?? null) ? ($createRes['data']['id'] ?? '') : ''));
                if ($destinationId === '') {
                    $report['skipped'][] = $label . ': no destination on the account and one could not be created (' . mb_substr(trim((string)($createRes['error'] ?? 'gateway refused')), 0, 120) . ').';
                    continue;
                }
            }
            if ($destinationId === '') {
                $report['skipped'][] = $label . ': no conversion destination on this account (create a pixel or conversion action on the platform first).';
                continue;
            }

            // 2. The forwarding rule: profile website events → this account.
            $ruleRes = ThirdPartyGateway::createForwardingRule([
                'profileId'     => $profileId,
                'accountId'     => $loginId,
                'destinationId' => $destinationId,
                'sources'       => ['web'],
            ]);
            if (!empty($ruleRes['data']['simulated'])) {
                $report['simulated'] = true;
                $report['message'] = 'Sandbox answer: nothing was turned on. Connect a live Zernio key to configure ad-account routing.';
                return $report;
            }
            if (empty($ruleRes['success'])) {
                $report['errors'][] = $label . ': ' . mb_substr(trim((string)($ruleRes['error'] ?? 'the gateway refused the forwarding rule')), 0, 140);
                continue;
            }

            $ruleId = trim((string)(is_array($ruleRes['data'] ?? null) ? ($ruleRes['data']['id'] ?? '') : ''));
            try {
                db()->insert('tracking_forwarding_rules', [
                    'user_id'         => $userId,
                    'profile_id'      => $profileId,
                    'zernio_login_id' => $loginId,
                    'ad_account_id'   => $networkId !== '' ? $networkId : null,
                    'platform'        => $platform !== '' ? $platform : null,
                    'destination_id'  => $destinationId,
                    'rule_id'         => $ruleId !== '' ? $ruleId : null,
                    'status'          => 'active',
                ]);
            } catch (\Throwable $e) {
                error_log('ServerTrackingEngine: routing row insert failed: ' . $e->getMessage());
            }
            $report['turned_on'][] = $label;
        }

        $report['success'] = $report['errors'] === [];
        if ($report['success'] && $report['turned_on'] === [] && $report['skipped'] !== []) {
            $report['message'] = $report['message'] ?? 'Nothing new to turn on.';
        }
        return $report;
    }

    /** Confirmed (non-simulated) routing row for this login+network? */
    private static function hasConfirmedRoutingFor(int $userId, string $loginId, string $networkId): bool
    {
        try {
            $row = db()->fetchOne(
                "SELECT id FROM tracking_forwarding_rules
                  WHERE user_id = ? AND zernio_login_id = ?
                    AND (ad_account_id = ? OR (ad_account_id IS NULL AND (? = '')))
                    AND status = 'active' LIMIT 1",
                [$userId, $loginId, $networkId !== '' ? $networkId : null, $networkId]
            );
            return $row !== null && $row !== false && $row !== [];
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** First destination id found in a gateway payload (ad-account row or destinations list). */
    private static function firstDestinationId(array $payload): string
    {
        $candidates = [];
        if (is_array($payload['destinations'] ?? null)) {
            $candidates = $payload['destinations'];
        } elseif (is_array($payload['data'] ?? null)) {
            $candidates = $payload['data'];
        }
        foreach ($candidates as $candidate) {
            if (is_array($candidate)) {
                $id = trim((string)($candidate['id'] ?? ($candidate['destinationId'] ?? '')));
                if ($id !== '') {
                    return $id;
                }
            }
        }
        $picked = $payload['picked'] ?? null;
        if (is_array($picked) && !empty($picked['id'])) {
            return trim((string)$picked['id']);
        }
        if (is_scalar($picked) && trim((string)$picked) !== '') {
            return trim((string)$picked);
        }
        return '';
    }

    /**
     * KPI summary over this user's events (tracking dashboard §8.4).
     * Every figure derives from delivery_status — the worker's
     * gateway-written truth. 'accepted' = gateway_dispatched; of those,
     * 'unrouted' was stored by Zernio but has no forwarding rule yet and
     * is never presented as delivered to an ad account.
     *
     * @return array{total:int,accepted:int,unrouted:int,simulated:int,
     *   errors:int,queued:int,value_totals:array<string,float>,
     *   by_name:array<string,int>,by_day:array<string,int>}
     *   total = -1 signals "unavailable" (table missing) to the panel.
     */
    public static function kpiSummary(int $userId): array
    {
        $kpis = [
            'total' => 0, 'accepted' => 0, 'unrouted' => 0, 'simulated' => 0,
            'errors' => 0, 'queued' => 0, 'value_totals' => [], 'by_name' => [], 'by_day' => [],
        ];
        if ($userId <= 0) {
            return $kpis;
        }
        try {
            $rows = db()->fetchAll(
                "SELECT event_name, custom_data, delivery_status, meta_capi_status, created_at
                   FROM server_tracking_events WHERE user_id = ? ORDER BY id DESC LIMIT 2000",
                [$userId]
            );
        } catch (\Throwable $e) {
            $kpis['total'] = -1;
            return $kpis;
        }

        foreach ((array)$rows as $row) {
            $kpis['total']++;
            $status = trim((string)($row['delivery_status'] ?? '')) ?: (string)($row['meta_capi_status'] ?? '');
            if (str_starts_with($status, 'gateway_dispatched')) {
                $kpis['accepted']++;
                if ((str_contains($status, 'no routing yet') || str_contains($status, 'no ad-account routing'))) {
                    $kpis['unrouted']++;
                }
            } elseif ($status === 'simulated') {
                $kpis['simulated']++;
            } elseif (str_starts_with($status, 'error')) {
                $kpis['errors']++;
            } elseif ($status === 'queued' || $status === 'pending' || $status === '') {
                $kpis['queued']++;
            }
            $name = (string)($row['event_name'] ?? 'Event');
            $kpis['by_name'][$name] = ($kpis['by_name'][$name] ?? 0) + 1;
            $custom = json_decode((string)($row['custom_data'] ?? ''), true) ?: [];
            if (isset($custom['value']) && is_numeric($custom['value'])) {
                $currency = strtoupper(trim((string)($custom['currency'] ?? 'USD'))) ?: 'USD';
                $kpis['value_totals'][$currency] = ($kpis['value_totals'][$currency] ?? 0.0) + (float)$custom['value'];
            }
            $day = substr((string)($row['created_at'] ?? ''), 0, 10);
            if ($day !== '') {
                $kpis['by_day'][$day] = ($kpis['by_day'][$day] ?? 0) + 1;
            }
        }
        arsort($kpis['by_name']);
        ksort($kpis['by_day']);
        return $kpis;
    }

    /**
     * Confirmed forwarding rules this user turned on (for the tracking
     * dashboard's routing panel). Only gateway-confirmed rows live here —
     * simulated answers are never persisted.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function routingStatus(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            return db()->fetchAll(
                "SELECT * FROM tracking_forwarding_rules WHERE user_id = ? ORDER BY id DESC",
                [$userId]
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Map one gateway answer to the honest status string.
     *
     * The status text is what the operator sees in the conversion feed, so it
     * must name the REAL reason the gateway gave. A non-2xx answer carries
     * its explanation in the decoded body (`data.error`, `data.message`) or
     * in the raw payload — never a generic "unknown gateway answer".
     */
    private static function deriveStatus(array $res, bool &$simulated): string
    {
        if (!empty($res['data']['simulated'])) {
            $simulated = true;
            return 'simulated';
        }
        $code = (int)($res['status_code'] ?? 0);
        if ($code >= 200 && $code < 300) {
            return 'gateway_dispatched (' . $code . ')';
        }

        $data = is_array($res['data'] ?? null) ? $res['data'] : [];
        $candidates = [
            $data['message'] ?? null,
            $data['error'] ?? null,
            $res['error'] ?? null,
            $res['raw'] ?? null,
        ];
        $msg = '';
        foreach ($candidates as $candidate) {
            $candidate = is_scalar($candidate) ? trim((string)$candidate) : '';
            if ($candidate !== '') {
                $msg = $candidate;
                break;
            }
        }
        if ($msg === '') {
            $msg = 'no diagnostic returned by the gateway';
        }

        $msg = trim(strip_tags($msg));
        if ($code > 0) {
            return 'error (HTTP ' . $code . '): ' . mb_substr($msg, 0, 140);
        }
        return 'error: ' . mb_substr($msg, 0, 140);
    }

    private static function persistStatuses(int $rowId, array $result): void
    {
        try {
            $delivery = (string)($result['delivery'] ?? ($result['meta'] ?? ''));
            db()->update('server_tracking_events', [
                'meta_capi_status'     => $result['meta'],
                'tiktok_events_status' => $result['tiktok'],
                'delivery_status'      => $delivery,
            ], 'id = ?', [$rowId]);
        } catch (\Throwable $e) {
            error_log('ServerTrackingEngine status update failed: ' . $e->getMessage());
        }
    }

    /**
     * Generate HTML / JS Snippet for User's Website
     */
    public static function getTrackingSnippet(string $pixelToken): string
    {
        $endpoint = BASE_URL . '/api/v1/capi-bridge.php';
        return <<<HTML
<!-- Adsbooster.net Server-Side Conversion Routing Script (via Zernio Ads Engine) -->
<script>
!function(w,d,t,u){
  w.Adsbooster=w.Adsbooster||function(){(w.Adsbooster.q=w.Adsbooster.q||[]).push(arguments)};
  w.Adsbooster('init', '{$pixelToken}');
  w.Adsbooster('track', 'PageView');
  var s=d.createElement(t);s.async=1;s.src=u;
  var f=d.getElementsByTagName(t)[0];f.parentNode.insertBefore(s,f);
}(window,document,'script','{$endpoint}?js=1');
</script>
<!-- End Adsbooster Tracking -->
HTML;
    }
}
