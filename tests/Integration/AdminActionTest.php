<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

/**
 * Audit A1-A4: formerly synchronous admin mutations now run as worker
 * jobs (zernio_admin_action). In sandbox every op must be a SIMULATED
 * hold — nothing persisted, nothing created — and foreign-owner edit
 * jobs are refused.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class AdminActionTest extends TestCase
{
    private int $userId;
    private int $otherUserId;
    private int $postId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'adm_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Admin Action Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->otherUserId = (int)db()->insert('users', [
            'email' => 'adm_other_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Admin Action Other', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->postId = (int)db()->insert('scheduled_posts', [
            'user_id' => $this->userId,
            'platform' => 'facebook',
            'caption' => 'Original published caption',
            'status' => 'published',
            'gateway_post_id' => 'zern_post_admin_1',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        db()->delete('scheduled_posts', 'id = ?', [$this->postId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->otherUserId]);
        parent::tearDown();
    }

    private function invoke(array $payload): ?\Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioAdminAction');
        try {
            $m->invoke(null, $payload, static function (): void {});
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    public function testJobTypeRegistered(): void
    {
        $this->assertContains('zernio_admin_action', AsyncQueue::JOB_TYPES);
    }

    public function testSandboxEditPostHeldAndCaptionUntouched(): void
    {
        $e = $this->invoke([
            'op' => 'edit_post', 'user_id' => $this->userId, 'post_id' => $this->postId,
            'gateway_post_id' => 'zern_post_admin_1', 'platform' => 'facebook',
            'account_id' => 'acct_1', 'content' => 'Edited caption',
        ]);
        $this->assertNotNull($e);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
        $row = db()->fetchOne("SELECT caption FROM scheduled_posts WHERE id = ?", [$this->postId]);
        $this->assertSame('Original published caption', $row['caption'] ?? null);
    }

    public function testForeignOwnerEditRefused(): void
    {
        $e = $this->invoke([
            'op' => 'edit_post', 'user_id' => $this->otherUserId, 'post_id' => $this->postId,
            'gateway_post_id' => 'zern_post_admin_1', 'platform' => 'facebook',
            'account_id' => 'acct_1', 'content' => 'Hijacked',
        ]);
        $this->assertNotNull($e);
        $this->assertStringContainsString('does not belong', $e->getMessage());
    }

    public function testSandboxWebhookCreateHeld(): void
    {
        $e = $this->invoke([
            'op' => 'create_webhook', 'user_id' => $this->userId,
            'name' => 'Test', 'url' => 'https://example.com/hook', 'events' => ['post.published'],
        ]);
        $this->assertNotNull($e);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }

    public function testSandboxProvisionProfileHeld(): void
    {
        $e = $this->invoke([
            'op' => 'provision_profile', 'user_id' => $this->userId, 'journey' => 'organic', 'client_id' => null,
        ]);
        $this->assertNotNull($e);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }

    public function testSandboxRoutingEnableHeld(): void
    {
        $e = $this->invoke(['op' => 'enable_routing', 'user_id' => $this->userId]);
        $this->assertNotNull($e);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }
}
