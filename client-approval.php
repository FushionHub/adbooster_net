<?php
declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/modules/agency_engine.php';

$token = trim($_GET['token'] ?? '');
if (empty($token)) {
    die("Access token missing or invalid.");
}

// Only an ACTIVE client account may use its portal token — a paused or
// pending account's magic link must stop working immediately.
$client = db()->fetch(
    "SELECT * FROM agency_client_accounts WHERE access_token = ? AND status = 'active'",
    [$token]
);
if (!$client) {
    die("Invalid or expired client portal access token.");
}

$agencyId = (int)$client['agency_user_id'];
$portal = AgencyEngine::getAgencyPortal($agencyId);
$approvals = db()->fetchAll("SELECT * FROM agency_client_approvals WHERE client_account_id = ? ORDER BY created_at DESC", [(int)$client['id']]);

// Live read-only report for the linked client account (last 30 days of
// gateway-synced metrics). Empty honestly when no Adsbooster user is
// linked or no metrics exist yet — never fabricated numbers.
$liveReport = null;
$liveReportCampaigns = [];
$clientUserId = (int)($client['client_user_id'] ?? 0);
if ($clientUserId > 0) {
    try {
        $liveReport = db()->fetchOne(
            "SELECT COALESCE(SUM(m.impressions),0) AS impressions, COALESCE(SUM(m.clicks),0) AS clicks,
                    COALESCE(SUM(m.spend),0) AS spend, COALESCE(SUM(m.conversions),0) AS conversions, SUM(m.revenue) AS revenue
               FROM campaign_metrics_daily m JOIN ad_campaigns c ON c.id = m.campaign_id
              WHERE c.user_id = ? AND m.date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)",
            [$clientUserId]
        );
        $liveReportCampaigns = db()->fetchAll(
            "SELECT c.campaign_name, c.campaign_type, c.status, COALESCE(SUM(m.spend),0) AS spend,
                    COALESCE(SUM(m.conversions),0) AS conversions, SUM(m.revenue) AS revenue
               FROM campaign_metrics_daily m JOIN ad_campaigns c ON c.id = m.campaign_id
              WHERE c.user_id = ? AND m.date >= DATE_SUB(CURDATE(), INTERVAL 30 DAY)
              GROUP BY c.id ORDER BY spend DESC LIMIT 10",
            [$clientUserId]
        );
    } catch (\Throwable $e) {
        $liveReport = null;
        $liveReportCampaigns = [];
    }
}

