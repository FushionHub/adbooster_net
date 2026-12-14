<?php
declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/AsyncQueue.php';

$userId = current_user_id();
$account = db()->fetchOne(
    "SELECT id, external_account_id, display_name
       FROM connected_accounts
      WHERE user_id = ? AND gateway_provider = 'zernio'
        AND account_type = 'organic_profile'
        AND platform_name = 'google_business' AND status = 'connected'
      ORDER BY id DESC LIMIT 1",
    [$userId]
);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token. Refresh the page and try again.');
    } elseif (!$account) {
        set_flash('error', 'Connect a verified Google Business Profile before publishing.');
    } else {
        $content = trim((string)($_POST['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 1500) {
            set_flash('error', 'Write an update of 1–1,500 characters.');
        } else {
            $idempotencyKey = 'gbp_' . bin2hex(random_bytes(16));
            $jobId = AsyncQueue::push(
                $userId,
                'zernio_google_business_post',
                [
                    'account_id' => (string)$account['external_account_id'],
                    'content' => $content,
                    'idempotency_key' => $idempotencyKey,
                ],
                null,
                'google-business-post:' . $idempotencyKey
            );
            if ($jobId > 0) {
                set_flash('success', 'Google Business update queued. The worker will publish it and report any gateway refusal.');
            } else {
                set_flash('error', 'The update could not be queued. No post was sent.');
            }
        }
    }
    redirect(url('google-business'));
}

$recentJobs = db()->fetchAll(
    "SELECT id, status, error_log, created_at
       FROM async_job_queue
      WHERE user_id = ? AND job_type = 'zernio_google_business_post'
      ORDER BY id DESC LIMIT 10",
    [$userId]
);

$pageTitle = 'Google Business Profile — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:24px">
        <div>
            <h1 class="page-title">Google Business Profile</h1>
            <p class="page-subtitle">Connect and publish profile updates through Zernio. Requests are queued; no gateway call runs in this page request.</p>
        </div>
        <a href="<?= e(url('social-connect')) ?>" class="btn-outline-dark btn-sm">Manage connections</a>
    </div>

    <div class="card-dark p-4 mb-4">
        <?php if ($account): ?>
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <div>
                    <div class="fw-bold text-white"><?= e((string)$account['display_name']) ?></div>
                    <div class="text-white-50 small">Verified Zernio account · <?= e((string)$account['external_account_id']) ?></div>
                </div>
                <span class="badge-status badge-active">Connected</span>
            </div>
            <form method="POST">
                <?= csrf_field() ?>
                <label for="gbp_content" class="form-label text-white">Business update</label>
                <textarea id="gbp_content" name="content" class="form-control mb-2" rows="5" maxlength="1500" required placeholder="Share an update with your customers."></textarea>
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <small class="text-white-50">Text-only updates; maximum 1,500 characters. A queued job may be held in sandbox mode.</small>
                    <button type="submit" class="btn-accent">Queue update</button>
                </div>
            </form>
        <?php else: ?>
            <h2 class="h5 text-white">Connect your profile</h2>
            <p class="text-white-50">Authorize Google Business Profile through Zernio. Adsbooster records the connection only after the returned account is verified.</p>
            <a href="<?= e(url('social-connect')) ?>" class="btn-accent">Open channel connections</a>
        <?php endif; ?>
    </div>

    <div class="card-dark p-4">
        <h2 class="h5 text-white mb-3">Recent updates</h2>
        <?php if (!$recentJobs): ?>
            <p class="text-white-50 mb-0">No Google Business updates queued yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-dark table-hover align-middle mb-0">
                    <thead><tr><th>Job</th><th>Status</th><th>Details</th><th>Queued</th></tr></thead>
                    <tbody>
                    <?php foreach ($recentJobs as $job): ?>
                        <tr>
                            <td>#<?= (int)$job['id'] ?></td>
                            <td><?= e((string)$job['status']) ?></td>
                            <td><?= e((string)($job['error_log'] ?? '')) ?></td>
                            <td><?= e((string)$job['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
