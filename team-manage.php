<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/team.php';

$userId  = current_user_id();
$user    = current_user();
$errors  = [];
$success = '';
$notice  = '';

// Only the workspace owner administers the roster (enforced server-side;
// the check is repeated for every POST action, not just the UI).
if (!TeamManager::canManage($userId, $userId)) {
    redirect(url('dashboard'));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $errors[] = 'Invalid security token.';
    } else {
        $action   = (string)($_POST['action'] ?? '');
        $memberId = (int)($_POST['member_id'] ?? 0);

        switch ($action) {
            case 'invite':
                $res = TeamManager::invite($userId, (string)($_POST['invite_email'] ?? ''), (string)($_POST['invite_role'] ?? 'viewer'));
                if ($res['ok']) {
                    $success = $res['status'] === 'active'
                        ? 'Invitee already has an Adsbooster account — they were added to your team directly.'
                        : 'Invitation created. Share the direct link below.';
                    $notice = ($res['email_sent'] ?? false)
                        ? 'The invitation email was sent.'
                        : 'The invitation email could not be sent from this server — use the direct link below.';
                } else {
                    $errors[] = (string)($res['error'] ?? 'The invitation could not be created.');
                }
                break;

            case 'set_role':
                $res = TeamManager::setRole($userId, $memberId, (string)($_POST['role'] ?? ''));
                if ($res['ok']) {
                    $success = 'Member role updated.';
                } else {
                    $errors[] = (string)($res['error'] ?? 'The role could not be changed.');
                }
                break;

            case 'suspend':
                $res = TeamManager::setStatus($userId, $memberId, 'suspended');
                if ($res['ok']) {
                    $success = 'Member access suspended.';
                } else {
                    $errors[] = (string)($res['error'] ?? 'The member could not be suspended.');
                }
                break;

            case 'reactivate':
                $res = TeamManager::setStatus($userId, $memberId, 'active');
                if ($res['ok']) {
                    $success = 'Member access restored.';
                } else {
                    $errors[] = (string)($res['error'] ?? 'The member could not be reactivated.');
                }
                break;

            case 'resend':
                $res = TeamManager::resendInvite($userId, $memberId);
                if ($res['ok']) {
                    $success = 'A fresh invitation link was generated (the old link no longer works).';
                    $notice = ($res['email_sent'] ?? false)
                        ? 'The invitation email was re-sent.'
                        : 'The email could not be sent from this server — use the direct link below.';
                } else {
                    $errors[] = (string)($res['error'] ?? 'The invitation could not be re-sent.');
                }
                break;

            case 'remove':
                $res = TeamManager::remove($userId, $memberId);
                if ($res['ok']) {
                    $success = 'Team member access removed.';
                } else {
                    $errors[] = (string)($res['error'] ?? 'The member could not be removed.');
                }
                break;
        }
    }
}

$members = TeamManager::roster($userId);
$trail   = TeamManager::auditTrail($userId, 20);
$activeMembers = count(array_filter($members, static fn ($m) => $m['status'] === 'active'));
$pendingMembers = count(array_filter($members, static fn ($m) => $m['status'] === 'pending'));

$lastLink = null; // freshly created/resent link, shown once

