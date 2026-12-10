<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/admin_messaging.php';

$pageTitle = 'Message Users';

// ─────────────────────────────────────────────────────────────
//  POST: send a chunk (one request = one chunk of CHUNK_SIZE)
// ─────────────────────────────────────────────────────────────
$flash   = '';
$errFlash = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['act'] ?? '') === 'send') {
    if (!csrf_verify()) {
        $errFlash = 'Invalid CSRF security token — reload the page and try again.';
    } else {
        $audience = (string)($_POST['audience'] ?? 'all');
        $singleId = (int)($_POST['single_user_id'] ?? 0);
        $subject  = trim((string)($_POST['subject'] ?? ''));
        $body     = trim((string)($_POST['body'] ?? ''));
        $offset   = (int)($_POST['offset'] ?? 0);

        if ($subject === '' || $body === '') {
            $errFlash = 'Subject and message are both required.';
        } elseif (!in_array($audience, ['all', 'paid', 'free', 'single'], true)) {
            $errFlash = 'Unknown audience.';
        } elseif ($audience === 'single' && $singleId <= 0) {
            $errFlash = 'Pick the user to message.';
        } else {
            $recipients = AdminMessaging::resolveAudience($audience, $singleId);
            $total      = count($recipients);
            $chunk      = array_slice($recipients, $offset, AdminMessaging::CHUNK_SIZE);
            $sent = $failed = 0;

            foreach ($chunk as $to) {
                $res = AdminMessaging::sendOne($to, $subject, $body);
                if (!empty($res['success'])) {
                    $sent++;
                } else {
                    $failed++;
                    error_log('admin-message: send failed to ' . $to['email'] . ': ' . (string)($res['message'] ?? 'unknown'));
                }
            }

            $done = $offset + count($chunk);
            if ($done < $total) {
                // More to go — re-post the same form for the next chunk. The
                // progress note tells the operator exactly where we are.
                $flash = "Sent {$sent}" . ($failed > 0 ? ", failed {$failed}" : '')
                    . " — progress {$done}/{$total}. Sending the next batch…";
                $nextAuto = true;
            } else {
                $flash = "Message sent to {$total} recipient" . ($total === 1 ? '' : 's')
                    . ($failed > 0 ? " ({$failed} failed — see email logs)" : '')
                    . '. Every send is logged in Admin → Email logs.';
                $nextAuto = false;
            }
            $chunkInfo = ['sent' => $sent, 'failed' => $failed, 'done' => $done, 'total' => $total];
        }
    }
}

$counts = AdminMessaging::audienceCounts();
require_once __DIR__ . '/sidebar.php';
?>

