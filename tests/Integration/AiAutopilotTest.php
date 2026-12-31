<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/db.php';
require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ai_autopilot.php';

/**
 * Integration: AiAutopilot::evaluateUser() end-to-end against the test DB.
 * KILL/SCALE must enqueue worker jobs only (never mutate gateway/local
 * state directly), dedupe on the AsyncQueue subject key, and leave an
 * audit_logs row with actor_type='ai_autopilot'. A disabled config (or
 * missing config) must do nothing.
 */
#[CoversClass(AiAutopilot::class)]
#[RequiresPhpExtension('pdo_mysql')]
final class AiAutopilotTest extends TestCase
{
    private int $userId;
    private int $campaignId;

    protected function setUp(): void
    {
        $this->userId = db()->insert('users', [
            'email'      => 'autopilot_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name'  => 'Autopilot Tester',
            'status'     => 'active',
            'ad_credits' => 10000000,
            'ai_credits' => 0,
        ]);
        $this->campaignId = db()->insert('ad_campaigns', [
            'user_id'            => $this->userId,
            'campaign_name'      => 'Autopilot Fixture',
            'campaign_type'      => 'meta',
            'status'             => 'active',
            'budget_amount'      => 10000,
            'budget_type'        => 'daily',
            'zernio_campaign_id' => 'zr_autopilot_' . bin2hex(random_bytes(4)),
        ]);
    }

    protected function tearDown(): void
    {
        db()->delete('async_job_queue', 'user_id = ?', [$this->userId]);
        db()->delete('audit_logs', 'user_id = ?', [$this->userId]);
        db()->delete('ai_media_buyer_logs', 'user_id = ?', [$this->userId]);
        db()->delete('campaign_metrics_daily', 'campaign_id = ?', [$this->campaignId]);
        db()->delete('ai_autopilot_configs', 'user_id = ?', [$this->userId]);
        db()->delete('ad_campaigns', 'id = ?', [$this->campaignId]);
        db()->delete('users', 'id = ?', [$this->userId]);
    }

    private function insertMetric(array $row): void
    {
        db()->insert('campaign_metrics_daily', array_merge([
            'campaign_id' => $this->campaignId,
            'date'        => date('Y-m-d'),
            'variant_id'  => null,
            'impressions' => 1000,
            'clicks'      => 50,
            'spend'       => 100,
            'conversions' => 1,
            'ctr'         => 5,
            'cpc'         => 2,
            'revenue'     => 400,
        ], $row));
    }

    private function insertConfig(array $over): void
    {
        db()->insert('ai_autopilot_configs', array_merge([
            'user_id'                     => $this->userId,
            'is_enabled'                  => 1,
            'max_daily_budget_usd'        => 1000,
            'target_cpa_usd'              => 50,
            'target_roas'                 => 3,
            'min_spend_before_kill_usd'   => 50,
            'max_scale_step_pct'          => 25,
        ], $over));
    }

    public function testKillEnqueuesPauseJobAndAuditRow(): void
    {
        // spend $100 >= floor $50, CPA $100 > target $50 -> KILL.
        $this->insertMetric([]);
        $this->insertConfig([]);

        $actions = AiAutopilot::evaluateUser($this->userId);
        $this->assertCount(1, $actions);
        $this->assertSame('KILL', $actions[0]['verdict']);
        $this->assertSame('kill_queued', $actions[0]['action']);
        $this->assertGreaterThan(0, (int)$actions[0]['job_id']);

        $job = db()->fetchOne(
            "SELECT * FROM async_job_queue WHERE user_id = ? AND job_type = 'zernio_toggle_status' AND subject_key = ?",
            [$this->userId, 'campaign-toggle:' . $this->campaignId]
        );
        $this->assertNotNull($job, 'pause job must be queued, never executed inline');

        $audit = db()->fetchOne(
            "SELECT * FROM audit_logs WHERE user_id = ? AND actor_type = 'ai_autopilot' AND action = 'autopilot_kill_queued'",
            [$this->userId]
        );
        $this->assertNotNull($audit);

        // Local campaign row must NOT flip without gateway confirmation.
        $camp = db()->fetchOne('SELECT status FROM ad_campaigns WHERE id = ?', [$this->campaignId]);
        $this->assertSame('active', $camp['status']);

        // Second pass dedupes on the active subject key.
        $again = AiAutopilot::evaluateUser($this->userId);
        $this->assertSame('kill_skipped_queued', $again[0]['action']);
    }

    public function testScaleEnqueuesBudgetJob(): void
    {
        // CPA $10 <= $50 and ROAS 10 >= 3 -> SCALE (spend below kill floor checked first:
        // spend $20 < $50 so KILL cannot fire).
        $this->insertMetric(['spend' => 20, 'conversions' => 2, 'revenue' => 200]);
        $this->insertConfig([]);

        $actions = AiAutopilot::evaluateUser($this->userId);
        $this->assertCount(1, $actions);
        $this->assertSame('SCALE', $actions[0]['verdict']);
        $this->assertSame('scale_queued', $actions[0]['action']);

        $job = db()->fetchOne(
            "SELECT * FROM async_job_queue WHERE user_id = ? AND job_type = 'zernio_set_budget'",
            [$this->userId]
        );
        $this->assertNotNull($job);
        $payload = json_decode((string)($job['payload'] ?? $job['payload_json'] ?? ''), true);
        if (!is_array($payload) && isset($job['payload_json'])) {
            $payload = json_decode((string)$job['payload_json'], true);
        }
        $this->assertIsArray($payload);
        $this->assertEqualsWithDelta(12500.0, (float)($payload['new_budget_ngn'] ?? 0), 0.01);
    }

    public function testDisabledConfigDoesNothing(): void
    {
        $this->insertMetric([]);
        $this->insertConfig(['is_enabled' => 0]);
        $this->assertSame([], AiAutopilot::evaluateUser($this->userId));
        $job = db()->fetchOne('SELECT id FROM async_job_queue WHERE user_id = ?', [$this->userId]);
        $this->assertNull($job);
    }

    public function testMissingConfigDoesNothing(): void
    {
        $this->insertMetric([]);
        $this->assertSame([], AiAutopilot::evaluateUser($this->userId));
    }
}
