<?php declare(strict_types=1);
require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/modules/product_updates.php';

$pageTitle = 'What’s new — ' . get_setting('site_name', 'Adsbooster.net');
$userId = current_user_id();

$flash = '';
$errors = [];

// ── POST: vote / submit feedback ─────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$userId) {
        redirect(url('login'));
    }
    if (!csrf_verify()) {
        $errors[] = 'Your session expired — reload and try again.';
    } else {
        $act = (string)($_POST['act'] ?? '');
        if ($act === 'vote') {
            $res = ProductUpdates::toggleVote((int)($_POST['update_id'] ?? 0), $userId);
            if (empty($res['ok'])) { $errors[] = (string)($res['message'] ?? 'Vote failed.'); }
            redirect(url('updates') . '#u' . (int)($_POST['update_id'] ?? 0));
        }
        if ($act === 'mark_read') {
            ProductUpdates::markRead((int)($_POST['update_id'] ?? 0), $userId);
            redirect(url('updates') . '#u' . (int)($_POST['update_id'] ?? 0));
        }
        if ($act === 'feedback') {
            $res = ProductUpdates::submitFeedback(
                $userId,
                (string)($_POST['kind'] ?? 'request'),
                (string)($_POST['title'] ?? ''),
                (string)($_POST['body'] ?? ''),
                $_FILES['attachments'] ?? []
            );
            if (empty($res['ok'])) {
                $errors[] = (string)($res['message'] ?? 'Submission failed.');
            } else {
                $flash = 'Received — thank you.' . (!empty($res['stored']) ? " {$res['stored']} attachment(s) stored." : '')
                    . (!empty($res['errors']) ? ' Attachment issues: ' . implode(' ', $res['errors']) : '');
            }
        }
    }
}

$updates = ProductUpdates::timeline($userId);
$mine = $userId ? ProductUpdates::myFeedback($userId) : [];

$grouped = ['in_progress' => [], 'planned' => [], 'shipped' => [], 'declined' => []];
foreach ($updates as $u) {
    $grouped[$u['status']][] = $u;
}
$announcements = array_values(array_filter($updates, static fn ($u) => !empty($u['is_announcement'])));
$unreadAnnouncements = array_filter($announcements, static fn ($u) => empty($u['read_by_me']));

require_once __DIR__ . '/includes/app_header.php';
?>

