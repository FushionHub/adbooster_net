<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ai_autopilot.php';

/**
 * Auto-boost pass must never fire in sandbox mode: with a placeholder
 * key there are no trustworthy engagement metrics, so evaluateUser()
 * queues nothing and writes no boost audit rows.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class AiAutopilotBoostSandboxTest extends TestCase
{
    private int $userId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'boostauto_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Boost Auto Tester', 'status' => 'active', 'ad_credits' => 100000, 'ai_credits' => 0,
        ]);
        db()->insert('ai_autopilot_configs', [
            'user_id' => $this->userId,
            'is_enabled' => 1,
            'auto_boost_organic' => 1,
            'auto_boost_budget_usd' => 20,
            'target_cpa_usd' => 50,
            'target_roas' => 3,
            'min_spend_before_kill_usd' => 50,
        ]);
        for ($i = 0; $i < 4; $i++) {
            db()->insert('scheduled_posts', [
                'user_id' => $this->userId,
                'platform' => 'instagram',
                'caption' => 'Boost candidate ' . $i,
                'status' => 'published',
                'gateway_post_id' => 'zern_post_boost_' . $i . '_' . bin2hex(random_bytes(3)),
            ]);
        }
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        db()->delete('async_job_queue', 'user_id = ?', [$this->userId]);
        db()->delete('audit_logs', 'user_id = ?', [$this->userId]);
        db()->delete('ai_media_buyer_logs', 'user_id = ?', [$this->userId]);
        db()->delete('scheduled_posts', 'user_id = ?', [$this->userId]);
        db()->delete('ai_autopilot_configs', 'user_id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        parent::tearDown();
    }

    public function testSandboxQueuesNoBoost(): void
    {
        $actions = AiAutopilot::evaluateUser($this->userId);
        $boostActions = array_filter($actions, static fn ($a): bool => str_contains((string)($a['verdict'] ?? ''), 'BOOST'));
        $this->assertSame([], array_values($boostActions));

        $job = db()->fetchOne(
            "SELECT id FROM async_job_queue WHERE user_id = ? AND job_type = 'zernio_boost_post'",
            [$this->userId]
        );
        $this->assertNull($job);
    }
}
