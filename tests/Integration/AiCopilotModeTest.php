<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ai_autopilot.php';

/**
 * Co-Pilot mode: a KILL-verdict copilot campaign produces a proposal
 * (audit + notification) and queues NOTHING; approval queues the same
 * worker job Auto-Pilot would have and closes the proposal. Also pins
 * the per-campaign SCALE cooldown.
 */
#[CoversClass(AiAutopilot::class)]
#[RequiresPhpExtension('pdo_mysql')]
final class AiCopilotModeTest extends TestCase
{
    private int $userId;
    private int $campaignId;

    protected function setUp(): void
    {
        $this->userId = (int)db()->insert('users', [
            'email' => 'copilot_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Copilot Tester', 'status' => 'active',
            'ad_credits' => 10000000, 'ai_credits' => 0,
        ]);
        $this->campaignId = (int)db()->insert('ad_campaigns', [
            'user_id' => $this->userId, 'campaign_name' => 'Copilot Fixture',
            'campaign_type' => 'meta', 'status' => 'active', 'budget_amount' => 10000,
            'budget_type' => 'daily', 'execution_mode' => 'copilot',
            'zernio_campaign_id' => 'zr_copilot_' . bin2hex(random_bytes(4)),
        ]);
        db()->insert('campaign_metrics_daily', [
            'campaign_id' => $this->campaignId, 'date' => date('Y-m-d'), 'variant_id' => null,
            'impressions' => 1000, 'clicks' => 50, 'spend' => 100, 'conversions' => 1,
            'ctr' => 5, 'cpc' => 2, 'revenue' => 400,
        ]);
        db()->insert('ai_autopilot_configs', [
            'user_id' => $this->userId, 'is_enabled' => 1,
            'max_daily_budget_usd' => 1000, 'target_cpa_usd' => 50, 'target_roas' => 3,
            'min_spend_before_kill_usd' => 50, 'max_scale_step_pct' => 25,
        ]);
    }

    protected function tearDown(): void
    {
        db()->delete('async_job_queue', 'user_id = ?', [$this->userId]);
        db()->delete('audit_logs', 'user_id = ?', [$this->userId]);
        db()->delete('notifications', 'user_id = ?', [$this->userId]);
        db()->delete('ai_media_buyer_logs', 'user_id = ?', [$this->userId]);
        db()->delete('campaign_metrics_daily', 'campaign_id = ?', [$this->campaignId]);
        db()->delete('ai_autopilot_configs', 'user_id = ?', [$this->userId]);
        db()->delete('ad_campaigns', 'id = ?', [$this->campaignId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        parent::tearDown();
    }

    public function testCopilotKillProposesWithoutQueueingThenApprovesOnce(): void
    {
        $actions = AiAutopilot::evaluateUser($this->userId);
        $this->assertCount(1, $actions);
        $this->assertSame('copilot_proposed', $actions[0]['action']);

        $job = db()->fetchOne('SELECT id FROM async_job_queue WHERE user_id = ?', [$this->userId]);
        $this->assertNull($job, 'copilot must queue nothing before approval');

        $pending = AiAutopilot::pendingCopilotProposals($this->userId);
        $this->assertCount(1, $pending);

        $result = AiAutopilot::approveProposal((int)$pending[0]['id'], $this->userId);
        $this->assertTrue($result['success'], $result['message']);

        $job = db()->fetchOne(
            "SELECT * FROM async_job_queue WHERE user_id = ? AND job_type = 'zernio_toggle_status' AND subject_key = ?",
            [$this->userId, 'campaign-toggle:' . $this->campaignId]
        );
        $this->assertNotNull($job);

        // Closed: no longer pending, second approval refused.
        $this->assertSame([], AiAutopilot::pendingCopilotProposals($this->userId));
        $again = AiAutopilot::approveProposal((int)$pending[0]['id'], $this->userId);
        $this->assertFalse($again['success']);
    }

    public function testScaleCooldownSkipsSecondScaleWithinWindow(): void
    {
        // Flip to autopilot + winning metrics (CPA $10, ROAS 10, spend $20 < kill floor $50 → SCALE).
        db()->update('ad_campaigns', ['execution_mode' => 'autopilot'], 'id = ?', [$this->campaignId]);
        db()->update('campaign_metrics_daily', ['spend' => 20, 'conversions' => 2, 'revenue' => 200], 'campaign_id = ?', [$this->campaignId]);

        $first = AiAutopilot::evaluateUser($this->userId);
        $this->assertSame('scale_queued', $first[0]['action'] ?? null);

        db()->delete('async_job_queue', 'user_id = ?', [$this->userId]); // simulate worker consuming it
        $second = AiAutopilot::evaluateUser($this->userId);
        $this->assertSame('scale_skipped_cooldown', $second[0]['action'] ?? null);
        $job = db()->fetchOne('SELECT id FROM async_job_queue WHERE user_id = ?', [$this->userId]);
        $this->assertNull($job);
    }
}
