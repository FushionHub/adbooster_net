<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * Worker contract: invalid economics consumes the job with an audit row
 * (no gateway call, no retry loop); valid input in sandbox is HELD as
 * SIMULATED — a campaign is never claimed created offline.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class CreatorCampaignWorkerTest extends TestCase
{
    private int $userId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'creator_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Creator Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        db()->delete('audit_logs', 'user_id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        parent::tearDown();
    }

    private function invoke(array $payload): ?\Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioCreateCreatorCampaign'); // accessible by default since PHP 8.1
        try {
            $m->invoke(null, $payload, static function (): void {});
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    public function testInvalidEconomicsIsRefusedWithAuditAndNoThrow(): void
    {
        $err = $this->invoke([
            'user_id' => $this->userId,
            'name' => 'Bad Campaign',
            'brand_name' => 'Brand',
            'economics' => ['type' => 'per_post', 'budget_cents' => 1000], // missing per_approved_post_cents
        ]);
        $this->assertNull($err, 'invalid input must be consumed, not retried');
        $audit = db()->fetchOne(
            "SELECT id FROM audit_logs WHERE user_id = ? AND action = 'creator_campaign_refused'",
            [$this->userId]
        );
        $this->assertNotNull($audit);
    }

    public function testValidInputIsHeldAsSimulatedInSandbox(): void
    {
        $err = $this->invoke([
            'user_id' => $this->userId,
            'name' => 'Good Campaign',
            'brand_name' => 'Brand',
            'economics' => ['type' => 'pool', 'budget_cents' => 100000, 'min_views_to_qualify' => 1000],
        ]);
        $this->assertNotNull($err);
        $this->assertStringStartsWith('SIMULATED:', $err->getMessage());
    }
}
