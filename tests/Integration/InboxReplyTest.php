<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * §7F slice 2 handler contract: zernio_inbox_reply must refuse accounts
 * that do not belong to the queue owner (permanent), and in sandbox mode
 * (placeholder key in the test DB) must hold as SIMULATED instead of
 * claiming a send. Live-send verification needs a real key + connected
 * account — deliberately not faked here.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class InboxReplyTest extends TestCase
{
    private int $userId;
    private int $otherUserId;
    private int $accountRowId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'inboxreply_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Inbox Reply Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->otherUserId = (int)db()->insert('users', [
            'email' => 'inboxreply_other_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Other Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->accountRowId = (int)db()->insert('connected_accounts', [
            'user_id' => $this->userId,
            'gateway_provider' => 'zernio',
            'account_type' => 'organic_profile',
            'platform_name' => 'instagram',
            'external_account_id' => 'reply_acct_1',
            'display_name' => 'Reply Brand',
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
        db()->delete('connected_accounts', 'id = ?', [$this->accountRowId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->otherUserId]);
        parent::tearDown();
    }

    private function invokeReply(array $payload): \Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioInboxReply'); // accessible by default since PHP 8.1
        try {
            $m->invoke(null, $payload, static function (): void {});
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail('handler should have thrown');
    }

    public function testForeignAccountIsRefusedPermanently(): void
    {
        $e = $this->invokeReply([
            'user_id' => $this->otherUserId,
            'conversation_id' => 'conv_1',
            'platform_account_id' => 'reply_acct_1',
            'message' => 'hello',
            'inbox_message_id' => 0,
        ]);
        $this->assertStringContainsString('does not belong', $e->getMessage());
    }

    public function testSandboxReplyIsHeldNotClaimedSent(): void
    {
        $e = $this->invokeReply([
            'user_id' => $this->userId,
            'conversation_id' => 'conv_1',
            'platform_account_id' => 'reply_acct_1',
            'message' => 'hello',
            'inbox_message_id' => 0,
        ]);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }
}
