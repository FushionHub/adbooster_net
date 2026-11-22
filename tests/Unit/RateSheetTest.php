<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/rate_sheet.php';

/**
 * Unit tests: the published Adsbooster rate sheet.
 *
 * The rate sheet is the single source of truth for lead-based pricing:
 *
 *   • ₦4,200 per 1,000 leads — Adsbooster-managed ads
 *   • ₦3,800 per 1,000 leads — self-serve campaigns
 *   • ₦3,500           — the '1,000 Leads' product
 *   • ₦15,000          — minimum wallet top-up
 *
 * Campaign runtime is budget-driven: an ad runs for exactly as long as the
 * committed money allows. No number here may ever be hardcoded twice.
 */
#[CoversClass(RateSheet::class)]
final class RateSheetTest extends TestCase
{
    public function testLaunchRatesMatchThePublishedSheet(): void
    {
        $this->assertSame(4200.0, RateSheet::ratePer1kLeads('managed'));
        $this->assertSame(3800.0, RateSheet::ratePer1kLeads('campaign'));
        $this->assertSame(3500.0, RateSheet::packPrice());
        $this->assertSame(15000.0, RateSheet::minTopupNgn());
        $this->assertSame('1,000 Leads', RateSheet::leadPackName());
        $this->assertSame(1000, RateSheet::leadPackCount());
    }

    public function testUnknownChannelFallsBackToTheSelfServeRate(): void
    {
        $this->assertSame(3800.0, RateSheet::ratePer1kLeads('nonsense'));
    }

    public function testLeadsForBudgetNeverPromisesMoreThanTheMoneyPaysFor(): void
    {
        // ₦3,800 buys exactly 1,000 leads.
        $this->assertSame(1000, RateSheet::leadsForBudget(3800.0, 'campaign'));

        // ₦3,799 buys 999 — rounded DOWN, never up.
        $this->assertSame(999, RateSheet::leadsForBudget(3799.0, 'campaign'));

        // ₦15,000 at the managed rate = 3,571 leads.
        $this->assertSame(3571, RateSheet::leadsForBudget(15000.0, 'managed'));

        $this->assertSame(0, RateSheet::leadsForBudget(0));
        $this->assertSame(0, RateSheet::leadsForBudget(-100));
    }

    public function testBudgetForLeadsIsTheInverseOfLeadsForBudget(): void
    {
        $this->assertSame(3800.0, RateSheet::budgetForLeads(1000, 'campaign'));
        $this->assertSame(4200.0, RateSheet::budgetForLeads(1000, 'managed'));
        $this->assertSame(1900.0, RateSheet::budgetForLeads(500, 'campaign'));
        $this->assertSame(0.0, RateSheet::budgetForLeads(0));
        $this->assertSame(0.0, RateSheet::budgetForLeads(-5));
    }

    public function testRunDaysIsBudgetDividedByDailyBudget(): void
    {
        // An ad runs for exactly as long as its money allows.
        $this->assertSame(30, RateSheet::runDays(30000.0, 1000.0));
        $this->assertSame(1, RateSheet::runDays(500.0, 1000.0));
        $this->assertSame(0, RateSheet::runDays(0.0, 1000.0));
        $this->assertSame(0, RateSheet::runDays(1000.0, 0.0));
    }

    public function testProjectionIsSelfConsistent(): void
    {
        $projection = RateSheet::projection(15000.0, 500.0, 'campaign');

        $this->assertSame(15000.0, $projection['budget_ngn']);
        $this->assertSame(3800.0, $projection['rate_ngn_per_1k']);
        $this->assertSame(RateSheet::leadsForBudget(15000.0, 'campaign'), $projection['leads']);
        $this->assertSame(30, $projection['run_days']);
    }

    public function testCostPerLeadIsTheRateDividedByOneThousand(): void
    {
        $this->assertSame(3.8, RateSheet::costPerLead('campaign'));
        $this->assertSame(4.2, RateSheet::costPerLead('managed'));
    }

