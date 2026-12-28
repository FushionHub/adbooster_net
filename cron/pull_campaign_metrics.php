<?php
declare(strict_types=1);

// CLI-only: these scripts run privileged cross-user jobs and must never be
// reachable over HTTP. Scheduled from crontab / Task Scheduler only.
if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) { http_response_code(403); header('Content-Type: text/plain; charset=utf-8'); }
    echo 'Forbidden: cron jobs are CLI-only.' . PHP_EOL;
    exit;
}

/**
 * Cron Job: Pull Campaign Metrics — Zernio Ad Gateway Edition
 * Adsbooster.net
 *
 * Writes real per-day performance rows into campaign_metrics_daily for every
 * active campaign that carries a `zernio_campaign_id` mapping, using the
 * unified ThirdPartyGateway (Zernio API /campaigns/{id}/metrics).
 *
 * HARD RULE: this job deliberately writes NOTHING unless a genuine metrics
 * source supplies the numbers. A historical version fabricated impressions,
 * clicks and spend with rand(); those invented figures fed dashboards, A/B
 * winner selection and achievements. Inventing ad performance data is worse
 * than showing none.
 *
 * Runtime simulation: when the Zernio API key is still a placeholder, the
 * gateway returns a SIMULATED payload flagged with `simulated: true`.
 * This cron refuses to persist rows flagged as simulated and reports them
 * separately, so operators can see the difference between live metrics and
 * placeholder-key runs.
 *
 * Logs run to cron_run_logs.
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/ThirdPartyGateway.php';

$jobName = 'pull_campaign_metrics';
$logId   = null;

try {
    $logId = db()->insert('cron_run_logs', [
        'job_name'   => $jobName,
        'started_at' => date('Y-m-d H:i:s'),
        'status'     => 'running',
    ]);

    // ── ZERNIO STATUS RECONCILIATION ────────────────────────────────
    // "Ads published are not in sync with Zernio" fix: the local
    // ad_campaigns.status previously NEVER reconciled with the gateway's
    // truth. A campaign paused, completed or exhausted on Zernio's side
    // stayed 'active' locally forever (and kept pulling metrics). This pass
    // reads GET /v1/ads/campaigns/{id} for EVERY mapped campaign (any local
    // status) and persists the gateway-confirmed state:
    //   - simulated/failed detail answers are SKIPPED (nothing invented),
    //   - only allowed transitions are applied (terminal local states
    //     'failed'/'completed' are never resurrected),
    //   - the user is notified on every real transition.
    $sync = reconcileZernioStatuses();

    $campaigns = db()->fetchAll(
        "SELECT id, user_id, campaign_name, zernio_campaign_id
         FROM ad_campaigns
         WHERE status IN ('active', 'paused', 'completed')
           AND zernio_campaign_id IS NOT NULL
           AND zernio_campaign_id <> ''
         ORDER BY id ASC"
    );

    if (!$campaigns) {
        finish($logId, 'success', 'No active campaigns carry a Zernio campaign mapping; nothing to pull. Launch or link campaigns via the Zernio Ad Engine to receive performance data.');
        echo "pull_campaign_metrics: no active campaigns with zernio_campaign_id.\n";
        exit(0);
    }

    // Lead-form campaigns: enqueue a bounded lead pull for every campaign
    // whose spec carries a CONFIRMED Meta form id (the worker persists it
    // only on a non-sandbox answer). Subject-key dedupe stops overlapping
    // cron runs from stacking polls.
    try {
        $leadCampaigns = db()->fetchAll(
            "SELECT id, user_id, targeting_spec
               FROM ad_campaigns
              WHERE status IN ('active', 'paused')
                AND targeting_spec IS NOT NULL
                AND targeting_spec LIKE '%\"lead_form_id\"%'"
        );
        if ($leadCampaigns) {
            require_once __DIR__ . '/../modules/AsyncQueue.php';
            foreach ($leadCampaigns as $leadCampaign) {
                $leadSpec = json_decode((string)($leadCampaign['targeting_spec'] ?? '{}'), true) ?: [];
                if (!empty($leadSpec['lead_form_id'])) {
                    AsyncQueue::push(
                        (int)$leadCampaign['user_id'],
                        'zernio_poll_leads',
                        ['campaign_id' => (int)$leadCampaign['id']],
                        null,
                        'lead-poll:' . (int)$leadCampaign['id']
                    );
                }
            }
        }
    } catch (\Throwable $leadEnqueueErr) {
        error_log('pull_campaign_metrics: lead poll enqueue failed: ' . $leadEnqueueErr->getMessage());
    }

    $today            = date('Y-m-d');
    $written          = 0;
    $failed           = 0;
    $simulatedSkipped = 0;
    $noData           = 0;

    foreach ($campaigns as $campaign) {
        $zernioId = trim((string)$campaign['zernio_campaign_id']);

        if ($zernioId === '') {
            $noData++;
            continue;
        }

        try {
            $res = ThirdPartyGateway::getCampaignMetrics($zernioId);
        } catch (\Throwable $gw) {
            $failed++;
            error_log("pull_campaign_metrics: gateway error for campaign {$campaign['id']} ({$zernioId}): " . $gw->getMessage());
            continue;
        }

        $payload = is_array($res['data'] ?? null) ? $res['data'] : [];

        // Fabrication guard: never persist metrics the gateway simulates
        // (placeholder API key or unknown endpoint).
        if (!empty($res['success']) && !empty($payload['simulated'])) {
            $simulatedSkipped++;
            continue;
        }

        if (empty($res['success'])) {
            $failed++;
            error_log('pull_campaign_metrics: Zernio HTTP ' . (int)($res['status_code'] ?? 0)
                . ' for campaign ' . $campaign['id'] . ': ' . mb_substr(json_encode($payload) ?: '', 0, 200));
            continue;
        }

        $impressions = (int)($payload['impressions'] ?? 0);
        $clicks      = (int)($payload['clicks'] ?? 0);
        $spend       = round((float)($payload['spend'] ?? 0), 2);

        // Gateway may omit derived fields; derive only from real numbers above.
        $conversions = (int)($payload['conversions'] ?? 0);
        $ctr         = isset($payload['ctr']) ? (float)$payload['ctr'] : ($impressions > 0 ? round(($clicks / $impressions) * 100, 2) : 0.0);
        $cpc         = isset($payload['cpc']) ? (float)$payload['cpc'] : ($clicks > 0 ? round($spend / $clicks, 2) : 0.0);

        // Real conversion value and reach, when the network reports them.
        // `null` means "the gateway did not report this" and is stored as
        // NULL — never coerced to 0, because a fake zero revenue produces a
        // fake ROAS of 0 and fires auto-buyer rules on campaigns that simply
        // have no purchase-value data yet.
        $purchaseValue = array_key_exists('purchaseValue', $payload) && is_numeric($payload['purchaseValue'])
            ? round((float)$payload['purchaseValue'], 2)
            : null;
        $reach = array_key_exists('reach', $payload) && is_numeric($payload['reach'])
            ? (int)$payload['reach']
            : null;

        try {
            $existing = db()->fetchOne(
                "SELECT id FROM campaign_metrics_daily
                 WHERE campaign_id = ? AND variant_id IS NULL AND date = ?",
                [$campaign['id'], $today]
            );

            $row = [
                'campaign_id' => $campaign['id'],
                'date'        => $today,
                'impressions' => $impressions,
                'clicks'      => $clicks,
                'spend'       => $spend,
                'conversions' => $conversions,
                'ctr'         => $ctr,
                'cpc'         => $cpc,
            ];

            // Only write the optional columns when the live schema actually
            // has them — a deployment one migration behind must not turn a
            // metrics pull into a failed write.
            if (metrics_daily_column_exists('revenue')) {
                $row['revenue'] = $purchaseValue;
            }
            if (metrics_daily_column_exists('reach')) {
                $row['reach'] = $reach;
            }

            if ($existing) {
                db()->update('campaign_metrics_daily', $row, 'id = ?', [$existing['id']]);
            } else {
                db()->insert('campaign_metrics_daily', $row);
            }
            $written++;
        } catch (\Throwable $e) {
            $failed++;
            error_log("pull_campaign_metrics: write failed for campaign {$campaign['id']}: " . $e->getMessage());
        }
    }

    $note = sprintf(
        'Wrote %d Zernio metric row(s); %d campaign(s) had no usable data; %d run(s) refused (simulated payload, not persisted — set a live Zernio API key for real metrics); %d failed. Status sync: %d checked, %d reconciled, %d skipped (simulated/unreachable).',
        $written,
        $noData,
        $simulatedSkipped,
        $failed,
        $sync['checked'],
        $sync['reconciled'],
        $sync['skipped']
    );
    if ($written === 0 && $failed === 0) {
        $note .= ' Nothing was invented.';
    }

    finish($logId, $failed > 0 && $written === 0 ? 'failed' : 'success', $note);
    echo "pull_campaign_metrics: {$note}\n";
    exit($failed > 0 && $written === 0 ? 1 : 0);
} catch (\Throwable $e) {
    error_log('pull_campaign_metrics: ' . $e->getMessage());
    if ($logId !== null) {
        try {
            db()->update('cron_run_logs', [
                'finished_at' => date('Y-m-d H:i:s'),
                'status'      => 'failed',
                'notes'       => $e->getMessage(),
            ], 'id = ?', [$logId]);
        } catch (\Throwable $logError) {
            error_log('Failed to log cron error: ' . $logError->getMessage());
        }
    }
    exit(1);
}

function finish(?int $logId, string $status, string $note): void
{
    if ($logId === null) {
        return;
    }
    db()->update('cron_run_logs', [
        'finished_at' => date('Y-m-d H:i:s'),
        'status'      => $status,
        'notes'       => $note,
    ], 'id = ?', [$logId]);
}

/**
 * Reconcile local ad_campaigns.status with the LIVE Zernio campaign state.
 *
 * Reads GET /v1/ads/campaigns/{id} (ThirdPartyGateway::getCampaignDetail)
 * for every mapped campaign — regardless of local status — and persists the
 * gateway-confirmed state so Adsbooster never disagrees with the network:
 *
 *   remote paused / paused_*        → local 'paused'
 *   remote completed/ended/exhausted→ local 'completed'
 *   remote active/running/delivering→ local 'active'
 *
 * Honesty rules:
 *   - a SIMULATED detail answer (placeholder key) is skipped, never applied;
 *   - terminal local states ('failed', 'completed') are never resurrected —
 *     a refunded campaign stays refunded, a finished campaign stays finished;
 *   - unknown remote statuses are logged, not guessed;
 *   - every real transition notifies the owner (active→paused etc.).
 *
 * @return array{checked:int, reconciled:int, skipped:int, unchanged:int}
 */
