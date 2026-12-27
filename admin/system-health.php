<?php declare(strict_types=1);
require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/email_service.php';

$pageTitle = 'System Health & Automation Workers';

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid CSRF security token.');
    } else {
        $act = $_POST['act'] ?? '';

        if ($act === 'trigger_cron') {
            $job = $_POST['job'] ?? '';
            // Map UI jobs to the cron scripts that actually exist in cron/.
            // (The previous mapping pointed at four non-existent files and
            // logged a fake "Simulated run completed" success.)
            $allowedJobs = [
                'auto_buyer'   => ['script' => 'cron/auto_buyer_daemon.php', 'args' => ''],
                'metrics_sync' => ['script' => 'cron/pull_campaign_metrics.php', 'args' => ''],
                'social_posts' => ['script' => 'cron/publish_scheduled_posts.php', 'args' => ''],
                'capi_flush'   => ['script' => 'cron/queue_worker.php', 'args' => '--once'],
            ];

            if (isset($allowedJobs[$job])) {
                $cfg       = $allowedJobs[$job];
                $scriptPath = __DIR__ . '/../' . $cfg['script'];
                $startTime  = date('Y-m-d H:i:s');

                if (file_exists($scriptPath)) {
                    $isWindows = strtoupper(substr(PHP_OS_FAMILY, 0, 3)) === 'WIN';
                    $nullDevice = $isWindows ? 'NUL' : '/dev/null';
                    $phpBin     = PHP_BINARY !== '' ? PHP_BINARY : 'php';
                    $cmd        = escapeshellarg($phpBin) . ' ' . escapeshellarg($scriptPath);
                    if ($cfg['args'] !== '') {
                        $cmd .= ' ' . escapeshellarg($cfg['args']);
                    }
                    $cmd .= ' > ' . $nullDevice . ' 2>&1';
                    // Background it: POSIX uses `&`, Windows cmd uses `start /B`.
                    $cmd = $isWindows ? 'start /B "" ' . $cmd : $cmd . ' &';

                    exec($cmd, $out, $exitCode);

                    $ok = ($exitCode === 0);
                    db()->insert('cron_run_logs', [
                        'job_name' => $job,
                        'started_at' => $startTime,
                        'finished_at' => date('Y-m-d H:i:s'),
                        'status' => $ok ? 'success' : 'failed',
                        'notes' => $ok
                            ? 'Manually triggered via Admin System Health portal (' . $cfg['script'] . ')'
                            : 'Trigger failed for ' . $cfg['script'] . ' (exit code ' . $exitCode . ')'
                    ]);
                    if ($ok) {
                        set_flash('success', "Worker [{$job}] triggered in background (" . $cfg['script'] . ").");
                    } else {
                        set_flash('error', "Worker [{$job}] failed to start (exit code {$exitCode}).");
                    }
                } else {
                    db()->insert('cron_run_logs', [
                        'job_name' => $job,
                        'started_at' => $startTime,
                        'finished_at' => date('Y-m-d H:i:s'),
                        'status' => 'failed',
                        'notes' => 'Script not found: ' . $cfg['script']
                    ]);
                    set_flash('error', "Worker script missing: {$cfg['script']}. Nothing was executed.");
                }
            } else {
                set_flash('error', 'Invalid cron job target.');
            }
        } elseif ($act === 'send_test_email') {
            $testTo = trim($_POST['test_email'] ?? '');
            if (filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
                // FIX: the old call to send_notification_email() hit an
                // undefined function and fataled the page. The real API is
                // EmailService::sendDirectEmail() — and it returns an ARRAY
                // (always truthy), so success must be read from ['success'];
                // a bare truthiness check reported every failure as sent.
                $res = EmailService::sendDirectEmail(
                    $testTo,
                    'System Health Diagnostic Test',
                    '<p>This is a test notification email from Adsbooster Admin System Health.</p>'
                );
                if (!empty($res['success'])) {
                    set_flash('success', "Test diagnostic email successfully sent to {$testTo}.");
                } else {
                    set_flash('error', "Failed to send email to {$testTo}. Check mail configuration. " . (string)($res['message'] ?? ''));
                }
            } else {
                set_flash('error', 'Invalid email address provided.');
            }
        } elseif ($act === 'clear_cache') {
            $cacheDir = __DIR__ . '/../cache';
            $cleared = 0;
            if (is_dir($cacheDir)) {
                foreach (glob($cacheDir . '/*') as $f) {
                    if (is_file($f)) {
                        unlink($f);
                        $cleared++;
                    }
                }
            }
            set_flash('success', "System temporary cache cleared ({$cleared} files purged).");
        }
    }
    redirect(url('admin/system-health'));
}

// Metrics
$totalCronRuns   = db()->count('cron_run_logs');
$successfulCrons = db()->count('cron_run_logs', "status='success'");
$cronHealthRate  = $totalCronRuns > 0 ? round(($successfulCrons / $totalCronRuns) * 100, 1) : 100;
$totalEmails     = db()->count('email_logs');
$emails24h       = db()->count('email_logs', 'DATE(sent_at) = CURDATE()');

