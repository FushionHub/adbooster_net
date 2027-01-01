<?php declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use AgentTools;

require_once __DIR__ . '/../../modules/agent_tools.php';

/**
 * AI agent tool layer (modules/agent_tools.php) — validation, tenant
 * scoping, autonomy policy and THE money rule: the agent can never launch
 * a campaign or raise a budget.
 */
#[CoversClass(AgentTools::class)]
#[RequiresPhpExtension('pdo_mysql')]
final class AgentToolsTest extends TestCase
{
    private int $userId;
    private int $otherUserId;
    private int $campaignId;
    private int $postId;

    protected function setUp(): void
    {
        $this->userId = (int)db()->insert('users', [
            'email'      => 'agent_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name'  => 'Agent Tester',
            'status'     => 'active',
            'ad_credits' => 100,
            'ai_credits' => 10,
        ]);
        $this->otherUserId = (int)db()->insert('users', [
            'email'      => 'agent_other_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name'  => 'Other User',
            'status'     => 'active',
            'ad_credits' => 0,
            'ai_credits' => 0,
        ]);

        $this->campaignId = (int)db()->insert('ad_campaigns', [
            'user_id'       => $this->userId,
            'campaign_name' => 'Agent Fixture Campaign',
            'campaign_type' => 'meta',
            'status'        => 'active',
            'budget_amount' => 15000,
            'zernio_campaign_id' => 'cmp_agent_fixture',
        ]);

        $this->postId = (int)db()->insert('scheduled_posts', [
            'user_id'        => $this->userId,
            'platform'       => 'facebook',
            'caption'        => 'agent fixture post',
            'media_type'     => 'text_only',
            'status'         => 'scheduled',
            'scheduled_time' => date('Y-m-d H:i:s', time() + 3600),
        ]);
    }

    protected function tearDown(): void
    {
        try {
            db()->query("DELETE FROM agent_tool_runs WHERE user_id IN (?, ?)", [$this->userId, $this->otherUserId]);
            db()->query("DELETE FROM scheduled_posts WHERE user_id IN (?, ?)", [$this->userId, $this->otherUserId]);
            db()->query("DELETE FROM ad_campaigns WHERE user_id IN (?, ?)", [$this->userId, $this->otherUserId]);
            db()->query("DELETE FROM users WHERE id IN (?, ?)", [$this->userId, $this->otherUserId]);
        } catch (\Throwable $e) {
            // teardown best-effort
        }
    }

    public function testUnknownToolIsRefused(): void
    {
        $res = AgentTools::execute($this->userId, 'delete_everything', [], 'test-run');
        self::assertFalse($res['success']);
        self::assertTrue((bool)$res['refused']);
    }

    public function testMissingRequiredParameterIsRefused(): void
    {
        $res = AgentTools::execute($this->userId, 'create_post', ['platform' => 'facebook'], 'test-run');
        self::assertFalse($res['success']);
        self::assertTrue((bool)$res['refused']);
        self::assertStringContainsString('caption', (string)$res['error']);
    }

    public function testUnsupportedPlatformIsRefused(): void
    {
        $res = AgentTools::execute($this->userId, 'create_post', [
            'platform' => 'google_ads',
            'caption'  => 'not organic',
        ], 'test-run');
        self::assertFalse($res['success']);
        self::assertTrue((bool)$res['refused']);
    }

    public function testInvalidPostStatusFilterIsRefused(): void
    {
        $res = AgentTools::execute($this->userId, 'get_posts', ['status' => 'all-of-them-please'], 'test-run');
        self::assertFalse($res['success']);
        self::assertTrue((bool)$res['refused']);
    }

    public function testConnectedAccountsAreTenantScoped(): void
    {
        db()->insert('connected_accounts', [
            'user_id'            => $this->userId,
            'gateway_provider'   => 'zernio',
            'account_type'       => 'organic_profile',
            'platform_name'      => 'facebook',
            'external_account_id' => 'acc_agent_fixture',
            'status'             => 'connected',
        ]);
        $mine = AgentTools::execute($this->userId, 'get_connected_accounts', [], 'test-run');
        self::assertTrue($mine['success']);
        self::assertCount(1, $mine['data']);

        $theirs = AgentTools::execute($this->otherUserId, 'get_connected_accounts', [], 'test-run');
        self::assertTrue($theirs['success']);
        self::assertCount(0, $theirs['data']); // never sees the other user's account
    }

    public function testPublishingStatusIsTenantScoped(): void
    {
        $mine = AgentTools::execute($this->userId, 'get_publishing_status', ['post_id' => $this->postId], 'test-run');
        self::assertTrue($mine['success']);

        $theirs = AgentTools::execute($this->otherUserId, 'get_publishing_status', ['post_id' => $this->postId], 'test-run');
        self::assertFalse($theirs['success']);
        self::assertStringContainsString('not yours', (string)$theirs['error']);
    }

