<?php declare(strict_types=1);

/**
 * Platform Audit Log — admin/audit-log.php
 *
 * Super-admin-only viewer over admin_audit_log (user suspensions,
 * reactivations, deletions, credit adjustments, platform-role changes) and
 * the most recent workspace team actions. Recorded by admin/users.php and
 * modules/team.php — this page only reads.
 */

require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/team.php';

// Platform role history is privileged: a normal admin must not read who
// granted or revoked admin rights.
if (!is_superadmin()) {
    http_response_code(403);
    $pageTitle = 'Audit Log';
    require_once __DIR__ . '/sidebar.php';
    echo '<div class="admin-card p-5 text-center"><h5 class="text-white fw-bold">Super admin only</h5><p class="text-muted mb-0">The platform audit log is restricted to super admin accounts.</p></div>';
    require_once __DIR__ . '/footer.php';
    exit;
}

$pageTitle = 'Platform Audit Log';

$adminTrail = TeamManager::adminAuditTrail(150);
$teamTrail  = [];
try {
    $teamTrail = db()->fetchAll(
        'SELECT a.*, u.full_name AS actor_name, ow.full_name AS owner_name
           FROM team_audit_log a
           LEFT JOIN users u ON u.id = a.actor_id
           LEFT JOIN users ow ON ow.id = a.owner_id
          ORDER BY a.id DESC LIMIT 50'
    );
} catch (\Throwable $e) {
    $teamTrail = [];
}

require_once __DIR__ . '/sidebar.php';
?>

<div class="d-flex flex-wrap align-items-center justify-content-between gap-3 mb-4">
    <div>
        <h5 class="text-white fw-bold mb-1">Platform Audit Log</h5>
        <p class="text-muted mb-0" style="font-size:0.85rem;">Sensitive admin actions: user suspensions, deletions, credit adjustments and platform-role changes — with the acting admin, target and IP.</p>
    </div>
    <span class="badge-status active"><?= count($adminTrail) ?> entries</span>
</div>

<div class="admin-card mb-4">
    <h6 class="text-white fw-bold mb-3">Admin Actions</h6>
    <?php if (!$adminTrail): ?>
        <p class="text-muted mb-0">No admin actions recorded yet. Suspensions, deletions, credit top-ups and role changes appear here as they happen.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr><th>When</th><th>Action</th><th>Admin</th><th>Target</th><th>Details</th><th>IP</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($adminTrail as $a): ?>
                    <tr>
                        <td class="text-muted" style="white-space:nowrap;"><?= dt($a['created_at'] ?? null, 'M j, H:i') ?></td>
                        <td><span class="badge-status active" style="text-transform:capitalize;"><?= e(str_replace('_', ' ', (string)($a['action'] ?? ''))) ?></span></td>
                        <td class="text-white"><?= e((string)($a['actor_name'] ?? ('#' . ($a['actor_id'] ?? '—')))) ?></td>
                        <td class="text-muted"><?= e((string)($a['target_email'] ?? (($a['target_user_id'] ?? '') !== '' ? '#' . $a['target_user_id'] : '—'))) ?></td>
                        <td class="text-muted" style="max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= e((string)($a['details'] ?? '')) ?>"><?= e((string)($a['details'] ?? '')) ?></td>
                        <td class="text-muted"><?= e((string)($a['ip'] ?? '—')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="admin-card">
    <h6 class="text-white fw-bold mb-3">Recent Workspace Team Actions</h6>
    <?php if (!$teamTrail): ?>
        <p class="text-muted mb-0">No workspace team changes recorded yet.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="admin-table">
                <thead>
                    <tr><th>When</th><th>Action</th><th>Workspace Owner</th><th>Target</th><th>Details</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($teamTrail as $t): ?>
                    <tr>
                        <td class="text-muted" style="white-space:nowrap;"><?= dt($t['created_at'] ?? null, 'M j, H:i') ?></td>
                        <td><span class="badge-status active" style="text-transform:capitalize;"><?= e(str_replace('_', ' ', (string)($t['action'] ?? ''))) ?></span></td>
                        <td class="text-white"><?= e((string)($t['owner_name'] ?? ('#' . ($t['owner_id'] ?? '—')))) ?></td>
                        <td class="text-muted"><?= e((string)($t['target_email'] ?? '—')) ?></td>
                        <td class="text-muted" style="max-width:320px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="<?= e((string)($t['details'] ?? '')) ?>"><?= e((string)($t['details'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
