<?php
declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';

$userId = current_user_id();

$leadStatuses = ['new', 'contacted', 'qualified', 'converted', 'spam'];

// ── Status update (ownership-scoped) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token. Refresh the page and try again.');
    } else {
        $leadId = (int)($_POST['lead_id'] ?? 0);
        $status = trim((string)($_POST['status'] ?? ''));
        if (!in_array($status, $leadStatuses, true)) {
            set_flash('error', 'Choose a valid lead status.');
        } else {
            $affected = db()->query(
                "UPDATE lead_form_submissions SET status = ? WHERE id = ? AND user_id = ?",
                [$status, $leadId, $userId]
            )->rowCount();
            set_flash($affected > 0 ? 'success' : 'error', $affected > 0 ? 'Lead status updated.' : 'Lead not found.');
        }
    }
    redirect(url('leads'));
}

// ── CSV export (ownership-scoped, all fields) ──
if (($_GET['action'] ?? '') === 'export') {
    $rows = db()->fetchAll(
        "SELECT l.*, c.campaign_name
           FROM lead_form_submissions l
           LEFT JOIN ad_campaigns c ON c.id = l.campaign_id
          WHERE l.user_id = ?
          ORDER BY l.id DESC",
        [$userId]
    );

    // Union of every submitted field key across the user's leads → columns.
    $fieldKeys = [];
    foreach ($rows as $row) {
        $decoded = json_decode((string)$row['fields_json'], true) ?: [];
        foreach (array_keys($decoded) as $key) {
            $key = (string)$key;
            if ($key !== '' && !in_array($key, $fieldKeys, true)) {
                $fieldKeys[] = $key;
            }
        }
    }

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="adsbooster-leads-' . date('Ymd-His') . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fputcsv($out, array_merge(
        ['Captured at', 'Campaign', 'Status'],
        $fieldKeys
    ));
    foreach ($rows as $row) {
        $decoded = json_decode((string)$row['fields_json'], true) ?: [];
        $cells = [
            (string)($row['captured_at'] ?? $row['created_at']),
            (string)($row['campaign_name'] ?? ''),
            (string)$row['status'],
        ];
        foreach ($fieldKeys as $key) {
            $value = $decoded[$key] ?? '';
            if (is_array($value)) {
                $value = implode(', ', array_map('strval', $value));
            }
            $cells[] = (string)$value;
        }
        fputcsv($out, $cells);
    }
    fclose($out);
    exit;
}

// ── List (paginated) ──
$page     = max(1, (int)($_GET['page'] ?? 1));
$perPage  = 50;
$offset   = ($page - 1) * $perPage;
$statRow  = db()->fetchOne(
    "SELECT COUNT(*) AS total FROM lead_form_submissions WHERE user_id = ?",
    [$userId]
);
$total    = (int)($statRow['total'] ?? 0);
$pages    = max(1, (int)ceil($total / $perPage));
$page     = min($page, $pages);

$leads = db()->fetchAll(
    "SELECT l.*, c.campaign_name
       FROM lead_form_submissions l
       LEFT JOIN ad_campaigns c ON c.id = l.campaign_id
      WHERE l.user_id = ?
      ORDER BY l.id DESC
      LIMIT {$perPage} OFFSET {$offset}",
    [$userId]
);

$convertedCount = (int)(db()->fetchOne(
    "SELECT COUNT(*) AS total FROM lead_form_submissions WHERE user_id = ? AND status IN ('qualified','converted')",
    [$userId]
)['total'] ?? 0);

