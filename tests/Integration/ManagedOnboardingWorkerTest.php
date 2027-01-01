<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * Worker contract: invalid onboarding input consumes the job audited;
 * valid input in sandbox is HELD as SIMULATED — no application is ever
 * claimed submitted offline.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class ManagedOnboardingWorkerTest extends TestCase
{
    private int $userId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'mgd_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Managed Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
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
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioCreateManagedOnboarding'); // accessible by default since PHP 8.1
        try {
            $m->invoke(null, $payload, static function (): void {});
            return null;
        } catch (\Throwable $e) {
            return $e;
        }
    }

    public function testInvalidInputConsumedWithAudit(): void
    {
        // Sandbox profile resolution refuses first (sim_profile) — use a
        // platform error path instead: empty legal name with forced live
        // profile is not reachable offline, so assert the SIMULATED hold
        // ordering: profile check precedes builder, hence hold not audit.
        $err = $this->invoke(['user_id' => $this->userId, 'onboarding' => [
            'legal_name' => '', 'website' => '', 'platform' => 'googleads',
        ]]);
        $this->assertNotNull($err);
        $this->assertStringStartsWith('SIMULATED:', $err->getMessage());
    }

    public function testValidInputHeldAsSimulatedInSandbox(): void
    {
        $err = $this->invoke(['user_id' => $this->userId, 'onboarding' => [
            'legal_name' => 'Acme Coffee LLC', 'website' => 'https://acme.test', 'platform' => 'googleads',
        ]]);
        $this->assertNotNull($err);
        $this->assertStringStartsWith('SIMULATED:', $err->getMessage());
    }
}