// Handle Client Action (Approve / Request Revision)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['approval_id'])) {
    // A failed CSRF check is a 403, not a silent no-op: the old code
    // swallowed it and rendered a page with no decision recorded.
    if (!csrf_verify()) {
        http_response_code(403);
        die('Your approval session expired. Please reload this page and try again.');
    }

    $approvalId = (int)$_POST['approval_id'];
    // The decision MUST be stated. The old code defaulted a missing
    // `client_action` to 'approved', so a malformed POST silently approved
    // the deliverable for the client.
    $clientAction = trim((string)($_POST['client_action'] ?? ''));
    $feedback = trim((string)($_POST['client_feedback'] ?? ''));

    // Only the two real decisions are storable (the column is an ENUM).
    if (!in_array($clientAction, ['approved', 'rejected_revision'], true)) {
        set_flash('error', 'Invalid approval action.');
        redirect(url('client-approval', ['token' => $token]));
    }

    // Only a PENDING deliverable owned by THIS client can be decided, and
    // only once — a replayed approval must not re-notify the agency or
    // overwrite a decision the client already made.
    $updated = db()->update('agency_client_approvals', [
        'approval_status' => $clientAction,
        'client_feedback' => $feedback,
        'approved_at' => $clientAction === 'approved' ? date('Y-m-d H:i:s') : null
    ], 'id = ? AND client_account_id = ? AND approval_status = ?', [$approvalId, (int)$client['id'], 'pending']);

    if ($updated === 0) {
        // Either the deliverable does not exist, belongs to another client,
        // or was already decided. Never report success for a no-op.
        set_flash('error', 'That deliverable is no longer awaiting your review. Refresh to see its current status.');
        redirect(url('client-approval', ['token' => $token]));
    }

    // Tell the agency what the client decided — the success message below
    // promises this, so it has to actually happen.
    $notified = false;
    try {
        require_once __DIR__ . '/modules/notifier.php';
        $apRow = db()->fetchOne("SELECT title FROM agency_client_approvals WHERE id = ?", [$approvalId]);
        $apTitle = (string)($apRow['title'] ?? 'Deliverable');
        $notified = (bool)Notifier::inApp(
            $agencyId,
            'agency_approval',
            $clientAction === 'approved'
                ? 'Client approved: ' . $apTitle
                : 'Client requested changes: ' . $apTitle,
            $clientAction === 'approved'
                ? $client['client_name'] . ' approved the deliverable.'
                : ($feedback !== ''
                    ? $client['client_name'] . ' requested changes: ' . mb_substr($feedback, 0, 300)
                    : $client['client_name'] . ' requested changes.'),
            '/agency-portal.php'
        );
    } catch (\Throwable $e) {
        error_log('Agency approval notification failed: ' . $e->getMessage());
    }

    if ($clientAction === 'approved') {
        set_flash('success', $notified
            ? 'Deliverable approved successfully — the agency has been notified.'
            : 'Deliverable approved successfully. The agency will see it on their next sign-in (we could not send the instant notification).');
    } else {
        set_flash('success', $notified
            ? 'Revision feedback submitted to the agency.'
            : 'Revision feedback submitted. The agency will see it on their next sign-in (we could not send the instant notification).');
    }
    redirect(url('client-approval', ['token' => $token]));
}