<style>
    .msg-card { background: var(--admin-surface, #0d1524); border: 1px solid var(--admin-border, #1e293b); border-radius: 14px; padding: 22px; }
    .aud-btn { text-align: left; border: 1px solid var(--admin-border, #1e293b); background: rgba(255,255,255,.02); border-radius: 10px; padding: 13px 15px; cursor: pointer; transition: border-color .15s, background .15s; display: block; width: 100%; color: inherit; }
    .aud-btn:hover { border-color: rgba(200,255,0,.4); }
    .aud-btn.on { border-color: rgba(200,255,0,.55); background: rgba(200,255,0,.06); }
    .aud-btn .aud-n { font-family: 'IBM Plex Mono', monospace; font-size: 18px; font-weight: 700; color: #fff; }
    .aud-btn .aud-l { font-size: 12px; color: #8ea0bd; margin-top: 2px; }
    .aud-radio { display: none; }
    .msg-progress { height: 8px; border-radius: 4px; background: rgba(148,163,184,.15); overflow: hidden; }
    .msg-progress > i { display: block; height: 100%; background: var(--admin-accent, #c8ff00); width: var(--ui-pct, 0%); transition: width .4s; }
</style>

<div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 text-white fw-bold mb-1">Message Users</h1>
        <div class="text-muted" style="font-size:.85rem;">Email real groups of users — everyone, paid members, free members, or one person. Every send is logged.</div>
    </div>
    <a href="<?= url('admin/users') ?>" class="btn-admin btn-admin-outline"><i class="ph-bold ph-users-three"></i> User management</a>
</div>

<?php if ($flash !== ''): ?>
    <div class="admin-card mb-3" style="border-color: rgba(52,211,153,.4);">
        <div class="d-flex align-items-center gap-2" style="color:#34d399; font-weight:600;">
            <i class="ph-bold ph-check-circle"></i> <?= htmlspecialchars($flash) ?>
        </div>
        <?php if (!empty($chunkInfo) && $chunkInfo['total'] > 0): ?>
            <div class="msg-progress mt-2"><i style="--ui-pct: <?= (int)round($chunkInfo['done'] / max(1, $chunkInfo['total']) * 100) ?>%"></i></div>
        <?php endif; ?>
    </div>
<?php endif; ?>
<?php if ($errFlash !== ''): ?>
    <div class="admin-card mb-3" style="border-color: rgba(248,113,113,.4);">
        <div class="d-flex align-items-center gap-2" style="color:#f87171; font-weight:600;">
            <i class="ph-bold ph-x-circle"></i> <?= htmlspecialchars($errFlash) ?>
        </div>
    </div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-7">
        <div class="msg-card">
            <form method="POST" id="msgForm">
                <?= csrf_field() ?>
                <input type="hidden" name="act" value="send">
                <input type="hidden" name="offset" id="msgOffset" value="0">

                <label class="form-label-admin d-block mb-2">Audience</label>
                <div class="row g-2 mb-3">
                    <?php
                    $audiences = [
                        'all'    => ['Everyone',       $counts['all']],
                        'paid'   => ['Paid members',   $counts['paid']],
                        'free'   => ['Free members',   $counts['free']],
                        'single' => ['One user',       null],
                    ];
                    foreach ($audiences as $key => [$label, $n]): ?>
                        <div class="col-6 col-md-3">
                            <label class="aud-btn <?= ($audience ?? 'all') === $key ? 'on' : '' ?>">
                                <input class="aud-radio" type="radio" name="audience" value="<?= $key ?>" <?= ($audience ?? 'all') === $key ? 'checked' : '' ?>>
                                <span class="aud-n"><?= $n === null ? '1' : number_format($n) ?></span>
                                <div class="aud-l"><?= htmlspecialchars($label) ?></div>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Single-user picker (shown when the audience is 'single') -->
                <div id="singlePicker" class="mb-3" style="display:<?= ($audience ?? '') === 'single' ? 'block' : 'none' ?>;">
                    <label class="form-label-admin">User (search by name or email)</label>
                    <input type="text" id="singleSearch" class="form-control-admin w-100 mb-2" placeholder="Type to search…" autocomplete="off">
                    <input type="hidden" name="single_user_id" id="singleUserId" value="<?= (int)($_POST['single_user_id'] ?? 0) ?>">
                    <div id="singleResults" style="border:1px solid var(--admin-border,#1e293b);border-radius:10px;display:none;max-height:220px;overflow:auto;"></div>
                    <?php if (($audience ?? '') === 'single' && $singleId > 0):
                        $sel = db()->fetchOne("SELECT id, full_name, email FROM users WHERE id = ?", [$singleId]); ?>
                        <div class="p-2 rounded-2" style="background:rgba(200,255,0,.06);font-size:.85rem;color:#e5e7eb;">
                            Recipient: <strong><?= htmlspecialchars((string)($sel['full_name'] ?? '')) ?></strong> — <?= htmlspecialchars((string)($sel['email'] ?? '')) ?>
                        </div>
                    <?php endif; ?>
                </div>

                <label class="form-label-admin">Subject</label>
                <input type="text" name="subject" class="form-control-admin w-100 mb-3" required maxlength="180"
                       value="<?= htmlspecialchars((string)($_POST['subject'] ?? '')) ?>"
                       placeholder="What is this email about?">

                <label class="form-label-admin">Message (HTML allowed — it is wrapped in the branded template)</label>
                <textarea name="body" class="form-control-admin w-100" rows="9" required
                          placeholder="&lt;p&gt;We just shipped…&lt;/p&gt;"><?= htmlspecialchars((string)($_POST['body'] ?? '')) ?></textarea>
                <div class="text-muted mt-2" style="font-size:.78rem;">
                    The recipient's first name is added as the greeting automatically. Recipients never
                    see each other's addresses — every email is sent individually.
                </div>

                <button type="submit" class="btn-admin btn-admin-primary w-100 mt-3" id="msgSendBtn">
                    <i class="ph-bold ph-paper-plane-tilt"></i>
                    Send to <span id="audCountLabel"><?= number_format($counts['all']) ?></span> user(s)
                </button>
            </form>

            <?php if (!empty($nextAuto) && !empty($_POST)): ?>
                <!-- Chunked delivery: auto-continue with the next slice -->
                <form method="POST" id="nextChunkForm" style="display:none;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="act" value="send">
                    <input type="hidden" name="audience" value="<?= htmlspecialchars((string)($_POST['audience'] ?? '')) ?>">
                    <input type="hidden" name="single_user_id" value="<?= (int)($_POST['single_user_id'] ?? 0) ?>">
                    <input type="hidden" name="subject" value="<?= htmlspecialchars((string)($_POST['subject'] ?? '')) ?>">
                    <input type="hidden" name="body" value="<?= htmlspecialchars((string)($_POST['body'] ?? '')) ?>">
                    <input type="hidden" name="offset" value="<?= (int)$chunkInfo['done'] ?>">
                </form>
                <script>setTimeout(function () { document.getElementById('nextChunkForm').submit(); }, 900);</script>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="msg-card h-100">
            <h6 class="text-white fw-bold mb-3"><i class="ph-bold ph-info text-accent"></i> How audiences are decided</h6>
            <p style="color:#9aa7bd;font-size:.85rem;line-height:1.65;">
                <strong style="color:#e5e7eb;">Paid members</strong> are users with at least one successful
                plan payment — the same definition the dashboard's plan badge uses, so the two can never
                disagree. <strong style="color:#e5e7eb;">Free members</strong> are everyone else who
                registered. Counts update live.
            </p>
            <hr style="border-color: var(--admin-border,#1e293b);">
            <h6 class="text-white fw-bold mb-3"><i class="ph-bold ph-shield-check text-accent"></i> Delivery rules</h6>
            <ul style="color:#9aa7bd;font-size:.85rem;line-height:1.8;padding-left:18px;margin:0;">
                <li>Sent through the branded SMTP stack — the same path as receipts and 2FA codes.</li>
                <li>Large audiences are delivered in chunks so nothing times out mid-send.</li>
                <li>Each recipient gets an individual email; no addresses are shared between users.</li>
                <li>Successes <em>and</em> failures land in the email logs with the full subject.</li>
                <li>Only <strong>active</strong> accounts receive bulk mail — suspended users are skipped.</li>
            </ul>
        </div>
    </div>
</div>

<script>
(function () {
    var counts = <?= json_encode($counts) ?>;
    var radios = document.querySelectorAll('input[name="audience"]');
    var picker = document.getElementById('singlePicker');
    var countLabel = document.getElementById('audCountLabel');

    function refresh() {
        var picked = document.querySelector('input[name="audience"]:checked');
        var key = picked ? picked.value : 'all';
        radios.forEach(function (r) {
            r.closest('.aud-btn').classList.toggle('on', r.checked);
        });
        picker.style.display = key === 'single' ? 'block' : 'none';
        countLabel.textContent = key === 'single' ? '1' : (counts[key] !== undefined ? counts[key].toLocaleString() : '0');
    }
    radios.forEach(function (r) { r.addEventListener('change', refresh); });
    refresh();

    /* Single-user search */
    var search = document.getElementById('singleSearch');
    var results = document.getElementById('singleResults');
    var pickedId = document.getElementById('singleUserId');
    var t = null;
    if (search) {
        search.addEventListener('input', function () {
            clearTimeout(t);
            var q = search.value.trim();
            if (q.length < 2) { results.style.display = 'none'; return; }
            t = setTimeout(function () {
                fetch('<?= url('admin/users') ?>?lookup=' + encodeURIComponent(q), { headers: { 'X-Requested-With': 'fetch' } })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        var rows = (d && d.users) || [];
                        results.innerHTML = rows.length
                            ? rows.map(function (u) {
                                return '<button type="button" class="w-100 text-start px-3 py-2" style="background:transparent;border:0;border-bottom:1px solid var(--admin-border,#1e293b);color:#e5e7eb;font-size:.85rem;" data-id="' + u.id + '" data-name="' + (u.full_name || '').replace(/"/g, '&quot;') + '">' +
                                    (u.full_name || u.email) + ' <span style="color:#66748f;">' + u.email + '</span></button>';
                            }).join('')
                            : '<div class="px-3 py-2" style="color:#66748f;font-size:.85rem;">No match</div>';
                        results.style.display = 'block';
                    });
            }, 220);
        });
        results.addEventListener('click', function (e) {
            var b = e.target.closest('button[data-id]');
            if (!b) return;
            pickedId.value = b.getAttribute('data-id');
            search.value = b.textContent.trim();
            results.style.display = 'none';
        });
    }

    /* Disable double-submit during chunked sends */
    var form = document.getElementById('msgForm');
    form.addEventListener('submit', function () {
        var b = document.getElementById('msgSendBtn');
        b.disabled = true;
        b.innerHTML = '<i class="ph-bold ph-circle-notch"></i> Sending…';
    });
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