    public function testBudgetIncreaseIsRefusedByTheMoneyRule(): void
    {
        $res = AgentTools::execute($this->userId, 'decrease_campaign_budget', [
            'campaign_id'    => $this->campaignId,
            'new_budget_ngn' => 20000, // ABOVE the current 15000
        ], 'test-run');
        self::assertFalse($res['success']);
        self::assertTrue((bool)$res['refused']);
        self::assertStringContainsString('LOWER', (string)$res['error']);

        // The campaign row must be untouched.
        $row = db()->fetchOne("SELECT budget_amount FROM ad_campaigns WHERE id = ?", [$this->campaignId]);
        self::assertSame(15000.0, (float)$row['budget_amount']);
    }

    public function testBudgetDecreaseIsQueuedNotApplied(): void
    {
        $res = AgentTools::execute($this->userId, 'decrease_campaign_budget', [
            'campaign_id'    => $this->campaignId,
            'new_budget_ngn' => 9000,
        ], 'test-run');
        self::assertTrue($res['success']);
        self::assertTrue((bool)$res['data']['queued']);

        // The local row keeps its budget — the worker applies the confirmed change.
        $row = db()->fetchOne("SELECT budget_amount FROM ad_campaigns WHERE id = ?", [$this->campaignId]);
        self::assertSame(15000.0, (float)$row['budget_amount']);

        // A queue job exists for the change.
        $job = db()->fetchOne(
            "SELECT job_type, status FROM async_job_queue WHERE subject_key = ? ORDER BY id DESC LIMIT 1",
            ['campaign-budget:' . $this->campaignId]
        );
        self::assertSame('zernio_set_budget', (string)($job['job_type'] ?? ''));
    }

    public function testPauseIsAllowedByDefaultAndQueued(): void
    {
        $res = AgentTools::execute($this->userId, 'pause_campaign', ['campaign_id' => $this->campaignId], 'test-run');
        self::assertTrue($res['success']);
        self::assertTrue((bool)$res['data']['queued']);

        $job = db()->fetchOne(
            "SELECT job_type, payload FROM async_job_queue WHERE subject_key = ? ORDER BY id DESC LIMIT 1",
            ['campaign-toggle:' . $this->campaignId]
        );
        self::assertSame('zernio_toggle_status', (string)($job['job_type'] ?? ''));
        self::assertStringContainsString('paused', (string)($job['payload'] ?? ''));
    }

    public function testResumeIsRefusedUnderTheDefaultPolicy(): void
    {
        $res = AgentTools::execute($this->userId, 'resume_campaign', ['campaign_id' => $this->campaignId], 'test-run');
        self::assertFalse($res['success']);
        self::assertTrue((bool)$res['refused']);
        self::assertStringContainsString('allow_resume', (string)$res['error']);
    }

    public function testPostingPolicyOptOutIsExecutorEnforced(): void
    {
        db()->update('users', ['agent_policy' => json_encode(['allow_posting' => false])], 'id = ?', [$this->userId]);
        $res = AgentTools::execute($this->userId, 'create_post', [
            'platform' => 'facebook',
            'caption'  => 'should be refused by policy',
        ], 'test-run');
        self::assertFalse($res['success']);
        self::assertTrue((bool)$res['refused']);
        self::assertStringContainsString('allow_posting', (string)$res['error']);
    }

    public function testCampaignReadsAreTenantScoped(): void
    {
        $mine = AgentTools::execute($this->userId, 'get_campaign_analytics', ['campaign_id' => $this->campaignId], 'test-run');
        self::assertTrue($mine['success']);

        $theirs = AgentTools::execute($this->otherUserId, 'get_campaign_analytics', ['campaign_id' => $this->campaignId], 'test-run');
        self::assertFalse($theirs['success']);
        self::assertStringContainsString('not yours', (string)$theirs['error']);
    }

    public function testEveryToolCallIsLogged(): void
    {
        AgentTools::execute($this->userId, 'get_connected_accounts', [], 'log-run-1');
        AgentTools::execute($this->userId, 'no_such_tool', [], 'log-run-2');

        $rows = db()->fetchAll(
            "SELECT tool, status FROM agent_tool_runs WHERE user_id = ? AND run_id IN ('log-run-1','log-run-2') ORDER BY id ASC",
            [$this->userId]
        );
        self::assertCount(2, $rows);
        self::assertSame('get_connected_accounts', (string)$rows[0]['tool']);
        self::assertSame('ok', (string)$rows[0]['status']);
        self::assertSame('no_such_tool', (string)$rows[1]['tool']);
        self::assertSame('refused', (string)$rows[1]['status']);
    }
}