// Live table count (was a hardcoded "77 Relational Tables Operational")
$tableCount = count(db()->fetchAll('SHOW TABLES'));

// Telemetry
$phpVersion    = phpversion();
$mysqlVersion  = db()->query('SELECT VERSION() as v')->fetch()['v'] ?? 'Unknown';
$diskFree      = @disk_free_space(__DIR__) ? round(disk_free_space(__DIR__) / 1024 / 1024 / 1024, 2) . ' GB' : 'Available';

$tab = $_GET['tab'] ?? 'cron';

// Cron logs
$cronLogs = db()->fetchAll(
    "SELECT * FROM cron_run_logs ORDER BY started_at DESC LIMIT 50"
);

// Email logs
$emailLogs = db()->fetchAll(
    "SELECT * FROM email_logs ORDER BY sent_at DESC LIMIT 50"
);

require_once __DIR__ . '/sidebar.php';
?>

<div class="row g-3 mb-4">
    <div class="col-xl-3 col-md-6">
        <div class="admin-card d-flex align-items-center gap-3">
            <div class="card-icon green"><i class="ph-bold ph-heartbeat"></i></div>
            <div>
                <div class="card-title">Automation Health</div>
                <div class="card-value"><?= $cronHealthRate ?>%</div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="admin-card d-flex align-items-center gap-3">
            <div class="card-icon blue"><i class="ph-bold ph-arrows-clockwise"></i></div>
            <div>
                <div class="card-title">Total Cron Runs</div>
                <div class="card-value"><?= number_format($totalCronRuns) ?></div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="admin-card d-flex align-items-center gap-3">
            <div class="card-icon yellow"><i class="ph-bold ph-envelope-simple"></i></div>
            <div>
                <div class="card-title">Transactional Emails</div>
                <div class="card-value"><?= number_format($totalEmails) ?></div>
            </div>
        </div>
    </div>
    <div class="col-xl-3 col-md-6">
        <div class="admin-card d-flex align-items-center gap-3">
            <div class="card-icon purple"><i class="ph-bold ph-hard-drives"></i></div>
            <div>
                <div class="card-title">Free Storage</div>
                <div class="card-value"><?= $diskFree ?></div>
            </div>
        </div>
    </div>
</div>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
    <div class="d-flex gap-2">
        <a href="?tab=cron" class="btn-admin <?= $tab === 'cron' ? 'btn-admin-green' : 'btn-admin-outline' ?>">
            <i class="ph-bold ph-clock-countdown"></i> Cron Automation Logs (<?= $totalCronRuns ?>)
        </a>
        <a href="?tab=emails" class="btn-admin <?= $tab === 'emails' ? 'btn-admin-green' : 'btn-admin-outline' ?>">
            <i class="ph-bold ph-paper-plane-tilt"></i> Email Delivery Hub (<?= $totalEmails ?>)
        </a>
        <a href="?tab=telemetry" class="btn-admin <?= $tab === 'telemetry' ? 'btn-admin-green' : 'btn-admin-outline' ?>">
            <i class="ph-bold ph-gauge"></i> Server Diagnostics & Cache
        </a>
    </div>
</div>

