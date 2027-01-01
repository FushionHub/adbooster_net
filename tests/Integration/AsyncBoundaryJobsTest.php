<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * Async-boundary closure: the three former synchronous handler mutations
 * now run only in worker handlers, with ownership re-verified and
 * simulated answers HELD (never claimed applied).
 */
#[RequiresPhpExtension('pdo_mysql')]
final class AsyncBoundaryJobsTest extends TestCase
{
    private int $userId;
    private int $otherUserId;
    private int $adminId;
    private int $postId;
    private int $accountRowId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $mk = static fn (string $prefix, string $role = 'user'): int => (int)db()->insert('users', [
            'email' => $prefix . '_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Boundary Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0, 'role' => $role,
        ]);
        $this->userId = $mk('boundary');
        $this->otherUserId = $mk('boundary_other');
        $this->adminId = $mk('boundary_admin', 'admin');
        $this->postId = (int)db()->insert('scheduled_posts', [
            'user_id' => $this->userId, 'platform' => 'instagram',
            'caption' => 'Original caption', 'status' => 'published',
            'gateway_post_id' => 'zern_post_boundary_1',
        ]);
        $this->accountRowId = (int)db()->insert('connected_accounts', [
            'user_id' => $this->userId, 'gateway_provider' => 'zernio',
            'account_type' => 'organic_profile', 'platform_name' => 'instagram',
            'external_account_id' => 'boundary_acct_1', 'display_name' => 'Boundary Brand',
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
        db()->delete('audit_logs', 'user_id IN (?, ?, ?)', [$this->userId, $this->otherUserId, $this->adminId]);
        db()->delete('scheduled_posts', 'id = ?', [$this->postId]);
        db()->delete('connected_accounts', 'id = ?', [$this->accountRowId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->otherUserId]);
        db()->delete('users', 'id = ?', [$this->adminId]);
        parent::tearDown();
    }

    private function invoke(string $method, array $payload): \Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, $method); // accessible by default since PHP 8.1
        try {
            $m->invoke(null, $payload, static function (): void {});
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail("{$method} should have thrown");
    }

    public function testEditPostForeignOwnerRefusedAndCaptionUnchanged(): void
    {
        $e = $this->invoke('handleOrganicEditPost', [
            'user_id' => $this->otherUserId, 'post_id' => $this->postId,
            'account_id' => 'boundary_acct_1', 'content' => 'Hacked caption',
        ]);
        $this->assertStringContainsString('does not belong', $e->getMessage());
        $row = db()->fetchOne('SELECT caption FROM scheduled_posts WHERE id = ?', [$this->postId]);
        $this->assertSame('Original caption', $row['caption']);
    }

    public function testEditPostSandboxHeldAndCaptionUnchanged(): void
    {
        $e = $this->invoke('handleOrganicEditPost', [
            'user_id' => $this->userId, 'post_id' => $this->postId,
            'account_id' => 'boundary_acct_1', 'content' => 'New caption',
        ]);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
        $row = db()->fetchOne('SELECT caption FROM scheduled_posts WHERE id = ?', [$this->postId]);
        $this->assertSame('Original caption', $row['caption']);
    }

    public function testWebhookSubscriptionNonAdminRefused(): void
    {
        $e = $this->invoke('handleZernioWebhookSubscription', [
            'user_id' => $this->userId, 'op' => 'create',
            'name' => 'x', 'receiver_url' => 'https://example.test/hook', 'events' => [],
        ]);
        $this->assertStringContainsString('not an active admin', $e->getMessage());
    }

    public function testWebhookSubscriptionSandboxHeldForAdmin(): void
    {
        $e = $this->invoke('handleZernioWebhookSubscription', [
            'user_id' => $this->adminId, 'op' => 'create',
            'name' => 'x', 'receiver_url' => 'https://example.test/hook', 'events' => ['post.published'],
        ]);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }

    public function testTrackingRoutingSandboxHeld(): void
    {
        $e = $this->invoke('handleTrackingRoutingEnable', ['user_id' => $this->userId]);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }
}