    public function testDailyBudgetSpreadsTheCommittedMoneyOverTheTimeline(): void
    {
        $this->assertSame(15000.0, RateSheet::dailyBudget(15000.0, 1));
        $this->assertSame(5000.0, RateSheet::dailyBudget(15000.0, 3));
        $this->assertSame(500.0, RateSheet::dailyBudget(15000.0, 30));
        $this->assertSame(41.1, RateSheet::dailyBudget(15000.0, 365));
        $this->assertSame(0.0, RateSheet::dailyBudget(0.0, 30));
        $this->assertSame(0.0, RateSheet::dailyBudget(15000.0, 0));
    }

    public function testDurationOptionsCoverTheOfferedTimelines(): void
    {
        // The published pacing options: short bursts through a full year.
        // 28 and 30 are both offered because a 4-week and a 4-week-plus-2
        // month window are different asks from the same money.
        $this->assertSame(
            [1, 3, 7, 14, 21, 28, 30, 60, 90, 120, 365],
            RateSheet::durationOptions()
        );
    }

    public function testBudgetPacingSeparatesDailyFromLifetime(): void
    {
        $daily = RateSheet::budgetPacing(15000.0, 'daily', 30);
        $this->assertSame(15000.0, $daily['daily_budget_ngn']);
        $this->assertSame(0.0, $daily['lifetime_budget_ngn']);
        $this->assertSame(450000.0, $daily['committed_ngn']);

        $lifetime = RateSheet::budgetPacing(15000.0, 'lifetime', 30);
        $this->assertSame(0.0, $lifetime['daily_budget_ngn']);
        $this->assertSame(15000.0, $lifetime['lifetime_budget_ngn']);
        $this->assertSame(15000.0, $lifetime['committed_ngn']);
    }

    public function testBudgetChangeDeltaUsesTheRemainingCommitment(): void
    {
        // A campaign that started 10 days into a 30-day window has 20 days
        // left: only those 20 days may be re-priced.
        $campaign = [
            'budget_type'   => 'daily',
            'budget_amount' => 15000.0,
            'zernio_campaign_id' => 'zern_test_1',
        ];
        $spec = [
            'campaign_days'        => 30,
            'daily_budget_ngn'     => 15000.0,
            'commitment_started_at' => date('Y-m-d H:i:s', time() - (10 * 86400)),
        ];
        $change = RateSheet::budgetChangeDelta($campaign, $spec, 20000.0, 'daily', 30);
        $this->assertSame(20, $change['remaining_days']);
        $this->assertSame(300000.0, $change['old_remaining_ngn']);
        $this->assertSame(400000.0, $change['new_remaining_ngn']);
        $this->assertSame(100000.0, $change['delta_ngn']);
    }

    public function testBudgetChangeDeltaBeforeLaunchUsesTheWholeTimeline(): void
    {
        $campaign = [
            'budget_type'   => 'daily',
            'budget_amount' => 15000.0,
            'zernio_campaign_id' => null,
        ];
        $spec = ['campaign_days' => 30];
        $change = RateSheet::budgetChangeDelta($campaign, $spec, 20000.0, 'daily', 30);
        $this->assertSame(450000.0, $change['old_remaining_ngn']);
        $this->assertSame(600000.0, $change['new_remaining_ngn']);
        $this->assertSame(150000.0, $change['delta_ngn']);
    }

    public function testExpiredCommitmentCannotBeRepriced(): void
    {
        // A 30-day daily campaign that started 31 days ago has nothing left
        // to re-price: the money is spent, so a budget edit must be refused
        // rather than silently re-opening the wallet.
        $campaign = [
            'budget_type'   => 'daily',
            'budget_amount' => 15000.0,
            'zernio_campaign_id' => 'zern_test_expired',
        ];
        $spec = [
            'campaign_days'        => 30,
            'daily_budget_ngn'     => 15000.0,
            'commitment_started_at' => date('Y-m-d H:i:s', time() - (31 * 86400)),
        ];
        $change = RateSheet::budgetChangeDelta($campaign, $spec, 20000.0, 'daily', 30);
        $this->assertTrue($change['expired']);
        $this->assertSame(0, $change['remaining_days']);
        $this->assertSame(0.0, $change['delta_ngn']);
    }

