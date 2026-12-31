<?php
declare(strict_types=1);

require_once __DIR__ . '/auto_buyer_engine.php';
require_once __DIR__ . '/AsyncQueue.php';
require_once __DIR__ . '/audit_log.php';

/**
 * AI Autopilot (master prompt §5) — deterministic closed-loop optimizer.
 *
 * Per-user guardrails live in `ai_autopilot_configs` (USD, gateway-canonical
 * — the same currency campaign_metrics_daily spend is reported in; budgets
 * are NGN-native and converted only at the scale-cap boundary). Every
 * campaign with observed data is classified SCALE / HOLD / REWORK / KILL:
 *
 *   KILL    spend >= min_spend_before_kill_usd AND (cpa > target_cpa_usd
 *           OR conversions == 0)            -> queue zernio_toggle_status (paused)
 *   SCALE   roas >= target_roas AND cpa <= target_cpa_usd (targets set)
 *           -> queue zernio_set_budget (+max_scale_step_pct, capped by
 *              max_daily_budget_usd and the wallet, like AutoBuyerEngine)
 *   REWORK  underperforming but not kill-worthy -> creative-refresh
 *           notification (no gateway mutation)
 *   HOLD    everything else, or any metric unavailable (null) -> log only
 *
 * Autonomy boundaries (deliberate):
 *   - This is a RULES classifier, NOT the LLM agent. The agent tools stay
 *     decreases-only; SCALE exists only here, behind this explicit
 *     per-user opt-in config (is_enabled).
 *   - Gateway mutations are worker-only queue jobs; local rows flip only
 *     on gateway confirmation. Nothing here claims an action succeeded —
 *     audit rows record "queued" with the job id.
 *   - Unknown/null metrics never classify into an action (honest-metrics
 *     contract inherited from AutoBuyerEngine::getCampaignCalculatedMetrics).
 *
 * auto_boost_organic / auto_post_enabled are stored in the config but NOT
 * acted on autonomously: the boost endpoint IS documented
 * (POST /v2/ad-accounts/{id}/boosts) and shipped as a manual,
 * user-consented action (post-history Boost form + zernio_boost_post
 * job, PR #34), but per-network goal/currency semantics cannot be
 * live-verified here, so no autonomous spend is wired. Organic promotion
 * of confirmed ad launches already exists (worker job organic_promote_ad).
 */
final class AiAutopilot
{
    /** Same hard budget clamps as AutoBuyerEngine (NGN-native budgets). */
    private const MAX_BUDGET_NGN = 1550000.00;
    private const MIN_BUDGET_NGN = 1500.00;

    /**
     * Pure classifier (unit-testable). $metrics is the
     * getCampaignCalculatedMetrics() shape; $config is an
     * ai_autopilot_configs row. Null thresholds mean "not configured" and
     * never fire their rule.
     *
     * @return 'SCALE'|'HOLD'|'REWORK'|'KILL'
     */
    public static function classify(array $metrics, array $config): string
    {
        if (empty($metrics['has_data'])) {
            return 'HOLD';
        }
        $spend = isset($metrics['spend']) && $metrics['spend'] !== null ? (float)$metrics['spend'] : null;
        $conv  = isset($metrics['conversions']) ? (int)$metrics['conversions'] : null;
        $cpa   = $metrics['cpa'] ?? null;
        $roas  = $metrics['roas'] ?? null;
        if ($spend === null || $conv === null) {
            return 'HOLD';
        }
        $targetCpa  = self::positiveOrNull($config['target_cpa_usd'] ?? null);
        $targetRoas = self::positiveOrNull($config['target_roas'] ?? null);
        $minSpend   = self::positiveOrNull($config['min_spend_before_kill_usd'] ?? null);

        // KILL — proven burn: enough spend, no acceptable return.
        if ($minSpend !== null && $spend >= $minSpend) {
            if (($targetCpa !== null && $cpa !== null && (float)$cpa > $targetCpa) || $conv === 0) {
                return 'KILL';
            }
        }
        // SCALE — proven winner within both configured targets.
        if ($targetRoas !== null && $targetCpa !== null
            && $roas !== null && (float)$roas >= $targetRoas
            && $cpa !== null && (float)$cpa <= $targetCpa) {
            return 'SCALE';
        }
        // REWORK — losing money but has not earned the kill yet (spend
        // below the kill floor, or no kill floor configured).
        $underperforming = ($targetCpa !== null && $cpa !== null && (float)$cpa > $targetCpa)
            || ($targetRoas !== null && $roas !== null && (float)$roas < $targetRoas);
        if ($underperforming) {
            return 'REWORK';
        }
        return 'HOLD';
    }

    private static function positiveOrNull(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        $f = (float)$v;
        return $f > 0 ? $f : null;
    }