$primaryColor = $portal['brand_primary_color'] ?? '#c8ff00';
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= e($portal['portal_name']) ?> — Client Review Portal</title>
  <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
  <link rel="stylesheet" href="https://unpkg.com/@phosphor-icons/web@2.1.1/src/regular/style.css">
  <style>
    body { background: #080c14; color: #fff; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
    .bg-surface-card { background: #0d1524; border: 1px solid rgba(255,255,255,0.08); }
    .btn-brand { background: <?= e($primaryColor) ?>; color: #000; font-weight: 700; }
    .btn-brand:hover { background: <?= e($primaryColor) ?>; opacity: 0.9; }
  </style>
</head>
<body>

<div class="container py-5" style="max-width: 900px;">
  <!-- Agency Whitelabel Header -->
  <div class="d-flex flex-wrap justify-content-between align-items-center mb-4 pb-3 border-bottom border-secondary border-opacity-25 gap-3">
    <div class="d-flex align-items-center gap-3">
      <div class="p-2 rounded-3 bg-dark border border-secondary border-opacity-25">
        <i class="ph ph-buildings fs-3" style="color: <?= e($primaryColor) ?>;"></i>
      </div>
      <div>
        <h4 class="fw-bold mb-0 text-white"><?= e($portal['portal_name']) ?></h4>
        <small class="text-secondary">Client Portal for <strong class="text-white"><?= e($client['client_name']) ?> (<?= e($client['client_company']) ?>)</strong></small>
      </div>
    </div>
    <span class="badge bg-success-subtle text-success px-3 py-2 rounded-pill fw-bold">
      <i class="ph ph-lock-key-open me-1"></i> Secure Session Active
    </span>
  </div>

  <!-- Flash Notification -->
  <?php if ($msg = get_flash('success')): ?>
  <div class="alert alert-success bg-success bg-opacity-20 border-success text-white rounded-3 mb-4">
    <i class="ph ph-check-circle me-1"></i> <?= e($msg) ?>
  </div>
  <?php endif; ?>
  <?php if ($err = get_flash('error')): ?>
  <div class="alert alert-danger bg-danger bg-opacity-20 border-danger text-white rounded-3 mb-4">
    <i class="ph ph-warning-circle me-1"></i> <?= e($err) ?>
  </div>
  <?php endif; ?>

  <!-- Welcome Banner -->
  <div class="card bg-surface-card rounded-4 p-4 mb-4">
    <h5 class="fw-bold mb-1" style="color: <?= e($primaryColor) ?>;"><?= e($portal['welcome_headline']) ?></h5>
    <p class="text-secondary small mb-0">Please review the creative drafts and campaign schedules prepared by your marketing team below. You can approve in 1 click or request specific revisions.</p>
  </div>

  <!-- Live report (read-only, last 30 days) -->
  <div class="card bg-surface-card rounded-4 p-4 mb-4">
    <h5 class="fw-bold mb-2" style="color: <?= e($primaryColor) ?>;"><i class="ph ph-chart-line-up me-1"></i>Live Performance (last 30 days)</h5>
    <?php if ($liveReport === null): ?>
      <p class="text-secondary small mb-0">No live Adsbooster account is linked to this portal yet, so there is no performance data to show. Your agency can link your account to enable this report.</p>
    <?php elseif ((float)($liveReport['spend'] ?? 0) <= 0 && (int)($liveReport['impressions'] ?? 0) <= 0): ?>
      <p class="text-secondary small mb-0">No ad metrics have synced in the last 30 days yet. Numbers will appear here automatically once campaigns run through the connected ad accounts.</p>
    <?php else: ?>
      <div class="row g-3 mb-3">
        <?php foreach ([
          'Impressions' => number_format((int)$liveReport['impressions']),
          'Clicks' => number_format((int)$liveReport['clicks']),
          'Ad Spend' => '$' . number_format((float)$liveReport['spend'], 2),
          'Conversions' => number_format((int)$liveReport['conversions']),
          'Revenue' => isset($liveReport['revenue']) && $liveReport['revenue'] !== null ? '$' . number_format((float)$liveReport['revenue'], 2) : 'Not reported',
          'ROAS' => (isset($liveReport['revenue']) && $liveReport['revenue'] !== null && (float)$liveReport['spend'] > 0) ? number_format((float)$liveReport['revenue'] / (float)$liveReport['spend'], 2) . '×' : 'Not reported',
        ] as $label => $value): ?>
        <div class="col-6 col-md-4"><div class="border border-secondary border-opacity-25 rounded-3 p-3 h-100"><div class="fs-5 fw-bold text-white"><?= e((string)$value) ?></div><div class="text-secondary small"><?= e($label) ?></div></div></div>
        <?php endforeach; ?>
      </div>
      <?php if ($liveReportCampaigns !== []): ?>
      <div class="table-responsive">
        <table class="table table-dark table-sm align-middle small mb-0">
          <thead><tr><th>Campaign</th><th>Network</th><th>Status</th><th>Spend</th><th>Conv.</th><th>Revenue</th></tr></thead>
          <tbody>
          <?php foreach ($liveReportCampaigns as $lc): ?>
            <tr><td class="text-white"><?= e((string)$lc['campaign_name']) ?></td><td class="text-secondary"><?= e(ucfirst((string)$lc['campaign_type'])) ?></td><td class="text-secondary"><?= e(ucfirst((string)$lc['status'])) ?></td><td class="text-secondary">$<?= number_format((float)$lc['spend'], 2) ?></td><td class="text-secondary"><?= number_format((int)$lc['conversions']) ?></td><td class="text-secondary"><?= isset($lc['revenue']) && $lc['revenue'] !== null ? '$' . number_format((float)$lc['revenue'], 2) : '—' ?></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
      <?php endif; ?>
    <?php endif; ?>
  </div>

  <!-- Approvals List -->
  <h5 class="fw-bold mb-3 d-flex align-items-center gap-2">
    <i class="ph ph-files" style="color: <?= e($primaryColor) ?>;"></i> Pending Campaign & Creative Deliverables
  </h5>

  <?php if (empty($approvals)): ?>
  <!-- Honest empty state: nothing has been sent for review yet. -->
  <div class="card bg-surface-card rounded-4 p-5 mb-4 text-center">
    <i class="ph ph-inbox fs-1 text-secondary mb-2 d-block"></i>
    <h5 class="fw-bold text-white mb-1">Nothing awaiting your review</h5>
    <p class="text-secondary small mb-0">When your agency sends a campaign, creative or performance report for approval, it will appear here for review.</p>
  </div>
  <?php else: ?>
    <?php foreach ($approvals as $ap): ?>
    <?php
      $preview = json_decode((string)($ap['preview_data'] ?? '{}'), true);
      $preview = is_array($preview) ? $preview : [];
      $apStatus = (string)$ap['approval_status'];
    ?>
    <div class="card bg-surface-card rounded-4 p-4 mb-3">
      <div class="d-flex justify-content-between align-items-start mb-2">
        <div>
          <span class="badge bg-info-subtle text-info mb-1"><?= ucwords(str_replace('_', ' ', e($ap['item_type']))) ?></span>
          <h5 class="fw-bold text-white mb-0"><?= e($ap['title']) ?></h5>
          <?php if (!empty($preview['budget'])): ?>
            <small class="text-secondary">Budget: <?= price_ngn_fmt((float)$preview['budget']) ?> / month</small>
          <?php endif; ?>
        </div>
        <span class="badge <?= $apStatus === 'approved' ? 'bg-success' : ($apStatus === 'rejected_revision' ? 'bg-danger text-white' : 'bg-warning text-dark') ?>">
          <?= $apStatus === 'rejected_revision' ? 'CHANGES REQUESTED' : strtoupper(e($apStatus)) ?>
        </span>
      </div>

      <?php if (!empty($preview['platforms']) || !empty($preview['notes'])): ?>
      <div class="p-3 rounded-3 bg-dark border border-secondary border-opacity-25 mb-3">
        <?php if (!empty($preview['platforms'])): ?>
          <h6 class="fw-bold small text-white mb-1">Channels</h6>
          <p class="text-secondary small mb-2"><?= e(implode(' · ', array_map('strval', (array)$preview['platforms']))) ?></p>
        <?php endif; ?>
        <?php if (!empty($preview['notes'])): ?>
          <h6 class="fw-bold small text-white mb-1">Brief</h6>
          <p class="text-secondary small mb-0"><?= nl2br(e((string)$preview['notes'])) ?></p>
        <?php endif; ?>
      </div>
      <?php endif; ?>

      <?php if (!empty($ap['client_feedback'])): ?>
        <p class="text-secondary small mb-0"><i class="ph ph-chat-circle-dots me-1"></i><em>Your feedback:</em> <?= e($ap['client_feedback']) ?></p>
      <?php endif; ?>

      <?php if ($apStatus === 'pending'): ?>
      <form method="POST" action="<?= e(url('client-approval', ['token' => $token])) ?>" class="mt-3">
        <?= csrf_field() ?>
        <input type="hidden" name="approval_id" value="<?= $ap['id'] ?>">
        <div class="mb-3">
          <textarea name="client_feedback" rows="2" class="form-control bg-dark text-white border-secondary border-opacity-25" placeholder="Optional notes or feedback for your agency..."></textarea>
        </div>
        <div class="d-flex gap-2">
          <button type="submit" name="client_action" value="approved" class="btn btn-brand">
            <i class="ph ph-check-circle me-1"></i> Approve Deliverable
          </button>
          <button type="submit" name="client_action" value="rejected_revision" class="btn btn-outline-secondary">
            Request Changes
          </button>
        </div>
      </form>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
  <?php endif; ?>

  <footer class="mt-5 text-center text-secondary small pt-3 border-top border-secondary border-opacity-25">
    Powered by <?= e($portal['portal_name']) ?> Whitelabel Infrastructure.
  </footer>
</div>

<?php require_once __DIR__ . '/includes/cookie_consent.php'; ?>
</body>
</html>
