<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

/**
 * Boost handler contract (documented POST /v2/ad-accounts/{id}/boosts):
 * foreign post/account refusals are permanent, and in sandbox mode the
 * job is HELD as SIMULATED — nothing is ever claimed spent/sent offline.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class BoostPostTest extends TestCase
{
    private int $userId;
    private int $otherUserId;
    private int $postId;
    private int $accountRowId;
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $this->userId = (int)db()->insert('users', [
            'email' => 'boost_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Boost Tester', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->otherUserId = (int)db()->insert('users', [
            'email' => 'boost_other_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name' => 'Boost Other', 'status' => 'active', 'ad_credits' => 0, 'ai_credits' => 0,
        ]);
        $this->postId = (int)db()->insert('scheduled_posts', [
            'user_id' => $this->userId,
            'platform' => 'instagram',
            'caption' => 'Boost fixture post',
            'status' => 'published',
            'gateway_post_id' => 'zern_post_fixture_1',
        ]);
        $this->accountRowId = (int)db()->insert('connected_accounts', [
            'user_id' => $this->userId,
            'gateway_provider' => 'zernio',
            'account_type' => 'ad_account',
            'platform_name' => 'instagram',
            'external_account_id' => 'boost_adacct_1',
            'display_name' => 'Boost Ad Account',
            'status' => 'connected',
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        db()->delete('scheduled_posts', 'id = ?', [$this->postId]);
        db()->delete('connected_accounts', 'id = ?', [$this->accountRowId]);
        db()->delete('users', 'id = ?', [$this->userId]);
        db()->delete('users', 'id = ?', [$this->otherUserId]);
        parent::tearDown();
    }

    private function invoke(array $payload): \Throwable
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioBoostPost'); // accessible by default since PHP 8.1
        try {
            $m->invoke(null, $payload, static function (): void {});
        } catch (\Throwable $e) {
            return $e;
        }
        $this->fail('handler should have thrown');
    }

    private function basePayload(array $over = []): array
    {
        return array_merge([
            'user_id' => $this->userId,
            'post_id' => $this->postId,
            'ad_account_id' => 'boost_adacct_1',
            'budget_amount' => 10,
            'budget_type' => 'daily',
            'goal' => 'engagement',
            'job_id' => 999001,
        ], $over);
    }

    public function testGatewaySimulatorAnswersBoostJobAsSimulated(): void
    {
        $res = ThirdPartyGateway::createBoost('boost_adacct_1', [
            'post_id' => 'zern_post_fixture_1',
            'goal' => 'engagement',
            'budget_amount' => 10,
            'budget_type' => 'daily',
            'idempotency_key' => 'test-boost-key',
        ]);
        $this->assertTrue($res['success'] ?? false);
        $this->assertNotEmpty($res['data']['simulated'] ?? null);
    }

    public function testSandboxBoostIsHeldNotClaimed(): void
    {
        $e = $this->invoke($this->basePayload());
        $this->assertStringStartsWith('SIMULATED:', $e->getMessage());
    }

    public function testForeignPostIsRefused(): void
    {
        $e = $this->invoke($this->basePayload(['user_id' => $this->otherUserId]));
        $this->assertStringContainsString('does not belong', $e->getMessage());
    }

    public function testForeignAdAccountIsRefused(): void
    {
        $e = $this->invoke($this->basePayload(['ad_account_id' => 'someone_elses_acct']));
        $this->assertStringContainsString('does not belong', $e->getMessage());
    }

    public function testInvalidBudgetIsRefusedBeforeGateway(): void
    {
        $res = ThirdPartyGateway::createBoost('boost_adacct_1', [
            'post_id' => 'zern_post_fixture_1',
            'goal' => 'engagement',
            'budget_amount' => 0,
            'budget_type' => 'daily',
        ]);
        $this->assertFalse($res['success'] ?? true);
        $this->assertSame(400, (int)($res['status_code'] ?? 0));
    }
}