    /** Load one user's autopilot config (null when never configured). */
    public static function configFor(int $userId): ?array
    {
        try {
            $row = db()->fetchOne('SELECT * FROM ai_autopilot_configs WHERE user_id = ?', [$userId]);
        } catch (\Throwable $e) {
            return null;
        }
        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Evaluate enabled users (one user when $userId given) and enqueue
     * worker jobs for KILL/SCALE. Returns a per-campaign action log.
     * Deduped by the queue subject keys; safe every daemon cycle.
     */
    public static function evaluateUser(?int $userId = null): array
    {
        $configs = $userId !== null
            ? array_values(array_filter([self::configFor($userId)]))
            : db()->fetchAll('SELECT * FROM ai_autopilot_configs WHERE is_enabled = 1');

        $actions = [];
        foreach ($configs as $config) {
            if (empty($config['is_enabled'])) {
                continue;
            }
            $ownerId = (int)$config['user_id'];
            $campaigns = db()->fetchAll(
                "SELECT * FROM ad_campaigns WHERE user_id = ? AND status = 'active'",
                [$ownerId]
            );
            foreach ($campaigns as $campaign) {
                $metrics = AutoBuyerEngine::getCampaignCalculatedMetrics((int)$campaign['id']);
                $verdict = self::classify($metrics, $config);
                if ($verdict === 'HOLD') {
                    continue;
                }
                $actions[] = self::execute($campaign, $config, $metrics, $verdict);
            }
        }
        return $actions;
    }

    private static function execute(array $campaign, array $config, array $metrics, string $verdict): array
    {
        $userId = (int)$campaign['user_id'];
        $campaignId = (int)$campaign['id'];
        $base = ['campaign_id' => $campaignId, 'user_id' => $userId, 'verdict' => $verdict];

        if ($verdict === 'KILL') {
            if (empty($campaign['zernio_campaign_id'])) {
                $details = "Autopilot KILL matched '{$campaign['campaign_name']}' but no live Zernio id exists — nothing queued.";
                self::log($userId, $campaignId, 'autopilot_kill_skipped_no_live_id', $details, $metrics);
                return $base + ['action' => 'kill_skipped_no_live_id', 'details' => $details];
            }
            if (AsyncQueue::hasActive('zernio_toggle_status', 'campaign-toggle:' . $campaignId)) {
                $details = "Autopilot KILL matched '{$campaign['campaign_name']}' but a pause is already queued — skipped duplicate.";
                self::log($userId, $campaignId, 'autopilot_kill_skipped_queued', $details, $metrics);
                return $base + ['action' => 'kill_skipped_queued', 'details' => $details];
            }
            $jobId = AsyncQueue::push($userId, 'zernio_toggle_status', [
                'internal_campaign_id' => $campaignId,
                'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
                'target_status'        => 'paused',
            ], null, 'campaign-toggle:' . $campaignId);
            $details = "Autopilot KILL on '{$campaign['campaign_name']}' (spend \$" . $metrics['spend'] . ', CPA '
                . ($metrics['cpa'] === null ? 'n/a' : '$' . $metrics['cpa']) . ", conversions {$metrics['conversions']}) — "
                . ($jobId > 0 ? "pause job #{$jobId} queued; local status flips only on gateway confirmation." : 'pause job could NOT be queued — nothing changed.');
            self::log($userId, $campaignId, 'autopilot_kill_queued', $details, $metrics, $jobId);
            audit_write('ai_autopilot', $userId, $userId, 'autopilot_kill_queued', 'ad_campaign', $campaignId, [
                'job_id' => $jobId, 'spend_usd' => $metrics['spend'], 'cpa_usd' => $metrics['cpa'], 'conversions' => $metrics['conversions'],
            ]);
            return $base + ['action' => 'kill_queued', 'job_id' => $jobId, 'details' => $details];
        }

        if ($verdict === 'SCALE') {
            return self::executeScale($campaign, $config, $metrics, $base, $userId, $campaignId);
        }

        // REWORK — real in-app notification, no gateway mutation.
        $details = "Autopilot flagged '{$campaign['campaign_name']}' REWORK (underperforming, below kill floor): refresh creative/targeting.";
        try {
            require_once __DIR__ . '/notification_service.php';
            NotificationService::create(
                $userId,
                'campaign',
                'Autopilot: creative refresh recommended',
                "Campaign '{$campaign['campaign_name']}' is underperforming its CPA/ROAS targets but has not reached the kill spend floor. Refresh the creative or tighten targeting.",
                '/edit-campaign.php?id=' . $campaignId
            );
        } catch (\Throwable $e) {
            error_log('[autopilot] REWORK notification failed campaign=' . $campaignId . ': ' . $e->getMessage());
            $details .= ' (notification delivery failed — see server log)';
        }
        self::log($userId, $campaignId, 'autopilot_rework', $details, $metrics);
        audit_write('ai_autopilot', $userId, $userId, 'autopilot_rework', 'ad_campaign', $campaignId, [
            'spend_usd' => $metrics['spend'], 'cpa_usd' => $metrics['cpa'], 'roas' => $metrics['roas'],
        ]);
        return $base + ['action' => 'rework_notified', 'details' => $details];
    }

    private static function executeScale(array $campaign, array $config, array $metrics, array $base, int $userId, int $campaignId): array
    {
        if (empty($campaign['zernio_campaign_id'])) {
            $details = "Autopilot SCALE matched '{$campaign['campaign_name']}' but no live Zernio id exists — nothing queued.";
            self::log($userId, $campaignId, 'autopilot_scale_skipped_no_live_id', $details, $metrics);
            return $base + ['action' => 'scale_skipped_no_live_id', 'details' => $details];
        }
        $stepPct = max(0.0, min(100.0, (float)($config['max_scale_step_pct'] ?? 25)));
        $currentNgn = (float)($campaign['budget_amount'] ?? 0);
        $newNgn = round($currentNgn * (1 + $stepPct / 100), 2);

        // Daily-cap: max_daily_budget_usd (gateway currency) -> NGN, applied
        // to the daily-equivalent of the new budget.
        $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
        $days = max(1, min(365, (int)($spec['campaign_days'] ?? 30)));
        $budgetType = (string)($campaign['budget_type'] ?? 'daily');
        $capUsd = self::positiveOrNull($config['max_daily_budget_usd'] ?? null);
        if ($capUsd !== null) {
            $rate = function_exists('exchange_rate_ngn_per_usd') ? (float)exchange_rate_ngn_per_usd() : 1550.0;
            $capNgnDaily = $capUsd * max(1.0, $rate);
            $dailyEquivalent = $budgetType === 'daily' ? $newNgn : $newNgn / $days;
            if ($dailyEquivalent > $capNgnDaily) {
                $newNgn = round($budgetType === 'daily' ? $capNgnDaily : $capNgnDaily * $days, 2);
            }
        }
        $newNgn = min(self::MAX_BUDGET_NGN, max(self::MIN_BUDGET_NGN, $newNgn));

        if ($newNgn <= $currentNgn + 0.01) {
            $details = "Autopilot SCALE matched '{$campaign['campaign_name']}' but the capped budget (" . price_ngn_fmt($newNgn)
                . ") does not exceed the current " . price_ngn_fmt($currentNgn) . ' — nothing changed.';
            self::log($userId, $campaignId, 'autopilot_scale_skipped_capped', $details, $metrics);
            return $base + ['action' => 'scale_skipped_capped', 'details' => $details];
        }

        // Wallet gate (identical rule to AutoBuyerEngine): the committed-cost
        // delta must already be covered by ad credits.
        $oldCommitted = RateSheet::committedCampaignCost($currentNgn, $budgetType, $days);
        $newCommitted = RateSheet::committedCampaignCost($newNgn, $budgetType, $days);
        $walletDelta = round($newCommitted - $oldCommitted, 2);
        $wallet = db()->fetchOne('SELECT ad_credits FROM users WHERE id = ?', [$userId]);
        $balance = (float)($wallet['ad_credits'] ?? 0);
        if ($walletDelta > $balance) {
            $details = "Autopilot SCALE matched '{$campaign['campaign_name']}' but skipped: needs " . price_ngn_fmt($walletDelta)
                . ' more committed budget and the wallet holds ' . price_ngn_fmt($balance) . ' — nothing changed.';
            self::log($userId, $campaignId, 'autopilot_scale_skipped_wallet', $details, $metrics);
            return $base + ['action' => 'scale_skipped_wallet', 'details' => $details];
        }

        $jobId = AsyncQueue::push($userId, 'zernio_set_budget', [
            'internal_campaign_id' => $campaignId,
            'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
            'new_budget_ngn'       => $newNgn,
            'new_budget_type'      => $budgetType,
            'campaign_days'        => $days,
            'change_token'         => bin2hex(random_bytes(8)),
        ], null, 'campaign-budget:' . $campaignId);
        $details = "Autopilot SCALE on '{$campaign['campaign_name']}': +" . $stepPct . '% → ' . price_ngn_fmt($newNgn)
            . ($jobId > 0 ? " — budget job #{$jobId} queued; local budget/wallet update on gateway confirmation." : ' — budget job could NOT be queued, nothing changed.');
        self::log($userId, $campaignId, 'autopilot_scale_queued', $details, $metrics, $jobId);
        audit_write('ai_autopilot', $userId, $userId, 'autopilot_scale_queued', 'ad_campaign', $campaignId, [
            'job_id' => $jobId, 'from_ngn' => $currentNgn, 'to_ngn' => $newNgn, 'step_pct' => $stepPct,
            'roas' => $metrics['roas'], 'cpa_usd' => $metrics['cpa'],
        ]);
        return $base + ['action' => 'scale_queued', 'job_id' => $jobId, 'details' => $details];
    }

    private static function log(int $userId, int $campaignId, string $action, string $details, array $metrics, int $jobId = 0): void
    {
        try {
            db()->insert('ai_media_buyer_logs', [
                'user_id' => $userId,
                'campaign_id' => $campaignId,
                'rule_id' => null,
                'action_taken' => $action,
                'details' => $details . ($jobId > 0 ? " [job #{$jobId}]" : ''),
                'metrics_snapshot' => json_encode($metrics),
            ]);
        } catch (\Throwable $e) {
            error_log('[autopilot] log write failed: ' . $e->getMessage());
        }
    }
}
