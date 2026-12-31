<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

/**
 * Creator action routing (OpenAPI-verified paths): unknown actions and
 * missing subject ids refuse locally; documented paths are exact.
 * Sandbox answers are flagged simulated (worker holds them).
 */
final class CreatorActionRoutingTest extends TestCase
{
    public function testUnknownActionRefusedLocally(): void
    {
        $res = ThirdPartyGateway::creatorCampaignAction('nuke_everything', 'cc_1');
        $this->assertFalse($res['success']);
        $this->assertSame(400, (int)$res['status_code']);
    }

    public function testSubjectActionNeedsSubjectId(): void
    {
        $res = ThirdPartyGateway::creatorCampaignAction('submission_approve', 'cc_1', []);
        $this->assertFalse($res['success']);
    }

    public function testDocumentedPathsInSandbox(): void
    {
        $cases = [
            ['activate', 'cc_1', [], 'creator-campaigns/cc_1/activate'],
            ['pause', 'cc_1', [], 'creator-campaigns/cc_1/pause'],
            ['close', 'cc_1', [], 'creator-campaigns/cc_1/close'],
            ['invite_link', 'cc_1', [], 'creator-campaigns/cc_1/invite-links'],
            ['participant_approve', 'cc_1', ['subject_id' => 'p9'], 'creator-campaigns/cc_1/participants/p9/approve'],
            ['submission_reject', 'cc_1', ['subject_id' => 's9'], 'creator-campaigns/cc_1/submissions/s9/reject'],
            ['sample_ship', 'cc_1', ['subject_id' => 'x9'], 'creator-campaigns/cc_1/samples/x9/ship'],
        ];
        foreach ($cases as [$action, $cid, $ids, $expectedPath]) {
            $res = ThirdPartyGateway::creatorCampaignAction($action, $cid, $ids, [], 'test-key-' . $action);
            $this->assertSame($expectedPath, (string)($res['path'] ?? ''), $action);
            $this->assertTrue($res['success'] ?? false, $action);
            $this->assertNotEmpty($res['data']['simulated'] ?? null, $action);
        }
    }

    public function testModerationReadsSimulateEmpty(): void
    {
        foreach ([
            ThirdPartyGateway::listCreatorParticipants('cc_1'),
            ThirdPartyGateway::listCreatorSubmissions('cc_1'),
            ThirdPartyGateway::listCreatorSamples('cc_1'),
            ThirdPartyGateway::getCreatorCampaignMetrics(['campaign_id' => 'cc_1']),
        ] as $res) {
            $this->assertTrue($res['success'] ?? false);
            $this->assertNotEmpty($res['data']['simulated'] ?? null);
            $this->assertSame([], $res['data']['data'] ?? null);
        }
    }
}
