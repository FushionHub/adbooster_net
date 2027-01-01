<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
// NOTE: api/v1/bootstrap.php is intentionally NOT included here — it
// authenticates + exits at include time. This test pins the storage
// contract the gate uses; source-level wiring is pinned in
// ApiIdempotencySourceTest (Unit).

/**
 * Inbound Idempotency-Key storage contract: first response is stored
 * against (key_id, key) and replays; reservations are unique per key.
 * Exercises the same helpers bootstrap uses (via direct DB rows shaped
 * exactly as apiIdempotencyGate/jsonResponse write them).
 */
#[RequiresPhpExtension('pdo_mysql')]
final class ApiIdempotencyTest extends TestCase
{
    private int $userId;
    private int $keyId;
    private string $idemKey;

    protected function setUp(): void
    {
        $this->userId = (int)db()->insert('users', [
            'email' => 'idem_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Idempotency Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->keyId = (int)db()->insert('api_keys', [
            'user_id' => $this->userId,
            'key_hash' => hash('sha256', 'testkey_' . bin2hex(random_bytes(8))),
            'key_prefix' => 'adsb_test',
            'status' => 'active',
        ]);
        $this->idemKey = 'test-idem-' . bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        db()->delete('api_idempotency_keys', 'key_id = ?', [$this->keyId]);
        db()->delete('api_keys', 'id = ?', [$this->keyId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        parent::tearDown();
    }

    public function testReservationStoresAndReplaysResponse(): void
    {
        $body = json_encode(['success' => true, 'campaign_id' => 42], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $rowId = db()->insert('api_idempotency_keys', [
            'key_id' => $this->keyId, 'idem_key' => $this->idemKey,
            'response_code' => 202, 'response_body' => $body,
        ]);

        $row = db()->fetchOne(
            'SELECT response_code, response_body FROM api_idempotency_keys WHERE key_id = ? AND idem_key = ?',
            [$this->keyId, $this->idemKey]
        );
        $this->assertNotNull($row);
        $this->assertSame(202, (int)$row['response_code']);
        $this->assertSame($body, (string)$row['response_body']);
        $this->assertGreaterThan(0, $rowId);
    }

    public function testDuplicateReservationViolatesUniqueKey(): void
    {
        db()->insert('api_idempotency_keys', ['key_id' => $this->keyId, 'idem_key' => $this->idemKey]);
        $this->expectException(\PDOException::class);
        db()->insert('api_idempotency_keys', ['key_id' => $this->keyId, 'idem_key' => $this->idemKey]);
    }
}