    public function testLifetimeCommitmentIsBoundedBySpendNotByTheClock(): void
    {
        $campaign = [
            'budget_type'   => 'lifetime',
            'budget_amount' => 100000.0,
            'zernio_campaign_id' => 'zern_test_lifetime',
        ];
        $spec = [
            'campaign_days'        => 30,
            'lifetime_budget_ngn'  => 100000.0,
            'commitment_started_at' => date('Y-m-d H:i:s', time() - (90 * 86400)),
        ];
        // 30% already spent → 70% of the commitment is still unspent, even
        // though 90 days have passed.
        $change = RateSheet::budgetChangeDelta($campaign, $spec, 100000.0, 'lifetime', 30, 30000.0);
        $this->assertFalse($change['expired']);
        $this->assertSame(70000.0, $change['old_remaining_ngn']);
        $this->assertSame(100000.0, $change['new_remaining_ngn']);
        $this->assertSame(30000.0, $change['delta_ngn']);
    }

    public function testCommitmentWindowIsDerivedFromTheTimeline(): void
    {
        $window = RateSheet::commitmentWindow(30, '2026-01-01 00:00:00');
        $this->assertSame(30, $window['days']);
        $this->assertSame('2026-01-01 00:00:00', $window['started_at']);
        $this->assertSame('2026-01-31 00:00:00', $window['ends_at']);
    }

    public function testDailyCommitmentSpecCarriesTheTimelineEnd(): void
    {
        $spec = RateSheet::commitmentSpec(15000.0, 'daily', 30, '2026-01-01 00:00:00');
        $this->assertSame('daily', $spec['budget_type']);
        $this->assertSame(30, $spec['campaign_days']);
        $this->assertSame(15000.0, $spec['daily_budget_ngn']);
        $this->assertSame(0.0, $spec['lifetime_budget_ngn']);
        $this->assertSame(450000.0, $spec['committed_ngn']);
        $this->assertSame('2026-01-01 00:00:00', $spec['commitment_started_at']);
        $this->assertSame('2026-01-31 00:00:00', $spec['commitment_ends_at']);
    }

    public function testLifetimeCommitmentSpecHasNoEndDate(): void
    {
        // A lifetime budget is bounded by SPEND: it must never carry a date
        // the expiry pass could use to pause the campaign.
        $spec = RateSheet::commitmentSpec(450000.0, 'lifetime', 30, '2026-01-01 00:00:00');
        $this->assertSame('lifetime', $spec['budget_type']);
        $this->assertSame(0.0, $spec['daily_budget_ngn']);
        $this->assertSame(450000.0, $spec['lifetime_budget_ngn']);
        $this->assertSame(450000.0, $spec['committed_ngn']);
        $this->assertArrayNotHasKey('commitment_ends_at', $spec);
    }

    public function testCommitmentSpecCanRecordTheRemainingCommitment(): void
    {
        // A live budget edit stores the REMAINING commitment, not the whole
        // timeline — the elapsed days were already paced.
        $spec = RateSheet::commitmentSpec(20000.0, 'daily', 30, '2026-01-01 00:00:00', 400000.0);
        $this->assertSame(400000.0, $spec['committed_ngn']);
        $this->assertSame(20000.0, $spec['daily_budget_ngn']);
        $this->assertSame('2026-01-31 00:00:00', $spec['commitment_ends_at']);
    }

