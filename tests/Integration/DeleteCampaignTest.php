<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

/**
 * Campaign delete contract (DELETE /v2/campaigns/{id}, worker-only):
 * foreign-owner jobs are refused, sandbox deletes are HELD as SIMULATED
 * (local status untouched), and a never-launched campaign retires
 * locally with its queued launch cancelled. Also pins the
 * organic_promote_ad job-type registration (handler existed while
 * push() silently refused the type).
 */
#[RequiresPhpExtension('pdo_mysql')]
final class DeleteCampaignTest extends TestCase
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
            'email' => 'del_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Delete Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->otherUserId = (int)db()->insert('users', [
            'email' => 'del_other_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Delete Other', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->campaignId = (int)db()->insert('ad_campaigns', [
            'user_id' => $this->userId,
            'campaign_name' => 'Delete fixture',
            'campaign_type' => 'meta',
            'objective' => 'traffic',
            'budget_type' => 'daily',
            'budget_amount' => 15000,
            'status' => 'active',
            'zernio_campaign_id' => 'zern_camp_fixture_1',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        db()->delete('async_job_queue', 'user_id IN (?, ?)', [$this->userId, $this->otherUserId]);
        db()->delete('ad_campaigns', 'id = ?', [$this->campaignId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->otherUserId]);
        parent::tearDown();
    }

    private function invokeDelete(array $payload): ?\Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioDeleteCampaign');
        try {
            $m->invoke(null, $payload, static function (): void {});
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    public function testJobTypesIncludeDeleteAndPromote(): void
    {
        $this->assertContains('zernio_delete_campaign', AsyncQueue::JOB_TYPES);
        $this->assertContains('organic_promote_ad', AsyncQueue::JOB_TYPES);
    }

    public function testSandboxDeleteIsHeldAndStatusUntouched(): void
    {
        $e = $this->invokeDelete(['user_id' => $this->userId, 'internal_campaign_id' => $this->campaignId]);
        $this->assertNotNull($e);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
        $row = db()->fetchOne("SELECT status FROM ad_campaigns WHERE id = ?", [$this->campaignId]);
        $this->assertSame('active', $row['status'] ?? null);
    }

    public function testForeignOwnerDeleteIsRefused(): void
    {
        $e = $this->invokeDelete(['user_id' => $this->otherUserId, 'internal_campaign_id' => $this->campaignId]);
        $this->assertNotNull($e);
        $this->assertStringContainsString('does not belong', $e->getMessage());
    }

    public function testNeverLaunchedCampaignRetiresLocallyAndCancelsLaunch(): void
    {
        $pendingId = (int)db()->insert('ad_campaigns', [
            'user_id' => $this->userId,
            'campaign_name' => 'Never launched',
            'campaign_type' => 'meta',
            'budget_type' => 'daily',
            'budget_amount' => 15000,
            'status' => 'pending',
        ]);
        try {
            $jobId = AsyncQueue::push($this->userId, 'zernio_launch_ad', [
                'internal_campaign_id' => $pendingId,
            ], null, 'campaign:' . $pendingId);
            $this->assertGreaterThan(0, $jobId);

            $e = $this->invokeDelete(['user_id' => $this->userId, 'internal_campaign_id' => $pendingId]);
            $this->assertNull($e);

            $row = db()->fetchOne("SELECT status FROM ad_campaigns WHERE id = ?", [$pendingId]);
            $this->assertSame('deleted', $row['status'] ?? null);
            $job = db()->fetchOne("SELECT status FROM async_job_queue WHERE id = ?", [$jobId]);
            $this->assertSame('cancelled', $job['status'] ?? null);
        } finally {
            db()->delete('async_job_queue', 'user_id = ?', [$this->userId]);
            db()->delete('ad_campaigns', 'id = ?', [$pendingId]);
        }
    }
}
