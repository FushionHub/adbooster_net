<?php declare(strict_types=1);

/**
 * Zernio Inbound Webhook Receiver (V2, Standard Webhooks contract)
 * Adsbooster.net REST API surface — signature is the authentication.
 *
 * Contract (docs.zernio.com/webhooks, verified 2026-12):
 *  - POST with JSON body; headers `webhook-id`, `webhook-timestamp`,
 *    `webhook-signature` ("v1," + base64 HMAC-SHA256 of
 *    "{id}.{timestamp}.{raw body}" with the whsec_ secret's DECODED bytes).
 *  - The same event id can be delivered repeatedly (retries and
 *    redeliveries): the event id is stored in a UNIQUE index BEFORE any
 *    processing; duplicates answer 200 without re-applying.
 *  - Answer 2xx within 5 s. State changes are applied by the async worker
 *    (job `zernio_webhook_event`), never in this request loop.
 *  - A bad signature or stale timestamp answers 400 so Zernio dead-letters
 *    instead of retrying a request that will never verify.
 */

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/zernio_webhook.php';

header('Content-Type: application/json; charset=utf-8');

$reply = static function (int $status, array $body): never {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Allow: POST');
    $reply(405, ['success' => false, 'error' => 'POST only.']);
}

// 1. Signing secret must exist — without it nothing can be verified and the
//    request must fail CLOSED (never process unsigned payloads).
$secret = ZernioWebhook::resolveSecret();
if ($secret === '') {
    error_log('zernio-webhook: no signing secret configured (ZERNIO_WEBHOOK_SECRET) — delivery rejected.');
    $reply(500, ['success' => false, 'error' => 'Webhook receiver is not configured.']);
}

// 2. Size guard (v2 truncates ~125 KB deliveries; allow headroom, refuse monsters).
$raw = file_get_contents('php://input') ?: '';
if ($raw === '' || strlen($raw) > 512 * 1024) {
    $reply(400, ['success' => false, 'error' => 'Invalid payload size.']);
}

// 3. Signature + freshness (±300 s) — timing-safe inside verifySignature().
$webhookId  = trim((string)($_SERVER['HTTP_WEBHOOK_ID'] ?? ''));
$timestamp  = trim((string)($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? ''));
$signature  = trim((string)($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''));

if (!ZernioWebhook::verifySignature($secret, $webhookId, $timestamp, $raw, $signature)) {
    error_log('zernio-webhook: signature verification failed (event ' . mb_substr($webhookId, 0, 40) . ').');
    $reply(400, ['success' => false, 'error' => 'Invalid signature.']);
}
if (!ZernioWebhook::isFresh($timestamp)) {
    error_log('zernio-webhook: stale delivery (event ' . mb_substr($webhookId, 0, 40) . ') — timestamp outside ±300 s.');
    $reply(400, ['success' => false, 'error' => 'Stale delivery.']);
}

// 4. Envelope must name the event.
$event = json_decode($raw, true);
if (!is_array($event) || !isset($event['id'], $event['type']) || !is_string($event['id']) || !is_string($event['type'])) {
    $reply(400, ['success' => false, 'error' => 'Malformed event envelope.']);
}
$eventId = substr(trim($event['id']), 0, 191);
$type    = substr(trim($event['type']), 0, 100);
if ($eventId === '' || $type === '') {
    $reply(400, ['success' => false, 'error' => 'Malformed event envelope.']);
}

// 5. Idempotency BEFORE processing: the UNIQUE event_id makes retries and
//    redeliveries no-ops. A duplicate answers 200 (Zernio stops retrying) —
//    but if the stored event has NEVER been processed (still 'received',
//    e.g. its queue job was lost), the re-delivery re-arms the worker job
//    (pushSuperseding is idempotent) instead of letting it sit forever.
require_once __DIR__ . '/../../modules/AsyncQueue.php';

$enqueue = static function (string $eventId): bool {
    $systemUser = db()->fetchOne(
        "SELECT id FROM users WHERE role IN ('superadmin','admin') ORDER BY id ASC LIMIT 1"
    );
    if (!$systemUser) {
        $systemUser = db()->fetchOne("SELECT id FROM users ORDER BY id ASC LIMIT 1");
    }
    if (!$systemUser) {
        // No platform user to own processing (fresh install): the event row
        // stays 'received' — never lost, retried on the next delivery.
        error_log('zernio-webhook: event ' . $eventId . ' stored but no platform user exists to own processing.');
        return false;
    }
    // async_job_queue carries an FK on users.id; the lowest admin owns the
    // platform-level webhook config, so the job is attributed there.
    AsyncQueue::pushSuperseding(
        (int)$systemUser['id'],
        'zernio_webhook_event',
        ['event_id' => $eventId],
        date('Y-m-d H:i:s'),
        'webhook-event:' . $eventId
    );
    return true;
};

try {
    db()->insert('zernio_webhook_events', [
        'event_id' => $eventId,
        'type'     => $type,
        'payload'  => $raw,
        'status'   => 'received',
    ]);
    $queued = $enqueue($eventId);
    $reply(200, ['success' => true, 'received' => true, 'queued' => $queued, 'event_id' => $eventId, 'handled' => ZernioWebhook::isHandled($type)]);
} catch (\Throwable $e) {
    // Unique-key conflict ⇒ already stored by a previous attempt.
    try {
        $existing = db()->fetchOne(
            "SELECT status FROM zernio_webhook_events WHERE event_id = ?",
            [$eventId]
        );
        $queued = false;
        if ($existing && (string)$existing['status'] === 'received') {
            $queued = $enqueue($eventId);
        }
        $reply(200, ['success' => true, 'duplicate' => true, 'queued' => $queued, 'event_id' => $eventId]);
    } catch (\Throwable $e2) {
        error_log('zernio-webhook: duplicate handling failed for ' . $eventId . ': ' . $e2->getMessage());
        $reply(200, ['success' => true, 'duplicate' => true, 'queued' => false, 'event_id' => $eventId]);
    }
}
