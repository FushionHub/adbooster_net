<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/admin_guard.php';

// CATALOG GOVERNANCE: only the superadmin role publishes product updates and
// manages user feedback. Regular admins have no write access here.
if (!is_superadmin()) {
    set_flash('error', 'Product updates are managed by the superadmin role only.');
    redirect(url('admin/index.php'));
}
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/product_updates.php';

$pageTitle = 'Product Updates';

// ── POST actions ─────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_verify()) {
    $act = (string)($_POST['act'] ?? '');
    try {
        if ($act === 'save_update') {
            $id = ProductUpdates::saveUpdate((int)($_POST['id'] ?? 0), $_POST);
            set_flash('success', 'Update saved (item #' . $id . ').');
        } elseif ($act === 'delete_update') {
            ProductUpdates::deleteUpdate((int)($_POST['id'] ?? 0));
            set_flash('success', 'Update deleted.');
        } elseif ($act === 'feedback_status') {
            ProductUpdates::setFeedbackStatus(
                (int)($_POST['feedback_id'] ?? 0),
                (string)($_POST['status'] ?? 'open'),
                (string)($_POST['admin_reply'] ?? '')
            );
            set_flash('success', 'Feedback updated.');
        }
    } catch (\Throwable $e) {
        error_log('product-updates status update failed: ' . $e->getMessage());
        set_flash('error', 'Could not update the feedback entry. Please try again.');
    }
    redirect(url('admin/product-updates'));
} elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {
    set_flash('error', 'Invalid CSRF token.');
    redirect(url('admin/product-updates'));
}

$updates = db()->fetchAll(
    "SELECT pu.*, (SELECT COUNT(*) FROM announcement_reads ar WHERE ar.update_id = pu.id) AS read_count
       FROM product_updates pu ORDER BY pu.is_pinned DESC, pu.created_at DESC LIMIT 100"
);
$plans = [];
try {
    $plans = db()->fetchAll("SELECT id, name FROM pricing_plans WHERE status = 'active' ORDER BY id ASC");
} catch (\Throwable $e) { /* plans are optional targeting */ }
$queue = ProductUpdates::feedbackQueue();
$editing = null;
if (!empty($_GET['edit'])) {
    foreach ($updates as $u) { if ((int)$u['id'] === (int)$_GET['edit']) { $editing = $u; break; } }
}
require_once __DIR__ . '/sidebar.php';
?>

