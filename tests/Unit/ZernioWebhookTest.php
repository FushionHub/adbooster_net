<?php declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use ZernioWebhook;

/**
 * Zernio inbound-webhook signature contract (modules/zernio_webhook.php).
 *
 * The receiver MUST fail closed: a delivery is applied only when the
 * Standard Webhooks signature verifies with the whsec_ secret's DECODED
 * bytes over "{id}.{timestamp}.{raw body}", inside the ±300 s window, and
 * every check refuses empty/malformed input instead of guessing.
 */
final class ZernioWebhookTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/zernio_webhook.php';
    }

    /** Build a whsec_ secret + a valid v1 signature exactly as the docs do. */
    private function signedRequest(string $rawBody, int $timestamp): array
    {
        $keyBytes = random_bytes(32);
        $secret = 'whsec_' . base64_encode($keyBytes);
        $eventId = 'evt_' . bin2hex(random_bytes(8));
        $expected = base64_encode(hash_hmac('sha256', $eventId . '.' . $timestamp . '.' . $rawBody, $keyBytes, true));
        return [$secret, $eventId, 'v1,' . $expected];
    }

    public function testWhsecSignatureVerifies(): void
    {
        $rawBody = '{"id":"evt_x","type":"post.published","apiVersion":2,"data":{"object":{"id":"p1"}}}';
        $timestamp = (string)time();
        [$secret, $eventId, $signature] = $this->signedRequest($rawBody, (int)$timestamp);

        self::assertTrue(ZernioWebhook::verifySignature($secret, $eventId, $timestamp, $rawBody, $signature));
    }

    public function testTamperedBodyIsRefused(): void
    {
        $rawBody = '{"id":"evt_x","type":"post.published"}';
        $timestamp = (string)time();
        [$secret, $eventId, $signature] = $this->signedRequest($rawBody, (int)$timestamp);

        $tampered = str_replace('post.published', 'post.published", "injected":1', $rawBody);
        self::assertFalse(ZernioWebhook::verifySignature($secret, $eventId, $timestamp, $tampered, $signature));
    }

    public function testWrongKeyIsRefused(): void
    {
        $rawBody = '{"id":"evt_x","type":"post.failed"}';
        $timestamp = (string)time();
        [$secret, $eventId, $signature] = $this->signedRequest($rawBody, (int)$timestamp);
        [$otherSecret] = $this->signedRequest($rawBody, (int)$timestamp);

        self::assertFalse(ZernioWebhook::verifySignature($otherSecret, $eventId, $timestamp, $rawBody, $signature));
    }

    public function testSpaceSeparatedSignatureListVerifiesOnAnyMember(): void
    {
        $rawBody = '{"id":"evt_x","type":"account.disconnected"}';
        $timestamp = (string)time();
        [$secret, $eventId, $signature] = $this->signedRequest($rawBody, (int)$timestamp);
        [, , $otherSig] = $this->signedRequest($rawBody, (int)$timestamp);

        $list = 'v1,' . substr($otherSig, 3) . ' ' . $signature; // first one wrong, second right
        self::assertTrue(ZernioWebhook::verifySignature($secret, $eventId, $timestamp, $rawBody, $list));
    }

    public function testPlainSecretSignsAsUtf8Bytes(): void
    {
        $rawBody = '{"id":"evt_x","type":"webhook.test"}';
        $timestamp = (string)time();
        $plainSecret = 'not-a-whsec-just-text';
        $eventId = 'evt_plain';
        $signature = 'v1,' . base64_encode(hash_hmac('sha256', $eventId . '.' . $timestamp . '.' . $rawBody, $plainSecret, true));

        self::assertTrue(ZernioWebhook::verifySignature($plainSecret, $eventId, $timestamp, $rawBody, $signature));
    }

    public function testEmptyAndMalformedInputsFailClosed(): void
    {
        $rawBody = '{}';
        $ts = (string)time();
        [$secret, $eventId, $signature] = $this->signedRequest($rawBody, (int)$ts);

        self::assertFalse(ZernioWebhook::verifySignature('', $eventId, $ts, $rawBody, $signature));
        self::assertFalse(ZernioWebhook::verifySignature($secret, '', $ts, $rawBody, $signature));
        self::assertFalse(ZernioWebhook::verifySignature($secret, $eventId, '', $rawBody, $signature));
        self::assertFalse(ZernioWebhook::verifySignature($secret, $eventId, $ts, $rawBody, ''));
        // Invalid base64 / non-v1 garbage must never verify.
        self::assertFalse(ZernioWebhook::verifySignature($secret, $eventId, $ts, $rawBody, 'v1,%%%not-base64%%%'));
        self::assertFalse(ZernioWebhook::verifySignature($secret, $eventId, $ts, $rawBody, 'plain-garbage'));
        // Malformed whsec_ (bad base64 payload) fails closed.
        self::assertFalse(ZernioWebhook::verifySignature('whsec_%%%', $eventId, $ts, $rawBody, $signature));
    }

    public function testFreshnessWindow(): void
    {
        $now = 1_800_000_000;
        self::assertTrue(ZernioWebhook::isFresh((string)($now - 299), $now));
        self::assertTrue(ZernioWebhook::isFresh((string)($now + 300), $now));
        self::assertFalse(ZernioWebhook::isFresh((string)($now - 301), $now));
        self::assertFalse(ZernioWebhook::isFresh('abc', $now));
        self::assertFalse(ZernioWebhook::isFresh('', $now));
    }

    public function testHandledEventFamilies(): void
    {
        self::assertTrue(ZernioWebhook::isHandled('post.published'));
        self::assertTrue(ZernioWebhook::isHandled('post.platform.failed'));
        self::assertTrue(ZernioWebhook::isHandled('account.recovered'));
        // Inbox families entered scope with master prompt §7F (unified
        // inbox + comment-to-DM): they are now applied by the worker.
        self::assertTrue(ZernioWebhook::isHandled('message.received'));
        self::assertTrue(ZernioWebhook::isHandled('comment.received'));
        self::assertTrue(ZernioWebhook::isHandled('comment.deleted'));
        self::assertFalse(ZernioWebhook::isHandled(''));
    }
}
