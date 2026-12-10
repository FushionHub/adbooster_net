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
 * Cron Job: Publish Scheduled Posts (Async Queue Producer)
 * Adsbooster.net
 *
 * ASYNCHRONOUS ROLE: this job no longer performs any gateway call itself.
 * It scans scheduled_posts rows that are due, and enqueues one
 * `bundle_publish_post` job per row into the async queue
 * (subject key 'post:{id}' prevents duplicate dispatches). The actual
 * Bundle.social dispatch — with retries/backoff and gateway-confirmed
 * row updates — is executed exclusively by cron/queue_worker.php.
 *
 * It is a SAFETY NET for rows that were created before the queue existed
 * or whose queue insert failed (the UI enqueues directly on save now).
 * Logs run to cron_run_logs.
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/AsyncQueue.php';

$jobName = 'publish_scheduled_posts';
$logId   = null;

try {
    $logId = db()->insert('cron_run_logs', [
        'job_name'   => $jobName,
        'started_at' => date('Y-m-d H:i:s'),
        'status'     => 'running',
    ]);

    $posts = db()->fetchAll(
        "SELECT id, user_id FROM scheduled_posts
         WHERE status = 'scheduled' AND scheduled_time <= NOW()
         ORDER BY scheduled_time ASC
         LIMIT 50"
    );

    $queued = 0;
    $failed = 0;
    $rows   = [];

    foreach ($posts as $post) {
        $postId = (int)$post['id'];
        $jobId = AsyncQueue::push((int)$post['user_id'], 'bundle_publish_post', ['post_id' => $postId], null, 'post:' . $postId);
        if ($jobId > 0) {
            $queued++;
            $rows[] = $jobId;
        } else {
            $failed++;
            error_log("publish_scheduled_posts: queue insert failed for post {$postId}");
        }
    }

    $note = sprintf(
        'Found %d due post(s). Queued %d bundle_publish_post job(s) (%d queue insert(s) failed) (worker executes them: %s).',
        count($posts),
        $queued,
        $failed,
        implode(',', array_slice($rows, 0, 12))
    );

    // Exit contract for the scheduler/monitoring:
    //   0 = success (nothing due, or every due post queued)
    //   1 = partial failure (some queue inserts failed — the next run
    //       re-claims the un-queued posts, they stay 'scheduled')
    //   2 = complete failure (uncaught exception)
    $exitCode = ($failed === 0) ? 0 : ($queued > 0 ? 1 : 2);

    db()->update('cron_run_logs', [
        'finished_at' => date('Y-m-d H:i:s'),
        'status'      => $failed === 0 ? 'success' : ($queued > 0 ? 'partial' : 'failed'),
        'notes'       => $note,
    ], 'id = ?', [$logId]);

    echo "publish_scheduled_posts: {$note}\n";
    exit($exitCode);
} catch (\Throwable $e) {
    error_log('publish_scheduled_posts: ' . $e->getMessage());
    if ($logId !== null) {
        try {
            db()->update('cron_run_logs', [
                'finished_at' => date('Y-m-d H:i:s'),
                'status'      => 'failed',
                'notes'       => mb_substr($e->getMessage(), 0, 900),
            ], 'id = ?', [$logId]);
        } catch (\Throwable $ignore) {}
    }
    echo 'publish_scheduled_posts failed: ' . $e->getMessage() . PHP_EOL;
    exit(2);
}
