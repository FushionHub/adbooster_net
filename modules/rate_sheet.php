<?php
declare(strict_types=1);

/**
 * Ads Rate Sheet — the single source of truth for lead-based pricing.
 * Adsbooster.net
 *
 * EVERY ads/credits workflow (ad launcher, wallet top-up, pricing page,
 * dashboard projections, invoices) must reference THESE rates — never a
 * hardcoded copy. All values are admin-tunable site settings; the class
 * defaults below are the launch rate sheet:
 *
 *   • ₦4,200 per 1,000 leads — ads managed/sold by Adsbooster (done-for-you)
 *   • ₦3,800 per 1,000 leads — self-serve campaigns run by the customer
 *   • ₦3,500 — the '1,000 Leads' product (directory/lead-list delivery)
 *   • ₦15,000 — minimum wallet top-up for ads/AI credits
 *
 * Campaign runtime is BUDGET-DRIVEN: an ad runs as long and as much as the
 * user's money allows. Estimated runtime = budget ÷ daily budget; there is
 * no fixed campaign duration anywhere in the platform.
 */
class RateSheet
{
    /** site_settings keys backing each rate. */
    public const SETTING_MANAGED_RATE = 'leads_rate_managed_ngn';
    public const SETTING_CAMPAIGN_RATE = 'leads_rate_campaign_ngn';
    public const SETTING_PACK_PRICE = 'leads_pack_price_ngn';
    public const SETTING_MIN_TOPUP = 'min_topup_ngn';
    public const SETTING_PACK_NAME = 'leads_pack_product_name';
    public const SETTING_PACK_COUNT = 'leads_pack_count';

    /** Default launch rate sheet (used when the setting is absent). */
    private const DEFAULT_MANAGED_RATE = 4200.0;
    private const DEFAULT_CAMPAIGN_RATE = 3800.0;
    private const DEFAULT_PACK_PRICE = 3500.0;
    private const DEFAULT_MIN_TOPUP = 15000.0;
    private const DEFAULT_PACK_NAME = '1,000 Leads';
    private const DEFAULT_PACK_COUNT = 1000;