    public function testBudgetTypeValidationRejectsUnknownStructures(): void
    {
        $this->assertTrue(RateSheet::isValidBudgetType('daily'));
        $this->assertTrue(RateSheet::isValidBudgetType(' LIFETIME '));
        $this->assertFalse(RateSheet::isValidBudgetType('weekly'));
        $this->assertFalse(RateSheet::isValidBudgetType(''));
        // An unknown structure normalises to daily — it never silently
        // becomes a lifetime commitment.
        $this->assertSame('daily', RateSheet::normalizeBudgetType('weekly'));
        $this->assertSame('lifetime', RateSheet::normalizeBudgetType('LIFETIME'));
    }

    public function testMinimumDailyBudgetIsNeverBelowTheNetworkFloor(): void
    {
        $minimum = RateSheet::minimumDailyBudgetNgn();
        $this->assertGreaterThanOrEqual(1500.0, $minimum);
    }

    public function testProjectionForDurationKeepsLeadsRateDriven(): void
    {
        // The same money buys the same leads no matter the pacing.
        $oneDay   = RateSheet::projectionForDuration(15000.0, 1, 'campaign');
        $thirty   = RateSheet::projectionForDuration(15000.0, 30, 'campaign');
        $this->assertSame($oneDay['leads'], $thirty['leads']);
        $this->assertSame(3947, $thirty['leads']); // 15000 / 3.80 per lead, floored
        $this->assertSame(500.0, $thirty['daily_budget_ngn']);
        $this->assertSame(15000.0, $oneDay['daily_budget_ngn']);
        $this->assertSame(3.8, $thirty['cost_per_lead']);
        $this->assertSame(30, $thirty['days']);
        // Duration is clamped to at least one day.
        $this->assertSame(1, RateSheet::projectionForDuration(15000.0, 0)['days']);
    }

    public function testLeadPackDetectionUsesProductType(): void
    {
        $this->assertTrue(RateSheet::isLeadPackPlan([
            'product_type' => 'lead_pack',
            'name'         => 'Anything',
        ]));
        $this->assertFalse(RateSheet::isLeadPackPlan([
            'product_type' => 'plan',
            'name'         => '1,000 Leads',
        ]));
        // Legacy rows without the column are matched by name.
        $this->assertTrue(RateSheet::isLeadPackPlan([
            'product_type' => '',
            'name'         => '1,000 Leads',
        ]));
        $this->assertFalse(RateSheet::isLeadPackPlan([
            'product_type' => '',
            'name'         => 'Starter',
        ]));
    }

    public function testCommittedCampaignCostIsTheWalletDebit(): void
    {
        // A daily budget commits daily × timeline days — the money the ads
        // may spend before the campaign stops.
        $this->assertSame(15000.0, RateSheet::committedCampaignCost(500.0, 'daily', 30));
        $this->assertSame(15000.0, RateSheet::committedCampaignCost(500.0, 'daily', 30));
        $this->assertSame(1500.0, RateSheet::committedCampaignCost(500.0, 'daily', 3));

        // A lifetime budget commits its full amount, whatever the timeline.
        $this->assertSame(15000.0, RateSheet::committedCampaignCost(15000.0, 'lifetime', 30));
        $this->assertSame(15000.0, RateSheet::committedCampaignCost(15000.0, 'lifetime', 1));

        // A timeline of zero days still commits one day — never zero.
        $this->assertSame(500.0, RateSheet::committedCampaignCost(500.0, 'daily', 0));

        // Nothing to commit.
        $this->assertSame(0.0, RateSheet::committedCampaignCost(0.0, 'daily', 30));
        $this->assertSame(0.0, RateSheet::committedCampaignCost(-100.0, 'daily', 30));
    }

    public function testCommittedCampaignCostMatchesTheLauncherMaths(): void
    {
        // create-ad.php and the REST API both derive the debit from this
        // helper — a daily budget of ₦500 over 30 days is a ₦15,000
        // commitment, and a lifetime budget of ₦15,000 is also ₦15,000.
        $daily = 500.0 * 30;
        $this->assertSame(
            RateSheet::committedCampaignCost($daily / 30, 'daily', 30),
            RateSheet::committedCampaignCost($daily, 'lifetime', 30)
        );
    }
}