$pageTitle = 'Leads — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:24px;display:flex;justify-content:space-between;align-items:flex-start;gap:16px;flex-wrap:wrap;">
        <div>
            <h1 class="page-title mb-1"><i class="ph-bold ph-user-list text-accent me-2"></i> Lead Inbox</h1>
            <p class="page-subtitle mb-0">Submissions collected by your Meta instant lead forms, reported by the Zernio gateway.</p>
        </div>
        <div style="display:flex;gap:10px;flex-wrap:wrap;">
            <a href="<?= url('create-ad') ?>" class="btn btn-sm btn-accent rounded-pill px-3">
                <i class="ph ph-plus me-1"></i> Lead-form campaign
            </a>
            <?php if ($total > 0): ?>
            <a href="<?= url('leads') ?>?action=export" class="btn btn-sm btn-outline-dark rounded-pill px-3">
                <i class="ph ph-download-simple me-1"></i> Export CSV
            </a>
            <?php endif; ?>
        </div>
    </div>

    <?php if (!empty($_SESSION['flash'])): /* flash rendered by app_header */ endif; ?>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card-dark p-3 rounded-4" style="background:var(--surface-card,#141416);border:1px solid var(--border,#26262b);">
                <div style="font-size:12px;color:var(--fg3);font-weight:600;">TOTAL LEADS</div>
                <div style="font-size:26px;font-weight:800;color:#fff;"><?= number_format($total) ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card-dark p-3 rounded-4" style="background:var(--surface-card,#141416);border:1px solid var(--border,#26262b);">
                <div style="font-size:12px;color:var(--fg3);font-weight:600;">QUALIFIED / CONVERTED</div>
                <div style="font-size:26px;font-weight:800;color:var(--accent);"><?= number_format($convertedCount) ?></div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card-dark p-3 rounded-4" style="background:var(--surface-card,#141416);border:1px solid var(--border,#26262b);">
                <div style="font-size:12px;color:var(--fg3);font-weight:600;">PIPELINE</div>
                <div style="font-size:13px;color:var(--fg2);margin-top:6px;">Leads land here after a lead-form campaign goes live and the gateway reports submissions. Nothing is fabricated before that.</div>
            </div>
        </div>
    </div>

    <div class="card-dark p-4 rounded-4" style="background:var(--surface-card,#141416);border:1px solid var(--border,#26262b);">
        <?php if (empty($leads)): ?>
            <div style="text-align:center;padding:48px 16px;">
                <i class="ph ph-tray" style="font-size:44px;color:var(--fg3);"></i>
                <div style="font-size:16px;font-weight:700;color:#fff;margin-top:12px;">No leads yet</div>
                <div style="font-size:13px;color:var(--fg3);max-width:460px;margin:8px auto 0;">
                    Create a campaign with the <strong>Lead Form</strong> destination, go live, and submissions collected inside Meta will appear here automatically.
                </div>
                <a href="<?= url('create-ad') ?>" class="btn btn-sm btn-accent rounded-pill px-4 mt-3" style="font-weight:700;">
                    <i class="ph ph-rocket-launch me-1"></i> Create lead-form campaign
                </a>
            </div>
        <?php else: ?>
            <div style="overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;font-size:13px;">
                    <thead>
                        <tr style="border-bottom:1px solid var(--border,#26262b);">
                            <th style="text-align:left;padding:10px 12px;color:var(--fg3);font-weight:700;font-size:11.5px;text-transform:uppercase;">Captured</th>
                            <th style="text-align:left;padding:10px 12px;color:var(--fg3);font-weight:700;font-size:11.5px;text-transform:uppercase;">Campaign</th>
                            <th style="text-align:left;padding:10px 12px;color:var(--fg3);font-weight:700;font-size:11.5px;text-transform:uppercase;">Details</th>
                            <th style="text-align:left;padding:10px 12px;color:var(--fg3);font-weight:700;font-size:11.5px;text-transform:uppercase;">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($leads as $lead):
                            $fields = json_decode((string)$lead['fields_json'], true) ?: [];
                        ?>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.05);">
                            <td style="padding:12px;color:var(--fg2);white-space:nowrap;vertical-align:top;">
                                <?= e(date('M j, Y H:i', strtotime((string)($lead['captured_at'] ?? $lead['created_at'])))) ?>
                            </td>
                            <td style="padding:12px;color:#fff;font-weight:600;vertical-align:top;">
                                <?= e((string)($lead['campaign_name'] ?? 'Campaign #' . (int)$lead['campaign_id'])) ?>
                            </td>
                            <td style="padding:12px;vertical-align:top;">
                                <?php if (empty($fields)): ?>
                                    <span style="color:var(--fg3);">No field data reported.</span>
                                <?php else: foreach ($fields as $fKey => $fValue):
                                    if (is_array($fValue)) { $fValue = implode(', ', array_map('strval', $fValue)); } ?>
                                    <div style="margin-bottom:3px;">
                                        <span style="color:var(--fg3);font-size:11.5px;"><?= e((string)$fKey) ?>:</span>
                                        <span style="color:var(--fg);"><?= e((string)$fValue) ?></span>
                                    </div>
                                <?php endforeach; endif; ?>
                            </td>
                            <td style="padding:12px;vertical-align:top;">
                                <form method="POST" action="<?= url('leads') ?>" style="display:flex;gap:6px;align-items:center;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update_status">
                                    <input type="hidden" name="lead_id" value="<?= (int)$lead['id'] ?>">
                                    <select name="status" class="form-select form-select-sm" style="background:var(--bg,#0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;font-size:12px;padding:5px 8px;">
                                        <?php foreach ($leadStatuses as $st): ?>
                                        <option value="<?= e($st) ?>" <?= $lead['status'] === $st ? 'selected' : '' ?>><?= e(ucfirst($st)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn btn-sm btn-outline-dark rounded-pill px-2" title="Save status" style="font-size:11px;">
                                        <i class="ph ph-check"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <?php if ($pages > 1): ?>
            <div style="display:flex;justify-content:space-between;align-items:center;margin-top:16px;flex-wrap:wrap;gap:10px;">
                <span style="font-size:12px;color:var(--fg3);">Page <?= $page ?> of <?= $pages ?> · <?= number_format($total) ?> leads</span>
                <div style="display:flex;gap:8px;">
                    <?php if ($page > 1): ?>
                    <a href="<?= url('leads') ?>?page=<?= $page - 1 ?>" class="btn btn-sm btn-outline-dark rounded-pill px-3">← Previous</a>
                    <?php endif; ?>
                    <?php if ($page < $pages): ?>
                    <a href="<?= url('leads') ?>?page=<?= $page + 1 ?>" class="btn btn-sm btn-outline-dark rounded-pill px-3">Next →</a>
                    <?php endif; ?>
                </div>
            </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
