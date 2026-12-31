<?php declare(strict_types=1);

/**
 * Zernio inbound webhook support (V2, Standard Webhooks contract).
 *
 * Verified against docs.zernio.com/webhooks (2026-12):
 *  - Delivery headers: `webhook-id` (the event id — dedupe on it),
 *    `webhook-timestamp` (unix seconds of THIS attempt) and
 *    `webhook-signature` = "v1," + base64(HMAC-SHA256) over the raw bytes
 *    of "{webhook-id}.{webhook-timestamp}.{raw body}".
 *  - The signing key is the webhook secret: `whsec_`-prefixed secrets are
 *    base64 — the HMAC key is the DECODED bytes, not the secret text. Any
 *    other secret signs as its UTF-8 bytes.
 *  - Reject attempts older/newer than ±5 minutes (300 s).
 *  - The same event id can arrive many times (retries/redeliveries): the
 *    receiver must store the id in a UNIQUE index BEFORE processing and
 *    skip duplicates.
 *  - Answer 2xx within 5 s; process on a background worker.
 *
 * Pure functions only (no DB, no gateway calls) so the signature contract
 * is unit-testable without credentials.
 */

final class ZernioWebhook
{
    /** Delivery-freshness tolerance in seconds (docs: reject >±5 min). */
    public const FRESHNESS_SECONDS = 300;

    /**
     * Verify a Standard Webhooks v1 signature.
     *
     * @param string $secret           The webhook secret (whsec_… or plain text).
     * @param string $webhookId        `webhook-id` header (also the event id).
     * @param string $timestamp        `webhook-timestamp` header (unix seconds).
     * @param string $rawBody          The EXACT raw request bytes — never a re-encoded copy.
     * @param string $signatureHeader  `webhook-signature` header: "v1,<b64>" — possibly
     *                                  several signatures separated by spaces.
     */
    public static function verifySignature(
        string $secret,
        string $webhookId,
        string $timestamp,
        string $rawBody,
        string $signatureHeader
    ): bool {
        if ($secret === '' || $webhookId === '' || $timestamp === '' || $signatureHeader === '') {
            return false;
        }

        // whsec_ secrets are base64: the HMAC key is the decoded bytes.
        if (str_starts_with($secret, 'whsec_')) {
            $decoded = base64_decode(substr($secret, 6), true);
            if ($decoded === false || $decoded === '') {
                return false;
            }
            $key = $decoded;
        } else {
            $key = $secret; // plain-text secret signs as its UTF-8 bytes
        }

        $signedContent = $webhookId . '.' . $timestamp . '.' . $rawBody;
        $expected = hash_hmac('sha256', $signedContent, $key, true);

        foreach (explode(' ', trim($signatureHeader)) as $part) {
            $part = preg_replace('~^v1,~', '', trim($part));
            if ($part === '' || $part === null) {
                continue;
            }
            $received = base64_decode($part, true);
            if ($received === false || strlen($received) !== strlen($expected)) {
                continue;
            }
            if (hash_equals($expected, $received)) {
                return true;
            }
        }
        return false;
    }

    /** True when the delivery timestamp is within the freshness window. */
    public static function isFresh(string $timestamp, int $now = 0, int $tolerance = self::FRESHNESS_SECONDS): bool
    {
        if ($timestamp === '' || !ctype_digit($timestamp)) {
            return false;
        }
        $now = $now > 0 ? $now : time();
        return abs($now - (int)$timestamp) <= $tolerance;
    }

    /**
     * Resolve the stored signing secret through the project credential chain:
     * constant → environment → config/keys.local.php → site_settings.
     * Never logged, never rendered after creation.
     */
    public static function resolveSecret(): string
    {
        if (defined('ZERNIO_WEBHOOK_SECRET') && ZERNIO_WEBHOOK_SECRET !== '') {
            return (string)ZERNIO_WEBHOOK_SECRET;
        }
        $env = getenv('ZERNIO_WEBHOOK_SECRET');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $keysFile = __DIR__ . '/../config/keys.local.php';
        if (is_file($keysFile)) {
            try {
                $keys = require $keysFile;
                if (is_array($keys) && !empty($keys['zernio_webhook_secret'])) {
                    return (string)$keys['zernio_webhook_secret'];
                }
            } catch (\Throwable $e) {
                // fall through to site_settings
            }
        }
        try {
            // Encrypted-at-rest layer (§6) before the legacy plaintext row.
            $cipherFile = __DIR__ . '/config_cipher.php';
            if (is_file($cipherFile)) {
                require_once $cipherFile;
                if (function_exists('config_secret_get')) {
                    $encrypted = config_secret_get('zernio_webhook_secret');
                    if ($encrypted !== null && $encrypted !== '') {
                        return $encrypted;
                    }
                }
            }
            $stored = get_setting('zernio_webhook_secret', '');
            if (is_string($stored) && $stored !== '') {
                return $stored;
            }
        } catch (\Throwable $e) {
            // DB unavailable — no secret, verification will fail closed.
        }
        return '';
    }

    /**
     * The event families this receiver applies to local state, with the
     * action each maps to (pure — used by the worker and testable).
     *
     * @return array<string,string> type → human action
     */
    public static function handledActions(): array
    {
        return [
            'post.published'             => 'Mark the Adsbooster row published',
            'post.platform.published'    => 'Mark the Adsbooster row published',
            'post.failed'                => 'Mark the Adsbooster row failed (with the platform reason)',
            'post.platform.failed'       => 'Mark the Adsbooster row failed (with the platform reason)',
            'post.platform.deleted'      => 'Notify the owner the platform deleted the post',
            'account.connected'          => 'Mark the connected account connected',
            'account.recovered'          => 'Mark the connected account connected',
            'account.disconnected'       => 'Mark the connected account disconnected',
            'account.restricted'         => 'Flag the connected account as errored',
            // Unified inbox (§7F, documented webhook families): stored by
            // the worker into social_inbox_messages; comment.received also
            // runs keyword rules -> comment-to-DM private reply job.
            'comment.received'           => 'Store inbound comment (keyword rules may enqueue a DM reply)',
            'comment.updated'            => 'Update the stored inbound comment text',
            'comment.deleted'            => 'Close the stored inbound comment row',
            'mention.received'           => 'Store inbound mention',
            'conversation.started'       => 'Store conversation-start message',
            'message.received'           => 'Store inbound DM message',
        ];
    }

    /** True when the type is applied to local state by the worker. */
    public static function isHandled(string $type): bool
    {
        return isset(self::handledActions()[$type]);
    }
}
