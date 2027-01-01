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
 * Auto-boost (auto_boost_organic + auto_boost_budget_usd > 0): at most
 * ONE lifetime boost per daemon run, for the single highest-engagement
 * post among the user's recent published posts — only when it sits in
 * the top decile of sampled posts (>= 3 with engagement data), only
 * once per post per week, and only when the connected ad account's
 * currency is USD or NGN (budget converted at the NGN rate; any other
 * currency skips). Goal is the doc-confirmed Meta `engagement`; the
 * worker re-verifies ownership and the gateway's answer is what counts.
 * Auto-post (auto_post_enabled): at most one AI-generated variation
 * scheduled per user per week, modeled on the winning recent post's
 * hook, reusing its media, scheduled via SocialPostEngine (worker
 * publishes). Generation goes through AIEngine::generateText, which
 * deducts AI credits and refunds on any failure — when no provider
 * answers, nothing is scheduled and the skip is logged honestly.
 * Manual boosts stay available regardless (post-history Boost form).
 */
final class AiAutopilot
{
    /** Same hard budget clamps as AutoBuyerEngine (NGN-native budgets). */
    private const MAX_BUDGET_NGN = 1550000.00;
    private const MIN_BUDGET_NGN = 1500.00;
    /** One scale per campaign per day: protects ad-network learning phases. */
    private const SCALE_COOLDOWN_SECONDS = 86400;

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
            $boost = self::evaluateBoost($config);
            if ($boost !== null) {
                $actions[] = $boost;
            }
            $autoPost = self::evaluateAutoPost($config);
            if ($autoPost !== null) {
                $actions[] = $autoPost;
            }
        }
        return $actions;
    }

    private static function execute(array $campaign, array $config, array $metrics, string $verdict): array
    {
        $userId = (int)$campaign['user_id'];
        $campaignId = (int)$campaign['id'];
        $base = ['campaign_id' => $campaignId, 'user_id' => $userId, 'verdict' => $verdict];

        // Co-Pilot mode: propose, never act. The owner approves on the
        // dashboard (approveProposal), which queues the same worker job.
        if (($campaign['execution_mode'] ?? 'autopilot') === 'copilot' && in_array($verdict, ['KILL', 'SCALE'], true)) {
            return self::proposeCopilot($campaign, $config, $metrics, $base, $userId, $campaignId, $verdict);
        }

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

        // REWORK — real in-app notification, no gateway mutation. Deduped:
        // one REWORK notice per campaign per 7 days (the daemon runs every
        // ~20 minutes now and must not spam the same warning).
        $recentRework = 0;
        try {
            $row = db()->fetchOne(
                "SELECT COUNT(*) AS n FROM ai_media_buyer_logs
                  WHERE user_id = ? AND campaign_id = ? AND action_taken = 'autopilot_rework'
                    AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)",
                [$userId, $campaignId]
            );
            $recentRework = (int)($row['n'] ?? 0);
        } catch (\Throwable $e) {
            $recentRework = 0;
        }
        if ($recentRework > 0) {
            $details = "Autopilot REWORK still applies to '{$campaign['campaign_name']}' — notification sent within the last 7 days, skipped duplicate.";
            self::log($userId, $campaignId, 'autopilot_rework', $details, $metrics);
            return $base + ['action' => 'rework_skipped_recent', 'details' => $details];
        }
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

    /** @return array{0:float,1:float} [stepPct, newBudgetNgn] with daily cap + hard clamps */
    private static function computeScaleNgn(array $campaign, array $config): array
    {
        $stepPct = max(0.0, min(100.0, (float)($config['max_scale_step_pct'] ?? 25)));
        $currentNgn = (float)($campaign['budget_amount'] ?? 0);
        $newNgn = round($currentNgn * (1 + $stepPct / 100), 2);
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
        return [$stepPct, min(self::MAX_BUDGET_NGN, max(self::MIN_BUDGET_NGN, $newNgn))];
    }

    /** Co-Pilot: record a proposal (audited + notified), queue nothing. */
    private static function proposeCopilot(array $campaign, array $config, array $metrics, array $base, int $userId, int $campaignId, string $verdict): array
    {
        // One pending proposal per campaign+verdict per week.
        $pending = db()->fetchOne(
            "SELECT a1.id FROM audit_logs a1
             WHERE a1.action = 'copilot_proposal' AND a1.user_id = ? AND a1.entity_type = 'ad_campaign' AND a1.entity_id = ?
               AND JSON_UNQUOTE(JSON_EXTRACT(a1.diff_json, '$.verdict')) = ?
               AND a1.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
               AND NOT EXISTS (SELECT 1 FROM audit_logs a2 WHERE a2.action = 'copilot_approved'
                 AND JSON_UNQUOTE(JSON_EXTRACT(a2.diff_json, '$.proposal_id')) = CAST(a1.id AS CHAR))
             LIMIT 1",
            [$userId, (string)$campaignId, $verdict]
        );
        if ($pending) {
            return $base + ['action' => 'copilot_proposal_pending', 'details' => "Co-Pilot proposal already pending for '{$campaign['campaign_name']}' ({$verdict})."];
        }
        $explanation = $verdict === 'KILL'
            ? "Spend {$metrics['spend']} USD (CPA " . ($metrics['cpa'] === null ? 'n/a' : $metrics['cpa']) . ", {$metrics['conversions']} conversions) breached your kill floor — pause it?"
            : "ROAS {$metrics['roas']} / CPA {$metrics['cpa']} USD meets both targets — scale budget up?";
        audit_write('ai_autopilot', $userId, $userId, 'copilot_proposal', 'ad_campaign', $campaignId, [
            'verdict' => $verdict,
            'campaign_name' => (string)$campaign['campaign_name'],
            'explanation' => $explanation,
            'spend_usd' => $metrics['spend'], 'cpa_usd' => $metrics['cpa'], 'roas' => $metrics['roas'],
            'conversions' => $metrics['conversions'],
        ]);
        try {
            require_once __DIR__ . '/notification_service.php';
            NotificationService::create(
                $userId, 'campaign', "Co-Pilot: approve {$verdict} for '{$campaign['campaign_name']}'?",
                $explanation . ' Review and approve on your dashboard — nothing was changed.',
                '/dashboard'
            );
        } catch (\Throwable $e) {
            error_log('[copilot] notification failed campaign=' . $campaignId . ': ' . $e->getMessage());
        }
        $details = "Co-Pilot proposal ({$verdict}) recorded for '{$campaign['campaign_name']}': {$explanation} Nothing queued until you approve.";
        self::log($userId, $campaignId, 'copilot_proposed', $details, $metrics);
        return $base + ['action' => 'copilot_proposed', 'details' => $details];
    }

    /** Pending Co-Pilot proposals for one user (dashboard card). */
    public static function pendingCopilotProposals(int $userId): array
    {
        try {
            return db()->fetchAll(
                "SELECT a1.id, a1.entity_id AS campaign_id, a1.diff_json, a1.created_at, c.campaign_name
                 FROM audit_logs a1 LEFT JOIN ad_campaigns c ON c.id = CAST(a1.entity_id AS UNSIGNED)
                 WHERE a1.action = 'copilot_proposal' AND a1.user_id = ? AND a1.entity_type = 'ad_campaign'
                   AND NOT EXISTS (SELECT 1 FROM audit_logs a2 WHERE a2.action = 'copilot_approved'
                     AND JSON_UNQUOTE(JSON_EXTRACT(a2.diff_json, '$.proposal_id')) = CAST(a1.id AS CHAR))
                 ORDER BY a1.id DESC LIMIT 20",
                [$userId]
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Approve one pending Co-Pilot proposal: queues the SAME worker job
     * Auto-Pilot would have (recomputed now, wallet/cooldown re-checked),
     * and writes the copilot_approved audit row that closes the proposal.
     *
     * @return array{success:bool,message:string}
     */
    public static function approveProposal(int $proposalId, int $userId): array
    {
        $fail = static fn (string $m): array => ['success' => false, 'message' => $m];
        $proposal = db()->fetchOne(
            "SELECT * FROM audit_logs WHERE id = ? AND user_id = ? AND action = 'copilot_proposal' AND actor_type = 'ai_autopilot'",
            [$proposalId, $userId]
        );
        if (!$proposal) {
            return $fail('Proposal not found.');
        }
        $approved = db()->fetchOne(
            "SELECT id FROM audit_logs WHERE action = 'copilot_approved' AND JSON_UNQUOTE(JSON_EXTRACT(diff_json, '$.proposal_id')) = ? LIMIT 1",
            [(string)$proposalId]
        );
        if ($approved) {
            return $fail('This proposal was already approved.');
        }
        $diff = json_decode((string)($proposal['diff_json'] ?? ''), true) ?: [];
        $verdict = (string)($diff['verdict'] ?? '');
        $campaignId = (int)$proposal['entity_id'];
        $campaign = db()->fetchOne('SELECT * FROM ad_campaigns WHERE id = ? AND user_id = ?', [$campaignId, $userId]);
        if (!$campaign) {
            return $fail('Campaign not found for this proposal.');
        }
        if (empty($campaign['zernio_campaign_id'])) {
            return $fail('Campaign has no live Zernio id — nothing queued.');
        }
        $config = self::configFor($userId) ?: [];

        if ($verdict === 'KILL') {
            $jobId = AsyncQueue::push($userId, 'zernio_toggle_status', [
                'internal_campaign_id' => $campaignId,
                'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
                'target_status'        => 'paused',
            ], null, 'campaign-toggle:' . $campaignId);
            if ($jobId <= 0) {
                return $fail('Pause job could NOT be queued.');
            }
            audit_write('user', $userId, $userId, 'copilot_approved', 'ad_campaign', $campaignId, [
                'proposal_id' => (string)$proposalId, 'verdict' => 'KILL', 'job_id' => $jobId,
            ]);
            return ['success' => true, 'message' => "Approved: pause queued (job #{$jobId}) for '{$campaign['campaign_name']}'; applies on Zernio confirmation."];
        }

        if ($verdict === 'SCALE') {
            [$stepPct, $newNgn] = self::computeScaleNgn($campaign, $config);
            $currentNgn = (float)($campaign['budget_amount'] ?? 0);
            if ($newNgn <= $currentNgn + 0.01) {
                return $fail('Capped budget no longer exceeds the current budget — nothing queued.');
            }
            $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
            $days = max(1, min(365, (int)($spec['campaign_days'] ?? 30)));
            $budgetType = (string)($campaign['budget_type'] ?? 'daily');
            $walletDelta = round(RateSheet::committedCampaignCost($newNgn, $budgetType, $days) - RateSheet::committedCampaignCost($currentNgn, $budgetType, $days), 2);
            $wallet = db()->fetchOne('SELECT ad_credits FROM users WHERE id = ?', [$userId]);
            if ($walletDelta > (float)($wallet['ad_credits'] ?? 0)) {
                return $fail('Wallet no longer covers the increase — nothing queued.');
            }
            $jobId = AsyncQueue::push($userId, 'zernio_set_budget', [
                'internal_campaign_id' => $campaignId,
                'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
                'new_budget_ngn'       => $newNgn,
                'new_budget_type'      => $budgetType,
                'campaign_days'        => $days,
                'change_token'         => bin2hex(random_bytes(8)),
            ], null, 'campaign-budget:' . $campaignId);
            if ($jobId <= 0) {
                return $fail('Budget job could NOT be queued.');
            }
            audit_write('user', $userId, $userId, 'copilot_approved', 'ad_campaign', $campaignId, [
                'proposal_id' => (string)$proposalId, 'verdict' => 'SCALE', 'job_id' => $jobId, 'new_budget_ngn' => $newNgn,
            ]);
            return ['success' => true, 'message' => "Approved: +{$stepPct}% budget queued (job #{$jobId}) for '{$campaign['campaign_name']}'; applies on Zernio confirmation."];
        }

        return $fail('Unknown proposal verdict.');
    }

    private static function executeScale(array $campaign, array $config, array $metrics, array $base, int $userId, int $campaignId): array
    {
        if (empty($campaign['zernio_campaign_id'])) {
            $details = "Autopilot SCALE matched '{$campaign['campaign_name']}' but no live Zernio id exists — nothing queued.";
            self::log($userId, $campaignId, 'autopilot_scale_skipped_no_live_id', $details, $metrics);
            return $base + ['action' => 'scale_skipped_no_live_id', 'details' => $details];
        }

        // Learning-phase cooldown: one scale per campaign per day.
        $recentScale = db()->fetchOne(
            "SELECT id FROM audit_logs WHERE action = 'autopilot_scale_queued' AND entity_type = 'ad_campaign' AND entity_id = ?
               AND created_at >= DATE_SUB(NOW(), INTERVAL ? SECOND) LIMIT 1",
            [(string)$campaignId, self::SCALE_COOLDOWN_SECONDS]
        );
        if ($recentScale) {
            $details = "Autopilot SCALE matched '{$campaign['campaign_name']}' but a scale was already queued within the last " . (int)round(self::SCALE_COOLDOWN_SECONDS / 3600) . 'h — skipped to protect the learning phase.';
            self::log($userId, $campaignId, 'autopilot_scale_skipped_cooldown', $details, $metrics);
            return $base + ['action' => 'scale_skipped_cooldown', 'details' => $details];
        }

        [$stepPct, $newNgn] = self::computeScaleNgn($campaign, $config);
        $currentNgn = (float)($campaign['budget_amount'] ?? 0);
        $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
        $days = max(1, min(365, (int)($spec['campaign_days'] ?? 30)));
        $budgetType = (string)($campaign['budget_type'] ?? 'daily');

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

    /**
     * Engagement of one metrics object: sum of the numeric engagement keys
     * actually present (likes/comments/shares). Null when none present —
     * "unavailable" is never read as zero (honest-metrics contract).
     */
    public static function engagementOf(array $metrics): ?float
    {
        $sum = 0.0;
        $found = false;
        foreach (['likes', 'comments', 'shares'] as $key) {
            if (isset($metrics[$key]) && is_numeric($metrics[$key])) {
                $sum += (float)$metrics[$key];
                $found = true;
            }
        }
        return $found ? $sum : null;
    }

    /** 90th-percentile threshold of a value list (null when < 3 values). */
    public static function topDecileThreshold(array $values): ?float
    {
        $values = array_values(array_filter($values, static fn ($v): bool => $v !== null));
        if (count($values) < 3) {
            return null;
        }
        sort($values, SORT_NUMERIC);
        $idx = (int)ceil(0.9 * count($values)) - 1;
        return (float)$values[max(0, min(count($values) - 1, $idx))];
    }

    /**
     * Auto-boost pass (§5): queue at most one lifetime boost for the
     * top-decile recent post. Every guard fails closed to a logged skip:
     * sandbox, sparse data, recent prior boost, no connected ad account,
     * or an ad-account currency that is neither USD nor NGN.
     */
    private static function evaluateBoost(array $config): ?array
    {
        $userId = (int)$config['user_id'];
        $budgetUsd = self::positiveOrNull($config['auto_boost_budget_usd'] ?? null);
        if (empty($config['auto_boost_organic']) || $budgetUsd === null) {
            return null;
        }
        $base = ['campaign_id' => 0, 'user_id' => $userId, 'verdict' => 'BOOST'];

        try {
            if (ThirdPartyGateway::isSandboxMode('zernio')) {
                return null; // no live metrics to rank; never boost on sandbox data
            }
            $posts = db()->fetchAll(
                "SELECT id, gateway_post_id FROM scheduled_posts
                 WHERE user_id = ? AND status = 'published' AND gateway_post_id IS NOT NULL AND gateway_post_id <> ''
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                 ORDER BY created_at DESC LIMIT 10",
                [$userId]
            );
            if (count($posts) < 3) {
                return null;
            }
            $ids = array_column($posts, 'gateway_post_id');
            $res = ThirdPartyGateway::getOrganicPostsMetrics($ids);
            if (empty($res['success']) || !empty($res['data']['simulated']) || !is_array($res['data']['data'] ?? null)) {
                return null;
            }
            $byGatewayId = [];
            foreach ($res['data']['data'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = trim((string)($row['postId'] ?? ($row['externalPostId'] ?? '')));
                $eng = self::engagementOf(is_array($row['metrics'] ?? null) ? $row['metrics'] : []);
                if ($pid !== '' && $eng !== null) {
                    $byGatewayId[$pid] = $eng;
                }
            }
            $values = array_values($byGatewayId);
            $threshold = self::topDecileThreshold($values);
            if ($threshold === null || $threshold <= 0) {
                return null;
            }
            // Highest-engagement post at/above the top-decile threshold.
            $bestPost = null;
            $bestEng = -1.0;
            foreach ($posts as $post) {
                $eng = $byGatewayId[(string)$post['gateway_post_id']] ?? null;
                if ($eng !== null && $eng >= $threshold && $eng > $bestEng) {
                    $bestEng = $eng;
                    $bestPost = $post;
                }
            }
            if ($bestPost === null) {
                return null;
            }
            $postId = (int)$bestPost['id'];

            // Once per post per week (audit trail is the ledger).
            $recent = db()->fetchOne(
                "SELECT id FROM audit_logs WHERE action = 'post_boost_created' AND entity_type = 'scheduled_post'
                   AND entity_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 1",
                [(string)$postId]
            );
            if ($recent) {
                $details = "Autopilot boost skipped for post #{$postId}: boosted within the last 7 days.";
                self::log($userId, $postId, 'autopilot_boost_skipped_recent', $details, ['engagement' => $bestEng]);
                return $base + ['action' => 'boost_skipped_recent', 'details' => $details];
            }
            if (AsyncQueue::hasActive('zernio_boost_post', 'post-boost:' . $postId)) {
                return null;
            }

            $acct = db()->fetchOne(
                "SELECT external_account_id FROM connected_accounts
                 WHERE user_id = ? AND account_type = 'ad_account' AND status = 'connected'
                 ORDER BY id ASC LIMIT 1",
                [$userId]
            );
            if (!$acct) {
                $details = "Autopilot boost skipped for post #{$postId}: no connected ad account.";
                self::log($userId, $postId, 'autopilot_boost_skipped_no_account', $details, ['engagement' => $bestEng]);
                return $base + ['action' => 'boost_skipped_no_account', 'details' => $details];
            }
            $adAccountId = (string)$acct['external_account_id'];

            // Currency: amounts are read in the AD ACCOUNT's currency.
            // Convert USD config only for USD/NGN accounts; skip otherwise.
            $currency = self::adAccountCurrency($adAccountId);
            if ($currency === 'USD') {
                $amount = $budgetUsd;
            } elseif ($currency === 'NGN') {
                $rate = function_exists('exchange_rate_ngn_per_usd') ? (float)exchange_rate_ngn_per_usd() : 1550.0;
                $amount = round($budgetUsd * max(1.0, $rate), 2);
            } else {
                $details = "Autopilot boost skipped for post #{$postId}: ad account currency '" . ($currency ?? '?') . "' is not USD/NGN — amount not guessed.";
                self::log($userId, $postId, 'autopilot_boost_skipped_currency', $details, ['engagement' => $bestEng]);
                return $base + ['action' => 'boost_skipped_currency', 'details' => $details];
            }

            $jobId = AsyncQueue::push($userId, 'zernio_boost_post', [
                'post_id'       => $postId,
                'ad_account_id' => $adAccountId,
                'budget_amount' => $amount,
                'budget_type'   => 'lifetime',
                'goal'          => 'engagement',
                'name'          => 'Autopilot boost post #' . $postId,
            ], null, 'post-boost:' . $postId);
            $details = "Autopilot boost queued for post #{$postId} (engagement {$bestEng}, top-decile): lifetime {$amount} {$currency} on {$adAccountId}"
                . ($jobId > 0 ? " — job #{$jobId}; spend only on Zernio confirmation." : ' — job could NOT be queued, nothing spent.');
            self::log($userId, $postId, 'autopilot_boost_queued', $details, ['engagement' => $bestEng], $jobId);
            audit_write('ai_autopilot', $userId, $userId, 'autopilot_boost_queued', 'scheduled_post', $postId, [
                'job_id' => $jobId, 'amount' => $amount, 'currency' => $currency, 'engagement' => $bestEng,
            ]);
            return $base + ['action' => 'boost_queued', 'job_id' => $jobId, 'details' => $details];
        } catch (\Throwable $e) {
            error_log('[autopilot] boost pass failed user=' . $userId . ': ' . $e->getMessage());
            return null;
        }
    }

    /** Currency of one of the user's ad accounts via the documented list (null when unknown). */
    private static function adAccountCurrency(string $adAccountId): ?string
    {
        try {
            $res = ThirdPartyGateway::getZernioAdAccounts();
            if (empty($res['success']) || !is_array($res['data'] ?? null)) {
                return null;
            }
            $items = $res['data']['data'] ?? $res['data']['adAccounts'] ?? $res['data'] ?? [];
            foreach ((array)$items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $ids = [(string)($item['id'] ?? ''), (string)($item['platformAdAccountId'] ?? '')];
                if (in_array($adAccountId, $ids, true) && !empty($item['currency'])) {
                    return strtoupper(trim((string)$item['currency']));
                }
            }
        } catch (\Throwable $e) {
            error_log('[autopilot] ad account currency lookup failed: ' . $e->getMessage());
        }
        return null;
    }

    /** Prompt for modeled-on-winning-hook variation (pure, unit-tested). */
    public static function buildAutoPostPrompt(string $winningCaption, string $platform): string
    {
        $hook = mb_substr(trim($winningCaption), 0, 500);
        return "Write ONE fresh social media caption for {$platform}, modeled on the mechanic/hook of this winning post but not copying it verbatim. "
            . "Same audience and offer, new wording, natural tone, a clear call to action, no more than 3 hashtags.\n\nWinning post:\n{$hook}";
    }

    /** Platform-safe caption cap (pure). */
    public static function capAutoPostCaption(string $caption, string $platform): string
    {
        $limit = in_array(strtolower($platform), ['twitter', 'x'], true) ? 280 : 2200;
        $caption = trim($caption);
        return mb_strlen($caption) > $limit ? mb_substr($caption, 0, $limit) : $caption;
    }

    /**
     * Auto-post pass (§5): schedule one AI variation of the winning
     * recent post per user per week. Fails closed: sandbox metrics,
     * sparse engagement data, weekly cap, or any AI failure (credits
     * refunded by AIEngine) all skip with a log/audit trail.
     */
    private static function evaluateAutoPost(array $config): ?array
    {
        $userId = (int)$config['user_id'];
        if (empty($config['auto_post_enabled'])) {
            return null;
        }
        $base = ['campaign_id' => 0, 'user_id' => $userId, 'verdict' => 'AUTOPOST'];
        try {
            if (ThirdPartyGateway::isSandboxMode('zernio')) {
                return null;
            }
            $captions = db()->fetchAll(
                "SELECT id, platform, caption, media_url, media_type, gateway_post_id FROM scheduled_posts
                 WHERE user_id = ? AND status = 'published' AND gateway_post_id IS NOT NULL AND gateway_post_id <> ''
                   AND caption IS NOT NULL AND caption <> ''
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                 ORDER BY created_at DESC LIMIT 10",
                [$userId]
            );
            if (count($captions) < 3) {
                return null;
            }
            $ids = array_column($captions, 'gateway_post_id');
            $res = ThirdPartyGateway::getOrganicPostsMetrics($ids);
            if (empty($res['success']) || !empty($res['data']['simulated']) || !is_array($res['data']['data'] ?? null)) {
                return null;
            }
            $byGatewayId = [];
            foreach ($res['data']['data'] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pid = trim((string)($row['postId'] ?? ($row['externalPostId'] ?? '')));
                $eng = self::engagementOf(is_array($row['metrics'] ?? null) ? $row['metrics'] : []);
                if ($pid !== '' && $eng !== null) {
                    $byGatewayId[$pid] = $eng;
                }
            }
            $threshold = self::topDecileThreshold(array_values($byGatewayId));
            if ($threshold === null || $threshold <= 0) {
                return null;
            }
            $winner = null;
            $bestEng = -1.0;
            foreach ($captions as $post) {
                $eng = $byGatewayId[(string)$post['gateway_post_id']] ?? null;
                if ($eng !== null && $eng >= $threshold && $eng > $bestEng) {
                    $bestEng = $eng;
                    $winner = $post;
                }
            }
            if ($winner === null) {
                return null;
            }
            $winnerPostId = (int)$winner['id'];

            $weekly = db()->fetchOne(
                "SELECT id FROM audit_logs WHERE action = 'autopilot_auto_post_scheduled' AND actor_type = 'ai_autopilot'
                   AND user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY) LIMIT 1",
                [$userId]
            );
            if ($weekly) {
                return null;
            }

            require_once __DIR__ . '/ai_engine.php';
            $prompt = self::buildAutoPostPrompt((string)$winner['caption'], (string)$winner['platform']);
            $generated = AIEngine::generateText($prompt, $userId);
            if (empty($generated['success'])) {
                $details = "Autopilot auto-post skipped for user {$userId}: AI generation unavailable (" . ($generated['message'] ?? 'unknown') . ') — nothing scheduled, credits refunded by the AI engine.';
                self::log($userId, $winnerPostId, 'autopilot_auto_post_skipped_ai', $details, ['engagement' => $bestEng]);
                audit_write('ai_autopilot', $userId, $userId, 'autopilot_auto_post_skipped_ai', 'scheduled_post', $winnerPostId, [
                    'message' => (string)($generated['message'] ?? ''),
                ]);
                return $base + ['action' => 'auto_post_skipped_ai', 'details' => $details];
            }
            $caption = self::capAutoPostCaption((string)$generated['result'], (string)$winner['platform']);
            if ($caption === '') {
                return null;
            }

            require_once __DIR__ . '/social_post_engine.php';
            $when = date('Y-m-d 09:00:00', strtotime('+1 day'));
            $newPostId = SocialPostEngine::createPost(
                $userId,
                (string)$winner['platform'],
                $caption,
                $winner['media_url'] !== null ? (string)$winner['media_url'] : null,
                (string)($winner['media_type'] ?? 'text'),
                $when
            );
            audit_write('ai_autopilot', $userId, $userId, 'autopilot_auto_post_scheduled', 'scheduled_post', $newPostId, [
                'modeled_on_post_id' => $winnerPostId,
                'platform' => (string)$winner['platform'],
                'provider' => (string)($generated['provider'] ?? ''),
                'engagement' => $bestEng,
            ]);
            $details = "Autopilot auto-post scheduled (post #{$newPostId} for {$when}, modeled on winning post #{$winnerPostId} on " . (string)$winner['platform'] . '); the worker publishes it at that time.';
            self::log($userId, $winnerPostId, 'autopilot_auto_post_scheduled', $details, ['engagement' => $bestEng]);
            return $base + ['action' => 'auto_post_scheduled', 'post_id' => $newPostId, 'details' => $details];
        } catch (\Throwable $e) {
            error_log('[autopilot] auto-post pass failed user=' . $userId . ': ' . $e->getMessage());
            return null;
        }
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
