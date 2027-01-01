<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ai_autopilot.php';

/**
 * Auto-post must never schedule from sandbox metrics: with the gateway
 * in sandbox mode the pass returns before any AI call, so no new
 * scheduled_posts row and no AI credits are touched.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class AiAutopilotAutoPostSandboxTest extends TestCase
{
    private int $userId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'autopost_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Auto Post Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 50,
        ]);
        db()->insert('ai_autopilot_configs', [
            'user_id' => $this->userId,
            'is_enabled' => 1,
            'auto_post_enabled' => 1,
            'target_cpa_usd' => 50,
            'target_roas' => 3,
            'min_spend_before_kill_usd' => 50,
        ]);
        for ($i = 0; $i < 4; $i++) {
            db()->insert('scheduled_posts', [
                'user_id' => $this->userId,
                'platform' => 'instagram',
                'caption' => 'Winning caption candidate ' . $i,
                'status' => 'published',
                'gateway_post_id' => 'zern_post_ap_' . $i . '_' . bin2hex(random_bytes(3)),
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

    public function testSandboxSchedulesNothingAndSpendsNoCredits(): void
    {
        $before = (int)(db()->fetchOne('SELECT COUNT(*) AS c FROM scheduled_posts WHERE user_id = ?', [$this->userId])['c'] ?? 0);
        $actions = AiAutopilot::evaluateUser($this->userId);
        $autoPosts = array_filter($actions, static fn ($a): bool => str_contains((string)($a['verdict'] ?? ''), 'AUTOPOST'));
        $this->assertSame([], array_values($autoPosts));

        $after = (int)(db()->fetchOne('SELECT COUNT(*) AS c FROM scheduled_posts WHERE user_id = ?', [$this->userId])['c'] ?? 0);
        $this->assertSame($before, $after);

        $credits = (int)(db()->fetchOne('SELECT ai_credits FROM users WHERE id = ?', [$this->userId])['ai_credits'] ?? -1);
        $this->assertSame(50, $credits);
    }
}
