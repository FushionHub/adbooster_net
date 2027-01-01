<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ab_test.php';

/**
 * Hourly A/B winner pass (queue_worker piggyback): declares the winning
 * variant for campaigns with >=100 impressions on a variant, writes an
 * audit row, and skips campaigns without eligible variants. No gateway
 * call is made — this is a local budget-share record.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class AbWinnerPassTest extends TestCase
{
    private int $userId;
    private int $campaignWithWinner;
    private int $campaignNoData;

    protected function setUp(): void
    {
        $this->userId = (int)db()->insert('users', [
            'email' => 'ab_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'AB Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->campaignWithWinner = (int)db()->insert('ad_campaigns', [
            'user_id' => $this->userId,
            'campaign_name' => 'AB winner fixture',
            'campaign_type' => 'meta',
            'budget_type' => 'daily',
            'budget_amount' => 15000,
            'status' => 'active',
        ]);
        $variantA = (int)db()->insert('ad_campaign_variants', [
            'campaign_id' => $this->campaignWithWinner,
            'variant_name' => 'A',
            'headline' => 'Variant A',
            'budget_share' => 50,
            'status' => 'active',
        ]);
        db()->insert('ad_campaign_variants', [
            'campaign_id' => $this->campaignWithWinner,
            'variant_name' => 'B',
            'headline' => 'Variant B',
            'budget_share' => 50,
            'status' => 'active',
        ]);
        db()->insert('campaign_metrics_daily', [
            'campaign_id' => $this->campaignWithWinner,
            'variant_id' => $variantA,
            'date' => date('Y-m-d'),
            'impressions' => 500,
            'clicks' => 40,
            'spend' => 100,
        ]);
        $this->campaignNoData = (int)db()->insert('ad_campaigns', [
            'user_id' => $this->userId,
            'campaign_name' => 'AB no data fixture',
            'campaign_type' => 'meta',
            'budget_type' => 'daily',
            'budget_amount' => 15000,
            'status' => 'active',
        ]);
        db()->insert('ad_campaign_variants', [
            'campaign_id' => $this->campaignNoData,
            'variant_name' => 'A',
            'headline' => 'No data A',
            'budget_share' => 100,
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        foreach ([$this->campaignWithWinner, $this->campaignNoData] as $cid) {
            db()->delete('ad_campaign_variants', 'campaign_id = ?', [$cid]);
            db()->delete('campaign_metrics_daily', 'campaign_id = ?', [$cid]);
            db()->delete('ad_campaigns', 'id = ?', [$cid]);
        }
        db()->delete('audit_logs', 'user_id = ? AND entity_type = ?', [$this->userId, 'ad_campaign']);
        db()->delete('users', 'id = ?', [$this->userId]);
        parent::tearDown();
    }

    public function testWinnerDeclaredForEligibleCampaignOnly(): void
    {
        $declared = ABTest::declareDueWinners();
        $ids = array_column($declared, 'campaign_id');
        $this->assertContains($this->campaignWithWinner, $ids);
        $this->assertNotContains($this->campaignNoData, $ids);

        $winner = db()->fetchOne(
            "SELECT status, is_winner, budget_share FROM ad_campaign_variants
              WHERE campaign_id = ? AND is_winner = 1",
            [$this->campaignWithWinner]
        );
        $this->assertNotEmpty($winner);
        $this->assertSame('winner', (string)$winner['status']);
        $this->assertSame(100, (int)$winner['budget_share']);

        $audit = db()->fetchOne(
            "SELECT id FROM audit_logs WHERE entity_type = 'ad_campaign' AND entity_id = ? AND action = 'ab_winner_declared'",
            [(string)$this->campaignWithWinner]
        );
        $this->assertNotEmpty($audit);
    }
}
