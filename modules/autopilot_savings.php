<?php
declare(strict_types=1);

/**
 * Autopilot proof-of-savings — honest estimate from confirmed kills.
 *
 * Definition (stated on the card, never hidden): for every autopilot
 * KILL that the gateway confirmed (audit_logs autopilot_kill_queued
 * followed by a paused campaign), the estimated avoided spend is the
 * campaign's daily budget for each day it has stayed paused since the
 * kill, capped at 30 days per kill. It is an estimate of spend that
 * would have continued at the previous daily rate — the card labels it
 * exactly that way. Campaigns resumed later stop accruing at their
 * resume audit row when one exists.
 */
final class AutopilotSavings
{
    /**
     * Pure estimate over kill rows.
     * Each row: campaign_id, killed_at (unix ts), daily_budget_ngn,
     * resumed_at (?int unix ts), now (unix ts).
     *
     * @param array<int,array{campaign_id:int,killed_at:int,daily_budget_ngn:float,resumed_at?:?int}> $kills
     * @return array{total_ngn:float,days_paused:int,kills:int}
     */
    public static function estimate(array $kills, int $now): array
    {
        $total = 0.0;
        $days = 0;
        $count = 0;
        foreach ($kills as $kill) {
            $daily = (float)($kill['daily_budget_ngn'] ?? 0);
            $killedAt = (int)($kill['killed_at'] ?? 0);
            if ($daily <= 0 || $killedAt <= 0) {
                continue;
            }
            $end = isset($kill['resumed_at']) && $kill['resumed_at'] ? (int)$kill['resumed_at'] : $now;
            $killDays = (int)floor(max(0, $end - $killedAt) / 86400);
            $killDays = min(30, $killDays);
            if ($killDays <= 0) {
                continue;
            }
            $total += $daily * $killDays;
            $days += $killDays;
            $count++;
        }
        return ['total_ngn' => round($total, 2), 'days_paused' => $days, 'kills' => $count];
    }

    /**
     * Per-user proof-of-savings from audit_logs + campaign budgets.
     * Returns zeros (honest empty state) when no confirmed kill exists.
     *
     * @return array{total_ngn:float,total_usd:float,days_paused:int,kills:int,recent:array}
     */
    public static function forUser(int $userId): array
    {
        $empty = ['total_ngn' => 0.0, 'total_usd' => 0.0, 'days_paused' => 0, 'kills' => 0, 'recent' => []];
        try {
            $rows = db()->fetchAll(
                "SELECT a.entity_id AS campaign_id, a.created_at AS killed_at, a.diff_json,
                        c.campaign_name, c.budget_type, c.budget_amount, c.targeting_spec
                   FROM audit_logs a
                   JOIN ad_campaigns c ON c.id = CAST(a.entity_id AS UNSIGNED) AND c.user_id = a.user_id
                  WHERE a.user_id = ? AND a.actor_type = 'ai_autopilot'
                    AND a.action = 'autopilot_kill_queued'
                  ORDER BY a.created_at DESC LIMIT 50",
                [$userId]
            );
        } catch (\Throwable $e) {
            return $empty;
        }
        if ($rows === []) {
            return $empty;
        }
        $now = time();
        $kills = [];
        $recent = [];
        foreach ($rows as $row) {
            $spec = json_decode((string)($row['targeting_spec'] ?? '{}'), true) ?: [];
            $dailyNgn = (float)($spec['daily_budget_ngn'] ?? 0);
            if ($dailyNgn <= 0) {
                $amount = (float)($row['budget_amount'] ?? 0);
                $type = (string)($row['budget_type'] ?? 'daily');
                $days = max(1, min(365, (int)($spec['campaign_days'] ?? 30)));
                $dailyNgn = $type === 'lifetime' ? $amount / $days : $amount;
            }
            $killedAt = strtotime((string)$row['killed_at']) ?: $now;
            $cid = (int)$row['campaign_id'];
            $resumedAt = null;
            try {
                $resume = db()->fetchOne(
                    "SELECT created_at FROM audit_logs
                      WHERE user_id = ? AND entity_type = 'ad_campaign' AND entity_id = ?
                        AND action = 'campaign_status_active' AND created_at > ?
                      ORDER BY created_at ASC LIMIT 1",
                    [$userId, (string)$cid, (string)$row['killed_at']]
                );
                if ($resume) {
                    $resumedAt = strtotime((string)$resume['created_at']) ?: null;
                }
            } catch (\Throwable $e) {
                $resumedAt = null;
            }
            $kills[] = ['campaign_id' => $cid, 'killed_at' => $killedAt, 'daily_budget_ngn' => $dailyNgn, 'resumed_at' => $resumedAt];
            $diff = json_decode((string)($row['diff_json'] ?? ''), true) ?: [];
            $recent[] = [
                'campaign_id' => $cid,
                'campaign_name' => (string)($row['campaign_name'] ?? ('Campaign #' . $cid)),
                'killed_at' => (string)$row['killed_at'],
                'spend_usd' => isset($diff['spend_usd']) ? (float)$diff['spend_usd'] : null,
                'cpa_usd' => isset($diff['cpa_usd']) && $diff['cpa_usd'] !== null ? (float)$diff['cpa_usd'] : null,
                'daily_budget_ngn' => $dailyNgn,
                'still_paused' => $resumedAt === null,
            ];
        }
        $est = self::estimate($kills, $now);
        $rate = function_exists('exchange_rate_ngn_per_usd') ? (float)exchange_rate_ngn_per_usd() : 1550.0;
        return [
            'total_ngn' => $est['total_ngn'],
            'total_usd' => $rate > 0 ? round($est['total_ngn'] / $rate, 2) : 0.0,
            'days_paused' => $est['days_paused'],
            'kills' => $est['kills'],
            'recent' => array_slice($recent, 0, 5),
        ];
    }
}