<style>
.up-hero { border-radius: 18px; border: 1px solid var(--border-soft); padding: 26px; background: linear-gradient(155deg, rgba(16,24,40,.5), rgba(10,14,22,.15)); margin-bottom: 26px; }
.up-tab { border: 1px solid var(--border-soft); background: transparent; color: var(--fg2); border-radius: 999px; padding: 8px 18px; font-size: .85rem; font-weight: 700; cursor: pointer; }
.up-tab.on { background: rgba(200,255,0,.12); color: #d7f36a; border-color: rgba(200,255,0,.4); }
.up-card { background: var(--surface); border: 1px solid var(--border-soft); border-radius: 14px; padding: 20px 22px; margin-bottom: 14px; }
.up-status { font-size: 10.5px; font-weight: 800; letter-spacing: .06em; text-transform: uppercase; border-radius: 999px; padding: 3px 10px; display: inline-block; }
.up-status.shipped { background: rgba(52,211,153,.14); color: #34d399; }
.up-status.in_progress { background: rgba(59,130,246,.14); color: #60a5fa; }
.up-status.planned { background: rgba(148,163,184,.14); color: #9aa7bd; }
.up-status.declined { background: rgba(248,113,113,.12); color: #f87171; }
.up-progress { height: 8px; border-radius: 4px; background: rgba(148,163,184,.15); overflow: hidden; margin-top: 12px; }
.up-progress > i { display: block; height: 100%; border-radius: 4px; background: linear-gradient(90deg, #60a5fa, #34d399); width: var(--ui-pct, 0%); transition: width 900ms cubic-bezier(.22,.61,.21,1); }
.up-body { color: var(--fg2); font-size: .9rem; line-height: 1.65; margin-top: 10px; }
.up-body ul { padding-left: 18px; }
.vote-btn { border: 1px solid var(--border-strong); background: transparent; color: var(--fg2); border-radius: 10px; padding: 7px 13px; cursor: pointer; font-size: .84rem; font-weight: 700; display: inline-flex; align-items: center; gap: 6px; transition: border-color .15s, background .15s; }
.vote-btn:hover { border-color: rgba(200,255,0,.45); }
.vote-btn.on { background: rgba(200,255,0,.1); border-color: rgba(200,255,0,.5); color: #d7f36a; }
.att-thumb { width: 84px; height: 64px; object-fit: cover; border-radius: 8px; border: 1px solid var(--border-soft); }
</style>

<div class="up-hero">
    <h1 class="page-title" style="margin:0">What’s new</h1>
    <p class="page-subtitle" style="margin-top:6px">
        Every fix and feature lands here — shipped changes with details, live progress on
        what we’re building, and a vote on what happens next.
    </p>
    <div class="d-flex gap-2 flex-wrap" style="margin-top:16px" id="upTabs">
        <?php if ($announcements): ?>
        <a class="up-tab" href="#announcements" style="text-decoration:none">Announcements <strong><?= count($announcements) ?></strong></a>
        <?php endif; ?>
        <button type="button" class="up-tab on" data-goto="progress">In progress <strong><?= count($grouped['in_progress']) ?></strong></button>
        <button type="button" class="up-tab" data-goto="planned">Planned · vote <strong><?= count($grouped['planned']) ?></strong></button>
        <button type="button" class="up-tab" data-goto="shipped">Shipped <strong><?= count($grouped['shipped']) ?></strong></button>
        <button type="button" class="up-tab" data-goto="feedback">Request / report</button>
    </div>
</div>

<?php if ($flash !== ''): ?>
    <div class="up-card" style="border-color: rgba(52,211,153,.4);"><span style="color:#34d399;font-weight:700;"><i class="ph-bold ph-check-circle"></i> <?= htmlspecialchars($flash) ?></span></div>
<?php endif; ?>
<?php foreach ($errors as $er): ?>
    <div class="up-card" style="border-color: rgba(248,113,113,.4);"><span style="color:#f87171;font-weight:700;"><i class="ph-bold ph-x-circle"></i> <?= htmlspecialchars($er) ?></span></div>
<?php endforeach; ?>

<?php
function render_update(array $u, bool $canVote): void {
    $isAnn = !empty($u['is_announcement']);
    $unread = $isAnn && empty($u['read_by_me']);
    ?>
    <div class="up-card ui-reveal" id="u<?= (int)$u['id'] ?>"<?= $unread ? ' style="border-left:3px solid #d7f36a"' : '' ?>>
        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
            <div>
                <span class="up-status <?= e($u['status']) ?>"><?= e(str_replace('_', ' ', $u['status'])) ?></span>
                <?php if ($isAnn): ?>
                    <span class="up-status" style="background:rgba(215,243,106,.12);color:#d7f36a;margin-left:6px"><?= e(ProductUpdates::kindLabel($u)) ?></span>
                <?php endif; ?>
                <?php if ($unread): ?>
                    <span class="up-status" style="background:rgba(215,243,106,.22);color:#e9ffb0;margin-left:6px">New</span>
                <?php endif; ?>
                <?php if (!empty($u['version'])): ?>
                    <span class="ui-label" style="margin-left:8px">v<?= e($u['version']) ?></span>
                <?php endif; ?>
                <h2 style="font-size:1.05rem;font-weight:700;color:var(--fg);margin:8px 0 0"><?= e($u['title']) ?></h2>
            </div>
            <?php if ($canVote): ?>
            <form method="post" style="flex-shrink:0">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="vote">
                <input type="hidden" name="update_id" value="<?= (int)$u['id'] ?>">
                <button type="submit" class="vote-btn <?= !empty($u['voted_by_me']) ? 'on' : '' ?>">
                    <i class="ph-bold ph-caret-up"></i> <?= (int)$u['vote_count'] ?>
                </button>
            </form>
            <?php else: ?>
            <span class="vote-btn" style="cursor:default" title="Log in to vote"><i class="ph-bold ph-caret-up"></i> <?= (int)$u['vote_count'] ?></span>
            <?php endif; ?>
        </div>
        <div class="up-body"><?= $u['body_html'] ?></div>
        <?php if ($u['status'] === 'in_progress'): ?>
            <div class="up-progress"><i style="--ui-pct: <?= (int)$u['progress_pct'] ?>%"></i></div>
            <div class="ui-label" style="margin-top:6px"><?= (int)$u['progress_pct'] ?>% complete</div>
        <?php endif; ?>
        <?php if (!empty($u['published_at'])): ?>
            <div class="ui-label" style="margin-top:10px"><i class="ph ph-calendar-check"></i> Shipped <?= e(dt($u['published_at'])) ?></div>
        <?php endif; ?>
        <?php if ($isAnn && (!empty($u['starts_at']) || !empty($u['ends_at']))): ?>
            <div class="ui-label" style="margin-top:6px"><i class="ph ph-calendar-blank"></i>
                Active <?= !empty($u['starts_at']) ? e(dt((string)$u['starts_at'])) : 'now' ?> – <?= !empty($u['ends_at']) ? e(dt((string)$u['ends_at'])) : 'until further notice' ?>
            </div>
        <?php endif; ?>
        <?php if ($unread): ?>
            <form method="post" style="margin-top:10px">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="mark_read">
                <input type="hidden" name="update_id" value="<?= (int)$u['id'] ?>">
                <button type="submit" class="vote-btn"><i class="ph-bold ph-check"></i> Mark as read</button>
            </form>
        <?php endif; ?>
    </div>
    <?php
}
?>

<?php if ($announcements): ?>
    <h2 class="ui-label" style="font-size:13px;margin:26px 0 12px" id="announcements">
        Announcements<?= $userId && $unreadAnnouncements ? ' — ' . count($unreadAnnouncements) . ' unread' : '' ?>
    </h2>
    <?php foreach ($announcements as $u) render_update($u, (bool)$userId); ?>
<?php endif; ?>

<?php if ($grouped['in_progress']): ?>
    <h2 class="ui-label" style="font-size:13px;margin:26px 0 12px" id="progress">In progress</h2>
    <?php foreach ($grouped['in_progress'] as $u) render_update($u, (bool)$userId); ?>
<?php endif; ?>

<?php if ($grouped['planned']): ?>
    <h2 class="ui-label" style="font-size:13px;margin:26px 0 12px" id="planned">Planned — vote for what ships next</h2>
    <?php foreach ($grouped['planned'] as $u) render_update($u, (bool)$userId); ?>
<?php endif; ?>

<?php if ($grouped['shipped']): ?>
    <h2 class="ui-label" style="font-size:13px;margin:26px 0 12px" id="shipped">Shipped</h2>
    <?php foreach ($grouped['shipped'] as $u) render_update($u, (bool)$userId); ?>
<?php endif; ?>

<h2 class="ui-label" style="font-size:13px;margin:30px 0 12px" id="feedback">Request an update or report a bug</h2>
<div class="up-card">
    <?php if ($userId): ?>
    <form method="post" enctype="multipart/form-data">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="feedback">
        <div class="d-flex gap-2 mb-3" role="tablist">
            <label class="up-tab on" style="display:inline-flex;align-items:center;gap:6px">
                <input type="radio" name="kind" value="request" checked style="accent-color:#c8ff00"> Feature request
            </label>
            <label class="up-tab" style="display:inline-flex;align-items:center;gap:6px">
                <input type="radio" name="kind" value="bug" style="accent-color:#c8ff00"> Bug report
            </label>
        </div>
        <input type="text" name="title" class="pc-in" maxlength="180" required placeholder="One clear line — what should change (or what broke)?">
        <textarea name="body" class="pc-in" rows="5" required style="margin-top:12px" placeholder="Describe it: what you did, what you expected, what happened instead. For bugs, include the page URL."></textarea>
        <div class="ui-label" style="margin:12px 0 6px">
            Attachments — up to <?= ProductUpdates::MAX_IMAGES ?> images (5 MB each) and <?= ProductUpdates::MAX_VIDEOS ?> videos (25 MB each)
        </div>
        <input type="file" name="attachments[]" multiple accept="image/jpeg,image/png,image/gif,image/webp,video/mp4,video/quicktime,video/webm" class="form-control">
        <button type="submit" class="btn-accent" style="margin-top:14px"><i class="ph-bold ph-paper-plane-tilt"></i> Send</button>
    </form>
    <?php else: ?>
        <p style="color:var(--fg2);margin:0">
            <a href="<?= url('login') ?>" style="color:#d7f36a">Log in</a> to request an update or report a bug —
            reports can carry up to <?= ProductUpdates::MAX_IMAGES ?> screenshots and <?= ProductUpdates::MAX_VIDEOS ?> screen recordings.
        </p>
    <?php endif; ?>
</div>

<?php if ($mine): ?>
    <h2 class="ui-label" style="font-size:13px;margin:26px 0 12px">Your submissions</h2>
    <?php foreach ($mine as $f): ?>
        <div class="up-card">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                <div>
                    <span class="up-status <?= $f['kind'] === 'bug' ? 'declined' : 'in_progress' ?>"><?= $f['kind'] === 'bug' ? 'Bug' : 'Request' ?></span>
                    <strong style="color:var(--fg);margin-left:8px"><?= e($f['title']) ?></strong>
                </div>
                <span class="up-status <?= e($f['status']) ?>"><?= e(str_replace('_', ' ', $f['status'])) ?></span>
            </div>
            <div class="up-body"><?= nl2br(e($f['body'])) ?></div>
            <?php if (!empty($f['attachments'])): ?>
                <div class="d-flex gap-2 mt-2 flex-wrap">
                    <?php foreach (array_slice($f['attachments'], 0, 8) as $a): ?>
                        <?php if ($a['file_kind'] === 'image'): ?>
                            <img class="att-thumb" src="<?= e(media_url($a['file_path'])) ?>" alt="">
                        <?php else: ?>
                            <span class="ui-label"><i class="ph ph-video"></i> <?= e($a['original_name']) ?> (<?= number_format((int)$a['size_bytes'] / 1048576, 1) ?> MB)</span>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if (!empty($f['admin_reply'])): ?>
                <div style="margin-top:10px;padding:10px 14px;border-left:3px solid rgba(200,255,0,.4);color:var(--fg2);font-size:.87rem;">
                    <strong style="color:var(--fg)">Team:</strong> <?= nl2br(e($f['admin_reply'])) ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<script>
document.querySelectorAll('#upTabs .up-tab').forEach(function (b) {
    b.addEventListener('click', function () {
        document.querySelectorAll('#upTabs .up-tab').forEach(function (x) { x.classList.remove('on'); });
        b.classList.add('on');
        var t = document.getElementById(b.getAttribute('data-goto'));
        if (t) t.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
});
// Kind radio -> active pill styling
document.querySelectorAll('input[name="kind"]').forEach(function (r) {
    r.addEventListener('change', function () {
        document.querySelectorAll('label.up-tab').forEach(function (l) {
            l.classList.toggle('on', l.querySelector('input').checked);
        });
    });
});
</script>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
