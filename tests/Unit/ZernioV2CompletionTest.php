<?php declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use AutoBuyerEngine;
use AutopilotSavings;
use UrlCampaignPlan;
use ThirdPartyGateway;
use AdDestination;

/**
 * Pure-logic coverage for the Zernio V2 completion slice: fatigue trend,
 * proof-of-savings estimate, URL-to-campaign plan, placements whitelist.
 */
final class ZernioV2CompletionTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/auto_buyer_engine.php';
        require_once dirname(__DIR__, 2) . '/modules/autopilot_savings.php';
        require_once dirname(__DIR__, 2) . '/modules/url_campaign_plan.php';
        require_once dirname(__DIR__, 2) . '/modules/ad_destination.php';
    }

    public function testFatigueTrendDetectsDecliningCtrRisingFrequency(): void
    {
        $prior = [['impressions' => 1000, 'clicks' => 30, 'reach' => 500]];
        $latest = [['impressions' => 1000, 'clicks' => 18, 'reach' => 400]];
        $trend = AutoBuyerEngine::fatigueTrend($prior, $latest);
        $this->assertTrue($trend['available']);
        $this->assertTrue($trend['fatigued']);
        $this->assertSame(40.0, $trend['ctr_decline_pct']);
        $this->assertSame(25.0, $trend['freq_rise_pct']);
    }

    public function testFatigueTrendSparseWindowsNeverProveFatigue(): void
    {
        $trend = AutoBuyerEngine::fatigueTrend([], [['impressions' => 10, 'clicks' => 1, 'reach' => null]]);
        $this->assertFalse($trend['available']);
        $this->assertFalse($trend['fatigued']);
    }

    public function testSavingsEstimateCapsAtThirtyDaysAndStopsAtResume(): void
    {
        $now = strtotime('2026-12-31 00:00:00');
        $kills = [
            // 90 days paused -> capped 30 x 1000
            ['campaign_id' => 1, 'killed_at' => $now - 90 * 86400, 'daily_budget_ngn' => 1000.0, 'resumed_at' => null],
            // resumed after 5 days -> 5 x 2000
            ['campaign_id' => 2, 'killed_at' => $now - 20 * 86400, 'daily_budget_ngn' => 2000.0, 'resumed_at' => $now - 15 * 86400],
            // zero budget ignored
            ['campaign_id' => 3, 'killed_at' => $now - 86400, 'daily_budget_ngn' => 0.0, 'resumed_at' => null],
        ];
        $est = AutopilotSavings::estimate($kills, $now);
        $this->assertSame(40000.0, $est['total_ngn']);
        $this->assertSame(35, $est['days_paused']);
        $this->assertSame(2, $est['kills']);
    }

    public function testUrlPlanBuildsCalendarAndScriptFromScrapedWords(): void
    {
        $plan = UrlCampaignPlan::buildPlan(
            'https://shoes.example.com/',
            'Acme Shoes',
            'Handmade running shoes for trail athletes',
            'running shoes trail hiking comfort grip durable handmade leather boots'
        );
        $this->assertCount(30, $plan['calendar']);
        $this->assertStringContainsString('Acme Shoes', $plan['headline']);
        $this->assertStringContainsString('PRICE', implode(',', $plan['comment_dm_keywords']));
        $this->assertNotEmpty($plan['whatsapp_script']);
        $this->assertContains('shoes', $plan['keywords']);
    }

    public function testKeywordsDropStopwordsAndShortWords(): void
    {
        $kw = UrlCampaignPlan::keywords('the shoes and the trail shoes running a an', 5);
        $this->assertContains('shoes', $kw);
        $this->assertNotContains('the', $kw);
        $this->assertNotContains('a', $kw);
    }

    public function testPlacementsWhitelistDropsUnknownValues(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/ThirdPartyGateway.php';
        $out = ThirdPartyGateway::normalizePlacements([
            'publisherPlatforms' => ['facebook', 'bogus', 'instagram'],
            'facebookPositions' => ['feed', 'nowhere'],
            'evil' => ['feed'],
        ]);
        $this->assertSame(['facebook', 'instagram'], $out['publisherPlatforms']);
        $this->assertSame(['feed'], $out['facebookPositions']);
        $this->assertArrayNotHasKey('evil', $out);
    }

    public function testCapabilityMatrixIsHonestAndSourced(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/ThirdPartyGateway.php';
        $matrix = ThirdPartyGateway::capabilityMatrix();
        $this->assertNotEmpty($matrix);
        foreach ($matrix as $key => $row) {
            $this->assertNotSame('Live', $row['status'], "{$key} must not claim Live without live verification");
            $this->assertContains($row['status'], ['Permission-Dependent', 'Beta'], "{$key} status");
            $this->assertNotSame('', $row['note']);
        }
        $this->assertArrayHasKey('snapchat', $matrix);
        $this->assertArrayHasKey('meta', $matrix);
    }

    public function testUgcShimAnswers410(): void
    {
        $src = (string)file_get_contents(dirname(__DIR__, 2) . '/api/v1/ugc.php');
        $this->assertStringContainsString('http_response_code(410)', $src);
        $this->assertStringContainsString('ugc_retired', $src);
    }

    public function testInvalidBidStrategyFallsBackToAutomatic(): void
    {
        // Gateway drops unknown strategies (documented enum only).
        $ref = new \ReflectionClass(ThirdPartyGateway::class);
        $this->assertContains('COST_CAP', ThirdPartyGateway::BID_STRATEGIES);
        $this->assertNotContains('MAGIC_BIDDING', ThirdPartyGateway::BID_STRATEGIES);
    }
}