function reconcileZernioStatuses(): array
{
    $stats = ['checked' => 0, 'reconciled' => 0, 'skipped' => 0, 'unchanged' => 0];

    $rows = db()->fetchAll(
        "SELECT id, user_id, campaign_name, status, zernio_campaign_id, targeting_spec
         FROM ad_campaigns
         WHERE zernio_campaign_id IS NOT NULL AND zernio_campaign_id <> ''"
    );
    if (!$rows) {
        return $stats;
    }

    // Remote-status → local-status map (conservative: unknown → no change).
    $map = [
        'active' => 'active', 'running' => 'active', 'delivering' => 'active',
        'live' => 'active', 'launched' => 'active', 'enabled' => 'active',
        'paused' => 'paused', 'paused_by_user' => 'paused', 'paused_by_system' => 'paused',
        'on_hold' => 'paused', 'hold' => 'paused',
        'completed' => 'completed', 'complete' => 'completed', 'ended' => 'completed',
        'finished' => 'completed', 'exhausted' => 'completed', 'depleted' => 'completed',
        'expired' => 'completed', 'budget_spent' => 'completed',
        'deleted' => 'completed', 'removed' => 'completed', 'archived' => 'completed',
    ];

    foreach ($rows as $c) {
        $stats['checked']++;
        $zid = trim((string)$c['zernio_campaign_id']);
        if ($zid === '') {
            $stats['skipped']++;
            continue;
        }

        try {
            $res = ThirdPartyGateway::getCampaignDetail($zid);
        } catch (\Throwable $gw) {
            $stats['skipped']++;
            error_log("status-sync: gateway error for campaign {$c['id']} ({$zid}): " . $gw->getMessage());
            continue;
        }

        $payload = is_array($res['data'] ?? null) ? $res['data'] : [];

        // Fabrication guard: a sandbox answer must never flip local state.
        if (!empty($payload['simulated'])) {
            $stats['skipped']++;
            continue;
        }
        if (empty($res['success'])) {
            $stats['skipped']++;
            error_log('status-sync: Zernio HTTP ' . (int)($res['status_code'] ?? 0)
                . ' for campaign ' . $c['id'] . ' (' . $zid . ')');
            continue;
        }

        // Defensive extraction: the detail shape may nest the campaign object
        // or expose the status under several documented key names.
        $remote = null;
        foreach (
            [
                $payload['status'] ?? null,
                $payload['campaignStatus'] ?? null,
                $payload['state'] ?? null,
                $payload['campaign']['status'] ?? null,
                (is_array($payload['data'] ?? null) ? ($payload['data']['status'] ?? null) : null),
            ] as $candidate
        ) {
            if (is_string($candidate) && trim($candidate) !== '') {
                $remote = strtolower(trim($candidate));
                break;
            }
        }
        if ($remote === null || !isset($map[$remote])) {
            if ($remote !== null) {
                error_log("status-sync: unmapped remote status '{$remote}' for campaign {$c['id']} — left unchanged.");
            }
            $stats['skipped']++;
            continue;
        }

        $target = $map[$remote];
        $local  = strtolower((string)$c['status']);

        if ($local === $target) {
            $stats['unchanged']++;
            continue;
        }

        // Terminal local states are never resurrected from the remote side:
        // a refunded ('failed') campaign stays refunded; a locally completed
        // campaign stays completed (its spend history is already closed out).
        if (in_array($local, ['failed', 'completed'], true)) {
            $stats['unchanged']++;
            continue;
        }

        try {
            $spec = json_decode((string)($c['targeting_spec'] ?? '{}'), true) ?: [];
            $spec['zernio_status_synced_at'] = date('c');
            $spec['zernio_remote_status']    = $remote;
            db()->update('ad_campaigns', [
                'status'         => $target,
                'targeting_spec' => json_encode($spec),
                'updated_at'     => date('Y-m-d H:i:s'),
            ], 'id = ? AND status = ?', [$c['id'], $c['status']]);
            $stats['reconciled']++;

            $link = (defined('BASE_URL') ? BASE_URL : '') . '/dashboard';
            $names = [
                'active'    => ['ad_published', 'Campaign is running again', 'Your campaign “' . $c['campaign_name'] . '” is live on the ad network.'],
                'paused'    => ['ad_paused', 'Campaign paused on the ad network', 'Your campaign “' . $c['campaign_name'] . '” was paused on the ad network. Spending has stopped.'],
                'completed' => ['ad_completed', 'Campaign completed', 'Your campaign “' . $c['campaign_name'] . '” has finished on the ad network. Final results are in your dashboard.'],
            ];
            [$type, $subject, $summary] = $names[$target];
            try {
                require_once __DIR__ . '/../modules/notifier.php';
                Notifier::user((int)$c['user_id'], $type, [
                    'subject'    => $subject,
                    'summary'    => $summary,
                    'campaign_name' => (string)$c['campaign_name'],
                    'link'       => $link,
                    'time'       => date('c'),
                ]);
            } catch (\Throwable $nErr) {
                error_log('status-sync notification failed for campaign ' . $c['id'] . ': ' . $nErr->getMessage());
            }

            error_log("status-sync: campaign {$c['id']} reconciled {$local} → {$target} (remote '{$remote}').");
        } catch (\Throwable $wErr) {
            $stats['skipped']++;
            error_log("status-sync: write failed for campaign {$c['id']}: " . $wErr->getMessage());
        }
    }

    return $stats;
}

/**
 * Does `campaign_metrics_daily` really have this column?
 *
 * `revenue` and `reach` were added after the table was first shipped. The
 * SchemaGuard normally adds them on boot, but a read-only DB user or a
 * locked schema can leave them missing — and writing to a missing column
 * would abort the whole metrics pull. Probed once per run and cached.
 */
function metrics_daily_column_exists(string $column): bool
{
    static $cache = [];
    if (array_key_exists($column, $cache)) {
        return $cache[$column];
    }

    try {
        $stmt = db()->getConnection()->prepare(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE()
               AND table_name = 'campaign_metrics_daily'
               AND column_name = ?"
        );
        $stmt->execute([$column]);
        $cache[$column] = ((int)$stmt->fetchColumn()) > 0;
    } catch (\Throwable $e) {
        $cache[$column] = false;
    }

    return $cache[$column];
}