    /**
     * Read a site setting safely.
     *
     * The rate sheet is also used by the REST API and the CLI workers, which
     * do NOT load the full application bootstrap — so get_setting() may not
     * exist there. A missing setting must never fatal a money path.
     */
    private static function setting(string $key, string $default): string
    {
        if (!function_exists('get_setting')) {
            return $default;
        }
        try {
            return (string)get_setting($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
    }

    /**
     * ₦ per 1,000 leads for a channel.
     *
     * @param string $channel 'managed' (Adsbooster-sold/managed ads) or
     *                        'campaign' (self-serve campaign).
     */
    public static function ratePer1kLeads(string $channel = 'campaign'): float
    {
        $key = strtolower(trim($channel)) === 'managed'
            ? self::SETTING_MANAGED_RATE
            : self::SETTING_CAMPAIGN_RATE;
        $default = strtolower(trim($channel)) === 'managed'
            ? self::DEFAULT_MANAGED_RATE
            : self::DEFAULT_CAMPAIGN_RATE;
        $rate = (float)self::setting($key, (string)$default);
        return $rate > 0 ? $rate : $default;
    }

    /** ₦ price of the '1,000 Leads' product. */
    public static function packPrice(): float
    {
        $price = (float)self::setting(self::SETTING_PACK_PRICE, (string)self::DEFAULT_PACK_PRICE);
        return $price > 0 ? $price : self::DEFAULT_PACK_PRICE;
    }

    /** Display name of the lead product ('1,000 Leads'). */
    public static function leadPackName(): string
    {
        $name = trim(self::setting(self::SETTING_PACK_NAME, self::DEFAULT_PACK_NAME));
        return $name !== '' ? $name : self::DEFAULT_PACK_NAME;
    }

    /** How many leads one pack contains. */
    public static function leadPackCount(): int
    {
        $count = (int)self::setting(self::SETTING_PACK_COUNT, (string)self::DEFAULT_PACK_COUNT);
        return $count > 0 ? $count : self::DEFAULT_PACK_COUNT;
    }

    /**
     * Is this pricing_plans row the lead product?
     *
     * The marker is pricing_plans.product_type = 'lead_pack'. Rows created
     * before that column existed are matched by name.
     *
     * @param array<string,mixed> $plan
     */
    public static function isLeadPackPlan(array $plan): bool
    {
        $type = strtolower(trim((string)($plan['product_type'] ?? '')));
        if ($type !== '') {
            return $type === 'lead_pack';
        }
        return strcasecmp(trim((string)($plan['name'] ?? '')), self::leadPackName()) === 0;
    }

    /** ₦ minimum wallet top-up for ads/AI credits. */
    public static function minTopupNgn(): float
    {
        $min = (float)self::setting(self::SETTING_MIN_TOPUP, (string)self::DEFAULT_MIN_TOPUP);
        return $min > 0 ? $min : self::DEFAULT_MIN_TOPUP;
    }

    /**
     * Leads a budget buys at the channel rate (rounded down — never promise
     * more leads than the money pays for).
     */
    public static function leadsForBudget(float $budgetNgn, string $channel = 'campaign'): int
    {
        if ($budgetNgn <= 0) {
            return 0;
        }
        return (int)floor(($budgetNgn / self::ratePer1kLeads($channel)) * 1000);
    }

    /** Budget (₦) required to buy a number of leads at the channel rate. */
    public static function budgetForLeads(int $leads, string $channel = 'campaign'): float
    {
        if ($leads <= 0) {
            return 0.0;
        }
        return round(($leads / 1000) * self::ratePer1kLeads($channel), 2);
    }

    /**
     * Estimated campaign runtime in days: budget ÷ daily budget, rounded up.
     * An ad runs for exactly as long as its money allows.
     */
    public static function runDays(float $budgetNgn, float $dailyBudgetNgn): int
    {
        if ($budgetNgn <= 0 || $dailyBudgetNgn <= 0) {
            return 0;
        }
        return (int)max(1, (int)ceil($budgetNgn / $dailyBudgetNgn));
    }

    /** Cost of ONE lead in naira at the channel rate. */
    public static function costPerLead(string $channel = 'campaign'): float
    {
        return round(self::ratePer1kLeads($channel) / 1000, 4);
    }

    /**
     * The budget pacing options offered to users (days). A campaign runs for
     * exactly as long as its money lasts, so the timeline only sets the daily
     * spend — it never changes how many leads the budget buys.
     *
     * @return list<int>
     */
    public static function durationOptions(): array
    {
        return [1, 3, 7, 14, 21, 28, 30, 60, 90, 120, 365];
    }

    /** Is this a budget structure the platform accepts? */
    public static function isValidBudgetType(string $type): bool
    {
        return in_array(strtolower(trim($type)), ['daily', 'lifetime'], true);
    }

    /** Budget structure, normalised ('daily' when unknown). */
    public static function normalizeBudgetType(string $type): string
    {
        $type = strtolower(trim($type));
        return in_array($type, ['daily', 'lifetime'], true) ? $type : 'daily';
    }

    /**
     * Smallest campaign budget the ad network accepts, in naira.
     *
     * The gateway bills in its own currency and rejects campaigns below its
     * minimum (≈$1). The floor is therefore the live naira rate, never less
     * than ₦1,500 — a campaign that cannot be funded by the network must be
     * refused at the wallet boundary, not silently rounded up to $10/day.
     */
    public static function minimumDailyBudgetNgn(): float
    {
        $rate = 1550.0;
        $configured = (float)self::setting('ngn_usd_rate', '1550');
        if ($configured > 0) {
            $rate = $configured;
        }
        return max(1500.0, round($rate));
    }

    /**
     * The commitment window of a prepaid campaign.
     *
     * @return array{started_at:string, ends_at:string, days:int}
     */
    public static function commitmentWindow(int $days, ?string $startedAt = null): array
    {
        $days = max(1, $days);
        $start = $startedAt !== null ? strtotime($startedAt) : false;
        if ($start === false) {
            $start = time();
        }
        return [
            'started_at' => date('Y-m-d H:i:s', $start),
            'ends_at'    => date('Y-m-d H:i:s', $start + ($days * 86400)),
            'days'       => $days,
        ];
    }

    /**
     * How much of a prepaid commitment is still unspent at $now.
     *
     * A daily campaign commits `daily × days` up front. Once the campaign has
     * been running for a few days, only the REMAINING days may be re-priced:
     * the elapsed days were already paced at the old daily amount. A lifetime
     * campaign commits its total; what is left is the total minus the spend
     * the gateway has already reported.
     *
     * @param array<string,mixed> $campaign  The ad_campaigns row.
     * @param array<string,mixed> $spec      The campaign's targeting_spec.
     * @param float|null           $spentNgn  Spend-to-date in naira (lifetime).
     * @return array{remaining_days:int, remaining_ngn:float, expired:bool}
     */
    public static function remainingCommitment(
        array $campaign,
        array $spec,
        float $now = 0.0,
        ?float $spentNgn = null
    ): array {
        $now = $now > 0 ? $now : time();
        $type = self::normalizeBudgetType((string)($campaign['budget_type'] ?? 'daily'));
        $days = max(1, (int)($spec['campaign_days'] ?? 30));
        $budget = (float)($campaign['budget_amount'] ?? 0);

        if ($type === 'lifetime') {
            $total = round($budget, 2);
            $remaining = $spentNgn === null
                ? $total
                : round(max(0.0, $total - $spentNgn), 2);
            return [
                'remaining_days' => $days,
                'remaining_ngn'  => $remaining,
                'expired'        => $remaining <= 0.0,
            ];
        }

        $daily = (float)($spec['daily_budget_ngn'] ?? $budget);
        if ($daily <= 0) {
            $daily = $budget;
        }

        $started = isset($spec['commitment_started_at']) ? strtotime((string)$spec['commitment_started_at']) : false;
        if ($started === false) {
            // No commitment window recorded (legacy row): the whole timeline
            // is still adjustable.
            return [
                'remaining_days' => $days,
                'remaining_ngn'  => round($daily * $days, 2),
                'expired'        => false,
            ];
        }

        $elapsed = (int)floor(max(0, $now - $started) / 86400);
        $remainingDays = max(0, $days - $elapsed);

        return [
            'remaining_days' => $remainingDays,
            'remaining_ngn'  => round($daily * $remainingDays, 2),
            'expired'        => $remainingDays <= 0,
        ];
    }

    /** Daily spend for a budget spread over a number of days. */
    public static function dailyBudget(float $budgetNgn, int $days): float
    {
        if ($budgetNgn <= 0 || $days <= 0) {
            return 0.0;
        }
        return round($budgetNgn / $days, 2);
    }

    /**
     * The pacing record for one budget, as stored in the campaign spec.
     *
     *   • daily    → daily_budget_ngn is the DAILY spend, committed is
     *                daily × timeline days
     *   • lifetime → the whole amount is the commitment; there is no daily
     *                pacing (daily_budget_ngn = 0)
     *
     * Keeping this in one place stops the launcher, the API and the worker
     * from disagreeing about what a budget means (the bug that let a
     * lifetime budget reach the gateway as a daily one).
     *
     * @return array{daily_budget_ngn:float, lifetime_budget_ngn:float,
     *               committed_ngn:float, run_days:int}
     */
    public static function budgetPacing(float $budgetAmount, string $budgetType, int $days): array
    {
        $type = self::normalizeBudgetType($budgetType);
        $days = max(1, $days);
        $committed = self::committedCampaignCost($budgetAmount, $type, $days);

        if ($type === 'lifetime') {
            return [
                'daily_budget_ngn'    => 0.0,
                'lifetime_budget_ngn' => round($budgetAmount, 2),
                'committed_ngn'       => $committed,
                'run_days'            => $days,
            ];
        }

        return [
            'daily_budget_ngn'    => round($budgetAmount, 2),
            'lifetime_budget_ngn' => 0.0,
            'committed_ngn'       => $committed,
            'run_days'            => $days,
        ];
    }

    /**
     * The wallet amount a campaign commits (₦).
     *
     *   • lifetime budget → the budget itself
     *   • daily budget     → the daily amount × the timeline days
     *
     * This is the number debited from the naira wallet when a campaign is
     * created and the number refunded if the gateway permanently rejects the
     * launch — one definition, so the debit and the refund can never drift.
     */
    public static function committedCampaignCost(float $budgetAmount, string $budgetType, int $campaignDays): float
    {
        if ($budgetAmount <= 0) {
            return 0.0;
        }
        if (strtolower(trim($budgetType)) === 'lifetime') {
            return round($budgetAmount, 2);
        }
        return round($budgetAmount * max(1, $campaignDays), 2);
    }

    /**
     * The commitment + pacing record stored in a campaign's targeting_spec.
     *
     * ONE definition for every writer (launcher, REST API, edit page and the
     * budget worker), so the wallet debit, the gateway pacing and the expiry
     * pass can never disagree about what a budget means:
     *
     *   • daily    → daily_budget_ngn is the DAILY spend, the commitment ends
     *                when the timeline ends
     *   • lifetime → the whole amount is the commitment, there is no daily cap
     *                and NO end date (it runs until the money is spent)
     *
     * @param float|null $committedOverride The wallet commitment to record
     *                                      (the remaining commitment when a
     *                                      live budget is re-priced).
     * @return array{budget_type:string, campaign_days:int, daily_budget_ngn:float,
     *               lifetime_budget_ngn:float, committed_ngn:float,
     *               commitment_started_at:string, commitment_ends_at?:string}
     */
    public static function commitmentSpec(
        float $budgetAmount,
        string $budgetType,
        int $days,
        ?string $startedAt = null,
        ?float $committedOverride = null
    ): array {
        $type = self::normalizeBudgetType($budgetType);
        $days = max(1, $days);
        $pacing = self::budgetPacing($budgetAmount, $type, $days);
        $window = self::commitmentWindow($days, $startedAt);

        $spec = [
            'budget_type'           => $type,
            'campaign_days'         => $days,
            'daily_budget_ngn'      => $pacing['daily_budget_ngn'],
            'lifetime_budget_ngn'   => $pacing['lifetime_budget_ngn'],
            'committed_ngn'         => $committedOverride === null
                ? $pacing['committed_ngn']
                : round($committedOverride, 2),
            'commitment_started_at' => $window['started_at'],
        ];

        // Only a DAILY budget expires with the clock. A lifetime budget has
        // no end date at all — it is bounded by SPEND.
        if ($type === 'daily') {
            $spec['commitment_ends_at'] = $window['ends_at'];
        }

        return $spec;
    }

    /**
     * Wallet delta for a budget change, based on the REMAINING commitment.
     *
     * A prepaid daily campaign commits `daily × days` up front. Once it has
     * been running for a few days, only the REMAINING days may be re-priced
     * — the elapsed days were already paced at the old daily amount. A
     * lifetime campaign commits its total; what is left is the total minus
     * the spend the gateway has already reported.
     *
     * @param array<string,mixed> $campaign   The ad_campaigns row.
     * @param array<string,mixed> $spec       The campaign's targeting_spec.
     * @param float|null           $spentNgn   Spend-to-date in naira (lifetime).
     * @return array{delta_ngn:float, remaining_days:int,
     *               old_remaining_ngn:float, new_remaining_ngn:float,
     *               expired:bool}
     */
    public static function budgetChangeDelta(
        array $campaign,
        array $spec,
        float $newBudgetNgn,
        string $newBudgetType,
        int $newDays,
        ?float $spentNgn = null,
        float $now = 0.0
    ): array {
        $now = $now > 0 ? $now : time();
        $oldType = self::normalizeBudgetType((string)($campaign['budget_type'] ?? 'daily'));
        $oldBudget = (float)($campaign['budget_amount'] ?? 0);
        $oldDays = max(1, (int)($spec['campaign_days'] ?? $newDays));
        $newType = self::normalizeBudgetType($newBudgetType);
        $newDays = max(1, $newDays);
        $live = !empty($campaign['zernio_campaign_id']);

        // Not launched yet → the whole commitment is still adjustable.
        if (!$live) {
            $oldRemaining = self::committedCampaignCost($oldBudget, $oldType, $oldDays);
            $newRemaining = self::committedCampaignCost($newBudgetNgn, $newType, $newDays);
            return [
                'delta_ngn'         => round($newRemaining - $oldRemaining, 2),
                'remaining_days'    => $newDays,
                'old_remaining_ngn' => $oldRemaining,
                'new_remaining_ngn' => $newRemaining,
                'expired'           => false,
            ];
        }

        $remaining = self::remainingCommitment($campaign, $spec, $now, $spentNgn);
        if ($remaining['expired']) {
            return [
                'delta_ngn'         => 0.0,
                'remaining_days'    => 0,
                'old_remaining_ngn' => 0.0,
                'new_remaining_ngn' => 0.0,
                'expired'           => true,
            ];
        }

        $elapsedDays = max(0, $oldDays - (int)$remaining['remaining_days']);

        if ($newType === 'lifetime') {
            $newRemaining = round($newBudgetNgn, 2);
            $remainingDays = (int)$remaining['remaining_days'];
        } else {
            // The new timeline covers the elapsed days plus the new window.
            $remainingDays = max(1, $newDays - $elapsedDays);
            $newRemaining = round($newBudgetNgn * $remainingDays, 2);
        }

        return [
            'delta_ngn'         => round($newRemaining - $remaining['remaining_ngn'], 2),
            'remaining_days'    => $remainingDays,
            'old_remaining_ngn' => $remaining['remaining_ngn'],
            'new_remaining_ngn' => $newRemaining,
            'expired'           => false,
        ];
    }

    /**
     * Full projection block for one campaign budget — used by the ad
     * launcher estimator, the dashboard and the rate sheet copy.
     *
     * @return array{budget_ngn:float, channel:string, rate_ngn_per_1k:float,
     *               leads:int, daily_budget_ngn:float, run_days:int}
     */
    public static function projection(float $budgetNgn, float $dailyBudgetNgn, string $channel = 'campaign'): array
    {
        return [
            'budget_ngn'       => round($budgetNgn, 2),
            'channel'          => strtolower(trim($channel)) === 'managed' ? 'managed' : 'campaign',
            'rate_ngn_per_1k'  => self::ratePer1kLeads($channel),
            'leads'            => self::leadsForBudget($budgetNgn, $channel),
            'daily_budget_ngn' => round($dailyBudgetNgn, 2),
            'run_days'         => self::runDays($budgetNgn, $dailyBudgetNgn),
        ];
    }

    /**
     * Projection for a committed budget paced over a chosen number of days.
     * Leads depend on the RATE (money ÷ rate), while the chosen timeline only
     * decides the daily pacing. This keeps the promise honest: you never get
     * more leads by stretching the same money over more days.
     *
     * @return array{budget_ngn:float, channel:string, rate_ngn_per_1k:float,
     *               cost_per_lead:float, leads:int, days:int, daily_budget_ngn:float}
     */
    public static function projectionForDuration(float $budgetNgn, int $days, string $channel = 'campaign'): array
    {
        $channel = strtolower(trim($channel)) === 'managed' ? 'managed' : 'campaign';
        return [
            'budget_ngn'       => round($budgetNgn, 2),
            'channel'          => $channel,
            'rate_ngn_per_1k'  => self::ratePer1kLeads($channel),
            'cost_per_lead'    => self::costPerLead($channel),
            'leads'            => self::leadsForBudget($budgetNgn, $channel),
            'days'             => max(1, $days),
            'daily_budget_ngn' => self::dailyBudget($budgetNgn, max(1, $days)),
        ];
    }
}
