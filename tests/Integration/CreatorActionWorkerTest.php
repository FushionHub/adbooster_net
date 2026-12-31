<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * Worker contract: spec-required body fields are validated before any
 * gateway call (permanent refusals), and in sandbox a valid action is
 * HELD as SIMULATED at the profile/ownership stage — never claimed done.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class CreatorActionWorkerTest extends TestCase
{
    private int $userId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'cmod_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Creator Mod Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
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

    private function invoke(array $payload): \Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioCreatorAction'); // accessible by default since PHP 8.1
        try {
            $m->invoke(null, $payload, static function (): void {});
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail('handler should have thrown');
    }

    public function testRejectWithoutReasonIsPermanentRefusal(): void
    {
        $e = $this->invoke([
            'user_id' => $this->userId, 'action' => 'submission_reject',
            'campaign_id' => 'cc_1', 'subject_id' => 's1', 'body' => [],
        ]);
        $this->assertStringContainsString('needs body field reason', $e->getMessage());
        $this->assertStringContainsString('permanent', $e->getMessage());
    }

    public function testAdjustmentWithoutCauseIsPermanentRefusal(): void
    {
        $e = $this->invoke([
            'user_id' => $this->userId, 'action' => 'adjustment',
            'campaign_id' => 'cc_1', 'body' => ['participantId' => 'p1', 'amountCents' => 100],
        ]);
        $this->assertStringContainsString('cause', $e->getMessage());
    }

    public function testValidActionHeldAsSimulatedInSandbox(): void
    {
        $e = $this->invoke([
            'user_id' => $this->userId, 'action' => 'activate',
            'campaign_id' => 'cc_1', 'subject_id' => '', 'body' => [],
        ]);
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }
}