<style>
.pu-card { background: var(--admin-card, #0d1524); border: 1px solid var(--admin-border, #1e293b); border-radius: 14px; padding: 20px; }
</style>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 text-white fw-bold mb-1">Product Updates</h1>
        <div class="text-muted" style="font-size:.85rem;">Publish the changelog users see on <a href="<?= url('updates') ?>" target="_blank" style="color:var(--admin-accent)">/updates</a> — shipped items, live progress, and planned work they can vote on.</div>
    </div>
</div>

<div class="row g-3">
    <div class="col-lg-5">
        <div class="pu-card">
            <h6 class="text-white fw-bold mb-3">
                <i class="ph-bold ph-pencil-simple-line text-accent"></i>
                <?= $editing ? 'Edit update #' . (int)$editing['id'] : 'Publish an update' ?>
            </h6>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="save_update">
                <input type="hidden" name="id" value="<?= (int)($editing['id'] ?? 0) ?>">
                <label class="form-label-admin">Title</label>
                <input type="text" name="title" class="form-control-admin w-100 mb-2" required maxlength="180"
                       value="<?= htmlspecialchars((string)($editing['title'] ?? '')) ?>" placeholder="What changed?">
                <div class="row g-2 mb-2">
                    <div class="col-4">
                        <label class="form-label-admin">Version (optional)</label>
                        <input type="text" name="version" class="form-control-admin w-100" maxlength="40"
                               value="<?= htmlspecialchars((string)($editing['version'] ?? '')) ?>" placeholder="2026.12">
                    </div>
                    <div class="col-4">
                        <label class="form-label-admin">Status</label>
                        <select name="status" class="form-select-admin w-100" id="puStatus">
                            <?php foreach (ProductUpdates::STATUSES as $s): ?>
                                <option value="<?= $s ?>" <?= ($editing['status'] ?? '') === $s ? 'selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $s)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-4" id="puProgressWrap" style="<?= ($editing['status'] ?? '') === 'in_progress' ? '' : 'display:none' ?>">
                        <label class="form-label-admin">Progress %</label>
                        <input type="number" name="progress_pct" class="form-control-admin w-100" min="0" max="100"
                               value="<?= (int)($editing['progress_pct'] ?? 0) ?>">
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-4">
                        <label class="form-label-admin">Kind</label>
                        <select name="kind" class="form-select-admin w-100">
                            <?php foreach (ProductUpdates::KIND_LABELS as $k => $label): ?>
                                <option value="<?= e($k) ?>" <?= ($editing['kind'] ?? 'product_update') === $k ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-4">
                        <label class="form-label-admin">Audience</label>
                        <select name="audience" class="form-select-admin w-100" id="puAudience">
                            <?php foreach (ProductUpdates::AUDIENCE_LABELS as $a => $label): ?>
                                <option value="<?= e($a) ?>" <?= ($editing['audience'] ?? 'all') === $a ? 'selected' : '' ?>><?= e($label) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-4" id="puPlanWrap" style="<?= ($editing['audience'] ?? 'all') === 'plan' ? '' : 'display:none' ?>">
                        <label class="form-label-admin">Pricing plan</label>
                        <select name="audience_plan_id" class="form-select-admin w-100">
                            <option value="0">— choose plan —</option>
                            <?php foreach ($plans as $pl): ?>
                                <option value="<?= (int)$pl['id'] ?>" <?= (int)($editing['audience_plan_id'] ?? 0) === (int)$pl['id'] ? 'selected' : '' ?>><?= e($pl['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="row g-2 mb-2">
                    <div class="col-6">
                        <label class="form-label-admin">Visible from (optional)</label>
                        <input type="datetime-local" name="starts_at" class="form-control-admin w-100"
                               value="<?= !empty($editing['starts_at']) ? e(date('Y-m-d\TH:i', strtotime((string)$editing['starts_at']))) : '' ?>">
                    </div>
                    <div class="col-6">
                        <label class="form-label-admin">Visible until (optional)</label>
                        <input type="datetime-local" name="ends_at" class="form-control-admin w-100"
                               value="<?= !empty($editing['ends_at']) ? e(date('Y-m-d\TH:i', strtotime((string)$editing['ends_at']))) : '' ?>">
                    </div>
                </div>
                <p class="text-muted mb-2" style="font-size:.74rem;">Leave the window empty for “always visible”. Announcements, maintenance and security notices also land in each recipient’s notification bell.</p>
                <label class="form-label-admin">Details (HTML — lists render as the changelog body)</label>
                <textarea name="body_html" class="form-control-admin w-100" rows="8" placeholder="&lt;ul&gt;&lt;li&gt;Fixed…&lt;/li&gt;&lt;li&gt;Added…&lt;/li&gt;&lt;/ul&gt;"><?= htmlspecialchars((string)($editing['body_html'] ?? '')) ?></textarea>
                <div class="form-check mt-2">
                    <input type="checkbox" class="form-check-input" name="is_pinned" id="puPinned" <?= !empty($editing['is_pinned']) ? 'checked' : '' ?>>
                    <label class="form-check-label text-white-50" for="puPinned" style="font-size:.85rem;">Pin to the top of the timeline</label>
                </div>
                <button type="submit" class="btn-admin btn-admin-primary w-100 mt-3">
                    <i class="ph-bold ph-publish"></i> <?= $editing ? 'Save changes' : 'Publish update' ?>
                </button>
                <?php if ($editing): ?>
                    <a href="<?= url('admin/product-updates') ?>" class="btn-admin btn-admin-outline w-100 mt-2">Cancel edit</a>
                <?php endif; ?>
            </form>
        </div>

        <div class="pu-card mt-3">
            <h6 class="text-white fw-bold mb-3"><i class="ph-bold fa-list"></i><i class="ph-bold ph-list-dashes text-accent"></i> Published items (<?= count($updates) ?>)</h6>
            <?php foreach ($updates as $u): ?>
                <div class="d-flex align-items-center justify-content-between gap-2 py-2" style="border-bottom:1px solid var(--admin-border,#1e293b);">
                    <div style="min-width:0">
                        <span class="badge-status <?= in_array($u['status'], ['shipped'], true) ? 'active' : ($u['status'] === 'in_progress' ? 'in_progress' : 'draft') ?>">
                            <?= e(str_replace('_', ' ', $u['status'])) ?>
                        </span>
                        <span style="color:#e5e7eb;font-size:.85rem;"><?= e($u['title']) ?></span>
                        <span class="text-muted" style="font-size:.72rem;">
                            · <?= e(ProductUpdates::kindLabel($u)) ?>
                            · <?= e(ProductUpdates::AUDIENCE_LABELS[ProductUpdates::normalizeAudience($u['audience'] ?? 'all')] ?? 'All users') ?>
                            <?php if (!empty($u['starts_at']) || !empty($u['ends_at'])): ?>
                                · <?= !empty($u['starts_at']) ? e(dt((string)$u['starts_at'])) : 'now' ?> – <?= !empty($u['ends_at']) ? e(dt((string)$u['ends_at'])) : 'open-ended' ?>
                            <?php endif; ?>
                            · <?= (int)($u['vote_count'] ?? 0) ?> votes
                            <?php if (ProductUpdates::isAnnouncement($u)): ?>· <?= (int)($u['read_count'] ?? 0) ?> read<?php endif; ?>
                            <?php if (!empty($u['notified_at'])): ?>· bell sent<?php endif; ?>
                        </span>
                    </div>
                    <div class="d-flex gap-1 flex-shrink-0">
                        <a class="btn-admin btn-admin-outline" href="?edit=<?= (int)$u['id'] ?>"><i class="ph-bold ph-pencil-simple"></i></a>
                        <form method="POST" onsubmit="return confirm('Delete this update and its votes?')">
                            <?= csrf_field() ?>
                            <input type="hidden" name="act" value="delete_update">
                            <input type="hidden" name="id" value="<?= (int)$u['id'] ?>">
                            <button class="btn-admin btn-admin-outline" style="color:#f87171;"><i class="ph-bold ph-trash"></i></button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="pu-card">
            <h6 class="text-white fw-bold mb-3"><i class="ph-bold ph-inbox text-accent"></i> Feedback queue (<?= count($queue) ?>)</h6>
            <?php if (!$queue): ?>
                <div class="text-muted" style="font-size:.85rem;">Nothing yet — user requests and bug reports from /updates land here.</div>
            <?php endif; ?>
            <?php foreach ($queue as $f): ?>
                <div style="border:1px solid var(--admin-border,#1e293b);border-radius:12px;padding:14px;margin-bottom:12px;">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                        <div>
                            <span class="badge-status <?= $f['kind'] === 'bug' ? 'failed' : 'draft' ?>"><?= $f['kind'] === 'bug' ? 'Bug' : 'Request' ?></span>
                            <strong style="color:#fff;font-size:.9rem;"><?= htmlspecialchars((string)$f['title']) ?></strong>
                            <div class="text-muted" style="font-size:.74rem;"><?= htmlspecialchars((string)($f['full_name'] ?? 'unknown')) ?> · <?= htmlspecialchars((string)($f['email'] ?? '')) ?> · <?= e(dt($f['created_at'] ?? null)) ?></div>
                        </div>
                        <span class="badge-status <?= $f['status'] === 'open' ? 'failed' : ($f['status'] === 'shipped' ? 'active' : 'draft') ?>"><?= e(str_replace('_', ' ', $f['status'])) ?></span>
                    </div>
                    <div class="text-white-50" style="font-size:.85rem;line-height:1.6;"><?= nl2br(htmlspecialchars((string)($f['body'] ?? ''))) ?></div>
                    <?php if (!empty($f['attachments'])): ?>
                        <div class="d-flex gap-2 mt-2 flex-wrap">
                            <?php foreach (array_slice($f['attachments'], 0, 8) as $a): ?>
                                <?php if ($a['file_kind'] === 'image'): ?>
                                    <a href="<?= htmlspecialchars(media_url($a['file_path'])) ?>" target="_blank">
                                        <img src="<?= htmlspecialchars(media_url($a['file_path'])) ?>" style="width:72px;height:56px;object-fit:cover;border-radius:6px;border:1px solid var(--admin-border,#1e293b);" alt="">
                                    </a>
                                <?php else: ?>
                                    <a class="btn-admin btn-admin-outline" href="<?= htmlspecialchars(media_url($a['file_path'])) ?>" target="_blank" style="font-size:.72rem;">
                                        <i class="ph-bold ph-video"></i> <?= htmlspecialchars((string)$a['original_name']) ?>
                                    </a>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                    <form method="POST" class="row g-2 mt-2 align-items-start">
                        <?= csrf_field() ?>
                        <input type="hidden" name="act" value="feedback_status">
                        <input type="hidden" name="feedback_id" value="<?= (int)$f['id'] ?>">
                        <div class="col-md-3">
                            <select name="status" class="form-select-admin w-100">
                                <?php foreach (ProductUpdates::FEEDBACK_STATUSES as $s): ?>
                                    <option value="<?= $s ?>" <?= $f['status'] === $s ? 'selected' : '' ?>><?= ucfirst(str_replace('_', ' ', $s)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <input type="text" name="admin_reply" class="form-control-admin w-100" placeholder="Reply to the user (optional)"
                                   value="<?= htmlspecialchars((string)($f['admin_reply'] ?? '')) ?>">
                        </div>
                        <div class="col-md-3">
                            <button class="btn-admin btn-admin-green w-100">Save</button>
                        </div>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<script>
document.getElementById('puStatus')?.addEventListener('change', function () {
    document.getElementById('puProgressWrap').style.display = this.value === 'in_progress' ? '' : 'none';
});
document.getElementById('puAudience')?.addEventListener('change', function () {
    document.getElementById('puPlanWrap').style.display = this.value === 'plan' ? '' : 'none';
});
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