$pageTitle = 'Team & Workspace Collaborators — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:28px">
        <div>
            <h1 class="page-title">Team Management</h1>
            <p class="page-subtitle">Invite collaborators, assign roles, and control workspace access. Every change is recorded in the audit trail below.</p>
        </div>
        <div>
            <a href="<?= url('dashboard') ?>" class="btn-outline-dark btn-sm">
                <i class="ph ph-arrow-left"></i> Dashboard
            </a>
        </div>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success" style="padding:14px 20px;border-radius:12px;margin-bottom:12px;">
            <i class="ph ph-check-circle me-1"></i> <?= e($success) ?>
        </div>
    <?php endif; ?>
    <?php if ($notice): ?>
        <div class="alert alert-warning" style="padding:14px 20px;border-radius:12px;margin-bottom:12px;">
            <i class="ph ph-info me-1"></i> <?= e($notice) ?>
        </div>
    <?php endif; ?>
    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger" style="padding:14px 20px;border-radius:12px;margin-bottom:24px;">
            <?php foreach ($errors as $err): ?>
                <div><i class="ph ph-warning-circle me-1"></i> <?= e($err) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- Workspace Stats Cards -->
    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card-dark" style="padding:20px;display:flex;align-items:center;gap:16px;">
                <div style="width:48px;height:48px;border-radius:12px;background:rgba(200,255,0,0.12);border:1px solid rgba(200,255,0,0.3);display:flex;align-items:center;justify-content:center;color:var(--accent);">
                    <i class="ph ph-users-three" style="font-size:24px;"></i>
                </div>
                <div>
                    <span style="font-size:12px;color:var(--fg3);text-transform:uppercase;">Workspace Members</span>
                    <h3 style="color:#fff;font-weight:700;margin:0;"><?= (int)$activeMembers + 1 ?> active · <?= (int)$pendingMembers ?> pending</h3>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card-dark" style="padding:20px;display:flex;align-items:center;gap:16px;">
                <div style="width:48px;height:48px;border-radius:12px;background:rgba(16,185,129,0.12);border:1px solid rgba(16,185,129,0.3);display:flex;align-items:center;justify-content:center;color:var(--green);">
                    <i class="ph ph-shield-check" style="font-size:24px;"></i>
                </div>
                <div>
                    <span style="font-size:12px;color:var(--fg3);text-transform:uppercase;">Roles</span>
                    <h3 style="color:#fff;font-weight:700;margin:0;">Viewer · Editor · Admin</h3>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card-dark" style="padding:20px;display:flex;align-items:center;gap:16px;">
                <div style="width:48px;height:48px;border-radius:12px;background:rgba(59,130,246,0.12);border:1px solid rgba(59,130,246,0.3);display:flex;align-items:center;justify-content:center;color:#3b82f6;">
                    <i class="ph ph-scroll" style="font-size:24px;"></i>
                </div>
                <div>
                    <span style="font-size:12px;color:var(--fg3);text-transform:uppercase;">Audit Trail</span>
                    <h3 style="color:#fff;font-weight:700;margin:0;">Every change recorded</h3>
                </div>
            </div>
        </div>
    </div>

    <!-- Invite Team Member Form -->
    <div class="card-dark" style="padding:28px;margin-bottom:32px;">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:20px;">
            <i class="ph ph-user-plus" style="font-size:22px;color:var(--accent);"></i>
            <h4 style="color:#fff;font-size:17px;font-weight:700;margin:0;">Invite a New Team Member</h4>
        </div>

        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="invite">

            <div class="row g-3">
                <div class="col-lg-6">
                    <label class="form-label" style="font-size:13px;font-weight:600;color:var(--fg);">Email Address</label>
                    <input type="email" name="invite_email" class="form-control" placeholder="colleague@company.com" required style="background:#080c14;border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                </div>
                <div class="col-lg-4">
                    <label class="form-label" style="font-size:13px;font-weight:600;color:var(--fg);">Role &amp; Access</label>
                    <select name="invite_role" class="form-select" style="background:#080c14;border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                        <option value="editor" selected>Editor — build ads, schedule posts &amp; creatives</option>
                        <option value="viewer">Viewer — read-only analytics, reports &amp; calendar</option>
                        <option value="admin">Admin — full workspace management &amp; billing</option>
                    </select>
                </div>
                <div class="col-lg-2 d-flex align-items-end">
                    <button type="submit" class="btn-accent w-100" style="padding:12px;font-weight:600;">
                        <i class="ph ph-paper-plane-tilt me-1"></i> Send Invite
                    </button>
                </div>
            </div>
            <p class="mt-3 mb-0" style="font-size:12px;color:var(--fg3);">The invitee receives an email; if the server cannot deliver it, the direct invitation link appears here after you send. An invitee who already has an Adsbooster account is added to the team immediately.</p>
        </form>
    </div>

    <!-- Team Members Table -->
    <div class="card-dark" style="padding:28px;margin-bottom:32px;">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;">
            <div style="display:flex;align-items:center;gap:10px;">
                <i class="ph ph-users" style="font-size:22px;color:var(--accent);"></i>
                <h4 style="color:#fff;font-size:17px;font-weight:700;margin:0;">Collaborators &amp; Invitations</h4>
            </div>
            <span class="badge-status badge-active"><?= (int)$activeMembers + (int)$pendingMembers + 1 ?> Total Members</span>
        </div>

        <div class="table-responsive">
            <table class="table table-dark align-middle mb-0" style="--bs-table-bg: transparent; background: transparent; color:var(--fg);">
                <thead>
                    <tr style="border-bottom:1px solid rgba(255,255,255,0.08);font-size:12px;color:var(--fg3);text-transform:uppercase;">
                        <th>Collaborator</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th>Invited</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <!-- Workspace Owner Row -->
                    <tr style="border-bottom:1px solid rgba(255,255,255,0.04);">
                        <td>
                            <div style="display:flex;align-items:center;gap:12px;">
                                <div style="width:40px;height:40px;border-radius:10px;background:linear-gradient(135deg, var(--accent), #10b981);color:#080c14;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:15px;">
                                    <?= strtoupper(substr($user['full_name'] ?? 'U', 0, 1)) ?>
                                </div>
                                <div>
                                    <div style="font-weight:600;color:#fff;font-size:14px;display:flex;align-items:center;gap:6px;">
                                        <?= htmlspecialchars($user['full_name'] ?? 'Account Owner') ?>
                                        <span class="badge-accent" style="font-size:10px;padding:2px 6px;">You (Owner)</span>
                                    </div>
                                    <span style="font-size:12px;color:var(--fg3);"><?= htmlspecialchars($user['email']) ?></span>
                                </div>
                            </div>
                        </td>
                        <td>
                            <span class="badge-platform" style="color:var(--accent);border-color:rgba(200,255,0,0.3);">Owner</span>
                        </td>
                        <td>
                            <span class="badge-status badge-active" style="display:inline-flex;align-items:center;gap:4px;">
                                <span style="width:6px;height:6px;border-radius:50%;background:var(--green);display:inline-block;"></span>
                                Active
                            </span>
                        </td>
                        <td style="font-size:13px;color:var(--fg2);"><?= dt($user['created_at'] ?? 'now', 'M d, Y') ?></td>
                        <td class="text-end" style="color:var(--fg3);font-size:12px;">—</td>
                    </tr>

                    <!-- Invited Members -->
                    <?php foreach ($members as $m):
                        $initial = strtoupper(substr($m['user_name'] ?? $m['email'], 0, 1));
                        $inviteLink = BASE_URL . "/register.php?invite=" . ($m['invite_token'] ?? '');
                        $isPending = $m['status'] === 'pending';
                        $isSuspended = $m['status'] === 'suspended';
                    ?>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.04);">
                            <td>
                                <div style="display:flex;align-items:center;gap:12px;">
                                    <div style="width:40px;height:40px;border-radius:10px;background:rgba(255,255,255,0.08);border:1px solid rgba(255,255,255,0.12);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:15px;<?= $isSuspended ? 'opacity:0.5;' : '' ?>">
                                        <?= $initial ?>
                                    </div>
                                    <div>
                                        <div style="font-weight:600;color:#fff;font-size:14px;">
                                            <?= htmlspecialchars($m['user_name'] ?? $m['email']) ?>
                                        </div>
                                        <span style="font-size:12px;color:var(--fg3);"><?= htmlspecialchars($m['email']) ?></span>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <?php if (!$isPending): ?>
                                <form method="POST" style="margin:0;display:flex;gap:6px;align-items:center;">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="set_role">
                                    <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                                    <select name="role" class="form-select form-select-sm" style="background:#080c14;border:1px solid rgba(255,255,255,0.12);color:#fff;min-width:110px;">
                                        <?php foreach (TeamManager::ROLES as $r): ?>
                                            <option value="<?= e($r) ?>" <?= $m['role'] === $r ? 'selected' : '' ?>><?= e(ucfirst($r)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="submit" class="btn-outline-dark btn-sm" title="Save role"><i class="ph ph-check"></i></button>
                                </form>
                                <?php else: ?>
                                <span class="badge-platform" style="text-transform:capitalize;"><?= e($m['role']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($isPending): ?>
                                    <span class="badge-status badge-inactive">Pending Acceptance</span>
                                <?php elseif ($isSuspended): ?>
                                    <span class="badge-status badge-inactive" style="color:#f43f5e;">Suspended</span>
                                <?php else: ?>
                                    <span class="badge-status badge-active">Active</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-size:13px;color:var(--fg2);">
                                <?= dt($m['invited_at'] ?? $m['created_at'], 'M d, Y') ?>
                            </td>
                            <td class="text-end">
                                <div style="display:inline-flex;gap:8px;align-items:center;">
                                    <?php if ($isPending && !empty($m['invite_token'])): ?>
                                        <button type="button" class="btn-outline-dark btn-sm" onclick="copyInviteLink('<?= e($inviteLink) ?>')" title="Copy Invite Link">
                                            <i class="ph ph-link"></i> Copy Link
                                        </button>
                                        <form method="POST" style="margin:0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="resend">
                                            <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                                            <button type="submit" class="btn-outline-dark btn-sm" title="Generate a fresh link and re-send the email">
                                                <i class="ph ph-arrow-clockwise"></i> Resend
                                            </button>
                                        </form>
                                    <?php elseif (!$isPending): ?>
                                        <?php if ($isSuspended): ?>
                                        <form method="POST" style="margin:0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="reactivate">
                                            <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                                            <button type="submit" class="btn-outline-dark btn-sm" title="Restore access" style="color:#34d399;border-color:rgba(52,211,153,0.3);">
                                                <i class="ph ph-play"></i> Reactivate
                                            </button>
                                        </form>
                                        <?php else: ?>
                                        <form method="POST" style="margin:0;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="suspend">
                                            <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                                            <button type="submit" class="btn-outline-dark btn-sm" title="Suspend workspace access" style="color:#f59e0b;border-color:rgba(245,158,11,0.3);">
                                                <i class="ph ph-pause"></i> Suspend
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <form method="POST" style="margin:0;" onsubmit="return confirm('Remove <?= e($m['email']) ?> from your workspace?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="remove">
                                        <input type="hidden" name="member_id" value="<?= (int)$m['id'] ?>">
                                        <button type="submit" class="btn-outline-dark btn-sm" style="color:#f43f5e;border-color:rgba(244,63,94,0.3);" title="Remove Access">
                                            <i class="ph ph-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- Audit Trail -->
    <div class="card-dark" style="padding:28px;">
        <div style="display:flex;align-items:center;gap:10px;margin-bottom:16px;">
            <i class="ph ph-scroll" style="font-size:22px;color:var(--accent);"></i>
            <h4 style="color:#fff;font-size:17px;font-weight:700;margin:0;">Workspace Audit Trail</h4>
        </div>
        <?php if (!$trail): ?>
            <p class="mb-0" style="color:var(--fg3);font-size:13px;">No team changes recorded yet. Invites, role changes, suspensions and removals will appear here.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-dark table-sm align-middle small mb-0" style="--bs-table-bg: transparent; color:var(--fg);">
                    <thead>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.08);font-size:12px;color:var(--fg3);text-transform:uppercase;">
                            <th>When</th><th>Action</th><th>Target</th><th>By</th><th>Details</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($trail as $t): ?>
                        <tr style="border-bottom:1px solid rgba(255,255,255,0.04);">
                            <td style="white-space:nowrap;"><?= dt($t['created_at'], 'M d, H:i') ?></td>
                            <td><span class="badge-platform" style="text-transform:capitalize;"><?= e(str_replace('_', ' ', (string)$t['action'])) ?></span></td>
                            <td><?= e((string)($t['target_email'] ?? '—')) ?></td>
                            <td><?= e((string)($t['actor_name'] ?? ('#' . ($t['actor_id'] ?? 'system')))) ?></td>
                            <td style="color:var(--fg3);"><?= e((string)($t['details'] ?? '')) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
function copyInviteLink(link) {
    navigator.clipboard.writeText(link).then(() => {
        alert('Invitation link copied to clipboard!\nShare this with your collaborator:\n' + link);
    }).catch(() => {
        prompt('Copy invitation link:', link);
    });
}
</script>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