<?php if ($tab === 'cron'): ?>
    <div class="admin-card mb-4">
        <h6 class="text-white fw-bold mb-3">On-Demand Cron Job Dispatcher</h6>
        <div class="row g-3">
            <div class="col-md-3">
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="trigger_cron">
                    <input type="hidden" name="job" value="auto_buyer">
                    <button type="submit" class="btn-admin btn-admin-green w-100 py-2 justify-content-center">
                        <i class="ph-bold ph-lightning"></i> Auto-Buyer Engine
                    </button>
                </form>
            </div>
            <div class="col-md-3">
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="trigger_cron">
                    <input type="hidden" name="job" value="metrics_sync">
                    <button type="submit" class="btn-admin btn-admin-blue w-100 py-2 justify-content-center">
                        <i class="ph-bold ph-chart-line-up"></i> Ad Metrics Sync
                    </button>
                </form>
            </div>
            <div class="col-md-3">
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="trigger_cron">
                    <input type="hidden" name="job" value="social_posts">
                    <button type="submit" class="btn-admin btn-admin-yellow w-100 py-2 justify-content-center">
                        <i class="ph-bold ph-share-network"></i> Social Post Worker
                    </button>
                </form>
            </div>
            <div class="col-md-3">
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="trigger_cron">
                    <input type="hidden" name="job" value="capi_flush">
                    <button type="submit" class="btn-admin btn-admin-outline w-100 py-2 justify-content-center">
                        <i class="ph-bold ph-broadcast"></i> CAPI Events Flush
                    </button>
                </form>
            </div>
        </div>
    </div>

    <div class="admin-card">
        <h6 class="text-white fw-bold mb-3">Cron Worker Run History</h6>
        <?php if (empty($cronLogs)): ?>
            <p class="text-muted py-4 text-center">No cron executions logged yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Job Name</th>
                            <th>Started At</th>
                            <th>Finished At</th>
                            <th>Status</th>
                            <th>Execution Summary & Notes</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($cronLogs as $cl): ?>
                            <tr>
                                <td>
                                    <div class="text-white fw-semibold font-monospace small">
                                        <i class="ph-bold ph-terminal-window text-info"></i> <?= htmlspecialchars($cl['job_name']) ?>
                                    </div>
                                </td>
                                <td class="text-muted small">
                                    <?= dt($cl['started_at'], 'M j, Y H:i:s') ?>
                                </td>
                                <td class="text-muted small">
                                    <?= $cl['finished_at'] ? dt($cl['finished_at'], 'M j, Y H:i:s') : 'Running...' ?>
                                </td>
                                <td>
                                    <span class="badge-status <?= $cl['status'] === 'success' ? 'active' : ($cl['status'] === 'running' ? 'in_progress' : 'rejected') ?>">
                                        <?= ucfirst($cl['status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <div class="text-white small"><?= htmlspecialchars($cl['notes'] ?? 'Completed successfully') ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'emails'): ?>
    <div class="admin-card mb-4">
        <h6 class="text-white fw-bold mb-3">Diagnostic Email Dispatch</h6>
        <form method="POST" class="d-flex gap-2">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="send_test_email">
            <input type="email" name="test_email" class="form-control-admin flex-grow-1" placeholder="Enter recipient email address..." required>
            <button type="submit" class="btn-admin btn-admin-green">
                <i class="ph-bold ph-paper-plane-right"></i> Send Diagnostic Test
            </button>
        </form>
    </div>

    <div class="admin-card">
        <h6 class="text-white fw-bold mb-3">Transactional Email Dispatch Log</h6>
        <?php if (empty($emailLogs)): ?>
            <p class="text-muted py-4 text-center">No transactional emails logged.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="admin-table">
                    <thead>
                        <tr>
                            <th>Recipient</th>
                            <th>Subject</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Sent At</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($emailLogs as $el): ?>
                            <tr>
                                <td>
                                    <div class="text-white fw-semibold small"><?= htmlspecialchars($el['recipient']) ?></div>
                                </td>
                                <td style="max-width: 300px;">
                                    <div class="text-white small text-truncate"><?= htmlspecialchars($el['subject']) ?></div>
                                </td>
                                <td>
                                    <span class="badge bg-dark border border-secondary text-info small text-uppercase">
                                        <?= htmlspecialchars($el['type'] ?? 'NOTIFICATION') ?>
                                    </span>
                                </td>
                                <td>
                                    <span class="badge-status <?= ($el['status'] ?? '') === 'sent' ? 'active' : 'pending' ?>">
                                        <?= ucfirst($el['status'] ?? 'sent') ?>
                                    </span>
                                </td>
                                <td class="text-muted small">
                                    <?= dt($el['sent_at'], 'M j, Y H:i:s') ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

<?php else: ?>
    <div class="row g-3">
        <div class="col-lg-6">
            <div class="admin-card">
                <h6 class="text-white fw-bold mb-3">System & Server Environment</h6>
                <table class="admin-table">
                    <tbody>
                        <tr>
                            <td class="text-muted">PHP Version</td>
                            <td class="text-white fw-semibold"><?= $phpVersion ?></td>
                        </tr>
                        <tr>
                            <td class="text-muted">MySQL Server</td>
                            <td class="text-white fw-semibold"><?= htmlspecialchars($mysqlVersion) ?></td>
                        </tr>
                        <tr>
                            <td class="text-muted">Web Server / Host</td>
                            <td class="text-white fw-semibold"><?= htmlspecialchars($_SERVER['SERVER_SOFTWARE'] ?? 'Apache / Laragon') ?></td>
                        </tr>
                        <tr>
                            <td class="text-muted">OPcache Status</td>
                            <td class="<?= function_exists('opcache_get_status') && @opcache_get_status() ? 'text-success' : 'text-warning' ?> fw-semibold">
                                <?= function_exists('opcache_get_status') && @opcache_get_status() ? 'Enabled & Active' : 'Disabled / Unavailable' ?>
                            </td>
                        </tr>
                        <tr>
                            <td class="text-muted">Active Database Tables</td>
                            <td class="text-info fw-semibold"><?= number_format($tableCount) ?> Relational Tables Operational</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="col-lg-6">
            <div class="admin-card">
                <h6 class="text-white fw-bold mb-3">Maintenance & Storage Operations</h6>
                <p class="text-muted small">Purge temporary compile caches, expired session artifacts, and scratch logs to optimize server execution speeds.</p>
                
                <form method="POST" class="mb-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="clear_cache">
                    <button type="submit" class="btn-admin btn-admin-yellow w-100 py-2 justify-content-center">
                        <i class="ph-bold ph-broom"></i> Clear Application Cache & Temp Files
                    </button>
                </form>

                <div class="alert alert-dark border border-secondary text-muted small mb-0">
                    <i class="ph-bold ph-info"></i> All database tables are automatically managed with foreign keys and parameterized PDO connection pooling.
                </div>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php require_once __DIR__ . '/footer.php'; ?>
