<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * Truncated webhook handling: dataTruncated=true payloads must NOT be
 * applied from their id/type stub. In sandbox the refetch is simulated,
 * so the event is skipped with an honest note and no state changes.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class WebhookTruncatedTest extends TestCase
{
    private int $userId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'trunc_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Truncated Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        db()->insert('connected_accounts', [
            'user_id' => $this->userId, 'gateway_provider' => 'zernio',
            'account_type' => 'organic_profile', 'platform_name' => 'instagram',
            'external_account_id' => 'trunc_acct_1', 'display_name' => 'Trunc Brand',
            'status' => 'connected',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        db()->delete('zernio_webhook_events', "event_id LIKE 'evt_trunc_%'");
        db()->delete('connected_accounts', 'user_id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        parent::tearDown();
    }

    public function testTruncatedAccountEventIsSkippedNotApplied(): void
    {
        $eventId = 'evt_trunc_' . bin2hex(random_bytes(6));
        $envelope = [
            'id' => $eventId,
            'type' => 'account.disconnected',
            'apiVersion' => 2,
            'dataTruncated' => true,
            'data' => [
                'account' => ['id' => 'trunc_acct_1', 'platform' => 'instagram'],
                'object' => ['id' => 'trunc_acct_1', 'type' => 'account'],
            ],
        ];
        db()->insert('zernio_webhook_events', [
            'event_id' => $eventId, 'type' => 'account.disconnected',
            'payload' => json_encode($envelope), 'status' => 'received',
        ]);

        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioWebhookEvent'); // accessible by default since PHP 8.1
        $m->invoke(null, ['event_id' => $eventId], static function (): void {});

        $event = db()->fetchOne('SELECT status, processing_note FROM zernio_webhook_events WHERE event_id = ?', [$eventId]);
        $this->assertSame('skipped', $event['status']);
        $this->assertStringContainsString('truncated', (string)$event['processing_note']);

        // Partial state must not have been applied: account stays connected.
        $acct = db()->fetchOne("SELECT status FROM connected_accounts WHERE external_account_id = 'trunc_acct_1'");
        $this->assertSame('connected', $acct['status']);
    }
}
