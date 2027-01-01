<?php
declare(strict_types=1);

/**
 * CLI Asynchronous Queue Worker Daemon — Adsbooster.net
 *
 * The ONLY component allowed to talk to the Zernio gateway
 * directly. Every user-facing HTTP path (dashboard, create-ad, post-creator,
 * REST API v1) enqueues jobs via modules/AsyncQueue.php and answers instantly;
 * this daemon processes them out-of-band with exponential backoff retries.
 *
 * Usage:
 *   php cron/queue_worker.php            # daemon loop (2s poll cadence)
 *   php cron/queue_worker.php --once     # one batch, exit (Task Scheduler mode)
 *   php cron/queue_worker.php --retry-failed [--type=zernio_launch_ad]
 *                                        # re-queue failed sandbox-simulated holds
 *
 * Schedule examples:
 *   Linux   : * * * * * php /path/to/cron/queue_worker.php --once
 *   Windows : every minute run the above command (Task Scheduler)
 */

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo 'Forbidden: cron jobs are CLI-only.' . PHP_EOL;
    exit;
}

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/AsyncQueue.php';

/**
 * Content-calendar post reminders piggyback on this every-minute worker so
 * they need no extra cron line. Idempotent (reminders_sent counter), so
 * running it once per cycle is safe in both --once and daemon mode.
 */
require_once __DIR__ . '/../modules/post_reminders.php';

// A/B winner declaration piggyback (hourly, site_settings-stamped like the
// autopilot pass): audit-logged, no gateway call — variant metrics are
// already synced by cron/pull_campaign_metrics.php.
require_once __DIR__ . '/../modules/ab_test.php';

function maybeDeclareAbWinners(callable $log): void
{
    try {
        $stamp = db()->fetchOne("SELECT setting_value FROM site_settings WHERE setting_key = 'ab_winner_last_run'");
        $last = (int)($stamp['setting_value'] ?? 0);
        if ($last > 0 && (time() - $last) < 3600) {
            return;
        }
        db()->query(
            "INSERT INTO site_settings (setting_key, setting_value) VALUES ('ab_winner_last_run', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [(string)time()]
        );
        foreach (ABTest::declareDueWinners() as $d) {
            $log('[ABTest] Winner declared for campaign #' . $d['campaign_id'] . ' (variant #' . $d['variant_id'] . ', CTR ' . $d['ctr'] . '%).');
        }
    } catch (\Throwable $e) {
        error_log('queue_worker AB winner pass failed: ' . $e->getMessage());
        $log('[ABTest] winner pass failed: ' . $e->getMessage());
    }
}

// AI Autopilot piggyback (spec §B/§5): SCALE/HOLD/REWORK/KILL evaluation
// runs inside this worker on a ~20-minute throttle (site_settings stamp),
// creating jobs only — gateway mutations still happen via AsyncQueue.
require_once __DIR__ . '/../modules/ai_autopilot.php';

function maybeRunAutopilot(callable $log): void
{
    try {
        $stamp = db()->fetchOne("SELECT setting_value FROM site_settings WHERE setting_key = 'ai_autopilot_last_run'");
        $last = (int)($stamp['setting_value'] ?? 0);
        if ($last > 0 && (time() - $last) < 1200) {
            return;
        }
        db()->query(
            "INSERT INTO site_settings (setting_key, setting_value) VALUES ('ai_autopilot_last_run', ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
            [(string)time()]
        );
        $actions = AiAutopilot::evaluateUser();
        foreach ((array)$actions as $act) {
            $log('[Autopilot] Campaign #' . (int)($act['campaign_id'] ?? 0) . ' [' . (string)($act['verdict'] ?? '') . '] ' . (string)($act['details'] ?? ''));
        }
        if ($actions !== []) {
            $log('[Autopilot] Evaluated; ' . count($actions) . ' action(s) queued/logged.');
        }
    } catch (\Throwable $e) {
        error_log('queue_worker autopilot pass failed: ' . $e->getMessage());
        $log('[Autopilot] pass failed: ' . $e->getMessage());
    }
}

$args = [];
foreach (array_slice($argv, 1) as $arg) {
    $kv = explode('=', $arg, 2);
    $args[ltrim($kv[0], '-')] = $kv[1] ?? true;
}

$logger = static function (string $line): void {
    echo '[' . date('H:i:s') . '] ' . $line . PHP_EOL;
};

// --retry-failed: re-queue failed sandbox-simulated holds for a re-run.
if (isset($args['retry-failed'])) {
    $jobType = is_string($args['retry-failed'] ?? null) ? $args['retry-failed'] : ($args['type'] ?? null);
    $n = AsyncQueue::retryFailed(is_string($jobType) ? $jobType : null);
    $logger("Re-queued {$n} failed job(s) into the pending queue.");
    // Fall through and also process one batch right away.
}

if (isset($args['once'])) {
    $stats = AsyncQueue::processBatch(10, $logger);
    AsyncQueue::heartbeat($stats);
    AsyncQueue::maybeAlertFailurePileUp();
    $logger('Batch done. Claimed: ' . $stats['claimed'] . ' | Completed: ' . $stats['completed'] . ' | Failed/backoff: ' . $stats['failed']);
    try {
        $reminders = PostReminders::dispatch();
        if ($reminders > 0) {
            $logger("Sent {$reminders} post reminder(s).");
        }
    } catch (\Throwable $e) {
        $logger('Post reminders failed: ' . $e->getMessage());
    }
    maybeRunAutopilot($logger);
    maybeDeclareAbWinners($logger);
    exit($stats['failed'] > 0 ? 1 : 0);
}

$logger('Starting Async Queue Daemon (dual gateway out-of-band processor)...');

// ── Single-instance lock ────────────────────────────────────────────────
// The Task Scheduler can fire a new daemon before the previous one finished
// (a long gateway call holds a job claim, the scheduler starts a second
// process, both poll the same rows). The lock file makes the second instance
// exit immediately instead of double-polling.
$lockPath = ROOT_PATH . '/cache/queue_worker.lock';
$lockDir  = dirname($lockPath);
if (!is_dir($lockDir)) {
    @mkdir($lockDir, 0755, true);
}
$lockFp = @fopen($lockPath, 'c');
if ($lockFp === false || !@flock($lockFp, LOCK_EX | LOCK_NB)) {
    $logger('Another queue daemon already holds the lock — exiting.');
    exit(0);
}
fwrite($lockFp, (string)getmypid());

$logger('Lock acquired (' . $lockPath . '). Polling every 2 seconds.');
while (true) {
    // Re-align MySQL's clock with PHP's clock (a DST change or a long-running
    // daemon must not drift the due-date comparisons).
    if (class_exists('Database')) {
        Database::syncSessionTimezoneNow();
    }
    $stats = AsyncQueue::processBatch(10, $logger);
    AsyncQueue::heartbeat($stats);           // liveness for the status page
    AsyncQueue::maybeAlertFailurePileUp();   // deduped operator alert
    if ($stats['claimed'] > 0) {
        $logger('Batch: claimed=' . $stats['claimed'] . ' completed=' . $stats['completed'] . ' failed=' . $stats['failed']);
    }
    try {
        PostReminders::dispatch();
    } catch (\Throwable $e) {
        error_log('Post reminders failed: ' . $e->getMessage());
    }
    maybeRunAutopilot($logger);
    maybeDeclareAbWinners($logger);
    sleep(2); // Rest worker cycle
}
