<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

/**
 * Campaign patch contract (PATCH /v2/campaigns/{id}, worker-only):
 * foreign-owner jobs refused, sandbox patches HELD as SIMULATED with the
 * local row untouched, and never-launched campaigns apply locally.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class CampaignUpdateTest extends TestCase
{
    private int $userId;
    private int $otherUserId;
    private int $campaignId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'upd_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Update Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->otherUserId = (int)db()->insert('users', [
            'email' => 'upd_other_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Update Other', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->campaignId = (int)db()->insert('ad_campaigns', [
            'user_id' => $this->userId,
            'campaign_name' => 'Original Name',
            'campaign_type' => 'meta',
            'objective' => 'traffic',
            'budget_type' => 'daily',
            'budget_amount' => 15000,
            'status' => 'active',
            'zernio_campaign_id' => 'zern_camp_upd_1',
            'targeting_spec' => json_encode(['bid_strategy' => '']),
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        db()->delete('ad_campaigns', 'id = ?', [$this->campaignId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->otherUserId]);
        parent::tearDown();
    }

    private function invoke(array $payload): ?\Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioUpdateCampaign');
        try {
            $m->invoke(null, $payload, static function (): void {});
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    public function testSandboxPatchHeldAndLocalRowUntouched(): void
    {
        $e = $this->invoke([
            'user_id' => $this->userId,
            'internal_campaign_id' => $this->campaignId,
            'fields' => ['name' => 'New Name', 'bid_strategy' => 'COST_CAP', 'bid_amount' => 5],
        ]);
        $this->assertNotNull($e);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
        $row = db()->fetchOne("SELECT campaign_name FROM ad_campaigns WHERE id = ?", [$this->campaignId]);
        $this->assertSame('Original Name', $row['campaign_name'] ?? null);
    }

    public function testForeignOwnerPatchRefused(): void
    {
        $e = $this->invoke([
            'user_id' => $this->otherUserId,
            'internal_campaign_id' => $this->campaignId,
            'fields' => ['name' => 'Hijacked'],
        ]);
        $this->assertNotNull($e);
        $this->assertStringContainsString('does not belong', $e->getMessage());
    }

    public function testNeverLaunchedCampaignAppliesLocally(): void
    {
        $pendingId = (int)db()->insert('ad_campaigns', [
            'user_id' => $this->userId,
            'campaign_name' => 'Pending Name',
            'campaign_type' => 'meta',
            'budget_type' => 'daily',
            'budget_amount' => 15000,
            'status' => 'pending',
            'targeting_spec' => json_encode([]),
        ]);
        try {
            $e = $this->invoke([
                'user_id' => $this->userId,
                'internal_campaign_id' => $pendingId,
                'fields' => ['name' => 'Renamed Locally', 'bid_strategy' => 'COST_CAP', 'bid_amount' => 7.5],
            ]);
            $this->assertNull($e);
            $row = db()->fetchOne("SELECT campaign_name, targeting_spec FROM ad_campaigns WHERE id = ?", [$pendingId]);
            $this->assertSame('Renamed Locally', $row['campaign_name'] ?? null);
            $spec = json_decode((string)($row['targeting_spec'] ?? '{}'), true) ?: [];
            $this->assertSame('COST_CAP', $spec['bid_strategy'] ?? null);
            $this->assertSame(7.5, (float)($spec['bid_amount'] ?? 0));
        } finally {
            db()->delete('ad_campaigns', 'id = ?', [$pendingId]);
        }
    }

    public function testUpdateJobTypeRegistered(): void
    {
        $this->assertContains('zernio_update_campaign', AsyncQueue::JOB_TYPES);
        $this->assertContains('zernio_wa_template', AsyncQueue::JOB_TYPES);
    }
}
