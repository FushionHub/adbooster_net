<?php declare(strict_types=1);
/**
 * Unified Inbox (§7F): inbound comments/DMs ingested by the queue worker
 * from Zernio webhooks, keyword automation rules, and replies. Sends are
 * queued worker jobs only — this page never calls the gateway directly.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/AsyncQueue.php';
require_once __DIR__ . '/modules/audit_log.php';

$pageTitle = 'Inbox — ' . get_setting('site_name', 'Adsbooster.net');
$userId = (int)current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token.');
        redirect(url('inbox'));
    }
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'mark_read') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            db()->update('social_inbox_messages', ['status' => 'read'], 'id = ? AND user_id = ?', [$id, $userId]);
        }
        redirect(url('inbox'));
    }

    if ($action === 'reply') {
        $id = (int)($_POST['id'] ?? 0);
        $text = trim((string)($_POST['reply_text'] ?? ''));
        $row = $id > 0 ? db()->fetchOne('SELECT * FROM social_inbox_messages WHERE id = ? AND user_id = ?', [$id, $userId]) : null;
        if (!$row) {
            set_flash('error', 'Message not found.');
            redirect(url('inbox'));
        }
        if ($text === '') {
            set_flash('error', 'Reply text is empty.');
            redirect(url('inbox'));
        }
        $queued = 0;
        if (!empty($row['conversation_id'])) {
            $queued = AsyncQueue::push($userId, 'zernio_inbox_reply', [
                'conversation_id'      => (string)$row['conversation_id'],
                'platform_account_id'  => (string)($row['platform_account_id'] ?? ''),
                'message'              => mb_substr($text, 0, 2000),
                'inbox_message_id'     => $id,
            ]);
        } elseif ((string)$row['message_type'] === 'comment' && !empty($row['external_id'])) {
            $queued = AsyncQueue::push($userId, 'zernio_comment_private_reply', [
                'comment_id'       => (string)$row['external_id'],
                'text'             => mb_substr($text, 0, 1000),
                'inbox_message_id' => $id,
                'rule_id'          => 0,
            ]);
        }
        if ($queued > 0) {
            set_flash('success', 'Reply queued — it is sent by the background worker and only marked sent on Zernio confirmation.');
        } else {
            set_flash('error', 'This message cannot be replied to from here (no conversation/comment target stored).');
        }
        redirect(url('inbox'));
    }

    if ($action === 'save_rule') {
        $tpl = trim((string)($_POST['reply_template'] ?? ''));
        if ($tpl === '') {
            set_flash('error', 'A reply template is required for an automation rule.');
            redirect(url('inbox'));
        }
        db()->insert('social_inbox_rules', [
            'user_id'             => $userId,
            'trigger_keywords'    => mb_substr(trim((string)($_POST['trigger_keywords'] ?? '')), 0, 500),
            'platforms'           => mb_substr(trim((string)($_POST['platforms'] ?? 'instagram,facebook,tiktok,whatsapp')), 0, 255),
            'auto_dm_enabled'     => isset($_POST['auto_dm_enabled']) ? 1 : 0,
            'promo_discount_code' => mb_substr(trim((string)($_POST['promo_discount_code'] ?? '')), 0, 100),
            'product_link'        => mb_substr(trim((string)($_POST['product_link'] ?? '')), 0, 500) ?: null,
            'reply_template'      => $tpl,
            'is_active'           => isset($_POST['is_active']) ? 1 : 0,
        ]);
        audit_write('user', $userId, $userId, 'inbox_rule_created', 'social_inbox_rule', null);
        set_flash('success', 'Rule saved. Matching comments will queue a DM reply via the worker.');
        redirect(url('inbox'));
    }

    if ($action === 'toggle_rule' || $action === 'delete_rule') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            if ($action === 'delete_rule') {
                db()->delete('social_inbox_rules', 'id = ? AND user_id = ?', [$id, $userId]);
            } else {
                $rule = db()->fetchOne('SELECT is_active FROM social_inbox_rules WHERE id = ? AND user_id = ?', [$id, $userId]);
                if ($rule) {
                    db()->update('social_inbox_rules', ['is_active' => empty($rule['is_active']) ? 1 : 0], 'id = ? AND user_id = ?', [$id, $userId]);
                }
            }
        }
        redirect(url('inbox'));
    }

    redirect(url('inbox'));
}

$messages = [];
try {
    $messages = db()->fetchAll(
        'SELECT * FROM social_inbox_messages WHERE user_id = ? ORDER BY id DESC LIMIT 50',
        [$userId]
    );
} catch (\Throwable $e) {
    $messages = [];
}
$rules = [];
try {
    $rules = db()->fetchAll('SELECT * FROM social_inbox_rules WHERE user_id = ? ORDER BY id DESC', [$userId]);
} catch (\Throwable $e) {
    $rules = [];
}

require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:28px">
        <div>
            <h1 class="page-title">Inbox</h1>
            <p class="page-subtitle">Comments and DMs synced from your connected accounts via Zernio. Replies are queued and sent by the background worker.</p>
        </div>
    </div>

    <div class="card-dark" style="padding:24px;margin-bottom:24px">
        <h5 style="font-weight:700;margin-bottom:16px;color:var(--fg)">Messages</h5>
        <?php if ($messages === []): ?>
            <p style="color:var(--fg3)">Nothing here yet. New comments and DMs on connected accounts appear automatically once your Zernio webhook is subscribed and events flow in.</p>
        <?php else: ?>
            <?php foreach ($messages as $m): ?>
                <div style="border-bottom:1px solid var(--border);padding:14px 0">
                    <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
                        <strong><?= e((string)$m['sender_name']) ?></strong>
                        <span style="font-size:11px;color:var(--fg3)">
                            <?= e((string)$m['platform']) ?> · <?= e((string)$m['message_type']) ?> · <?= e((string)$m['status']) ?>
                            · <?= e((string)($m['received_at'] ?? '')) ?>
                            <?php if (!empty($m['ai_auto_replied'])): ?>· DM queued by rule<?php endif; ?>
                        </span>
                    </div>
                    <p style="margin:6px 0"><?= e((string)$m['message_text']) ?></p>
                    <?php if (!empty($m['auto_reply_text'])): ?>
                        <p style="font-size:12px;color:var(--fg3)">Queued reply: <?= e((string)$m['auto_reply_text']) ?></p>
                    <?php endif; ?>
                    <div style="display:flex;gap:8px;flex-wrap:wrap">
                        <?php if ((string)$m['status'] === 'unread'): ?>
                            <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="mark_read"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>"><button class="btn-outline-dark btn-sm" type="submit">Mark read</button></form>
                        <?php endif; ?>
                        <?php if (!empty($m['conversation_id']) || ((string)$m['message_type'] === 'comment' && !empty($m['external_id']))): ?>
                            <form method="POST" style="display:flex;gap:6px;flex:1;min-width:260px">
                                <?= csrf_field() ?><input type="hidden" name="action" value="reply"><input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <input type="text" name="reply_text" class="form-control" placeholder="Write a reply…" required maxlength="1000">
                                <button class="btn-accent btn-sm" type="submit">Reply</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div class="card-dark" style="padding:24px">
        <h5 style="font-weight:700;margin-bottom:8px;color:var(--fg)">Comment-to-DM Rules</h5>
        <p style="font-size:12px;color:var(--fg3);margin-bottom:16px">When a comment contains a trigger keyword, the worker queues a private DM reply using your template. Placeholders: <code>{username}</code>, <code>{code}</code>, <code>{link}</code>. Platforms only answer private replies on Facebook/Instagram comments, once per comment within 7 days.</p>
        <?php foreach ($rules as $r): ?>
            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;border-bottom:1px solid var(--border);padding:10px 0">
                <span style="font-size:13px">
                    <strong><?= e((string)$r['trigger_keywords']) ?></strong> · <?= e((string)$r['platforms']) ?>
                    · <?= !empty($r['is_active']) ? 'active' : 'inactive' ?><?= !empty($r['auto_dm_enabled']) ? ' · auto-DM on' : '' ?>
                </span>
                <span style="display:flex;gap:6px">
                    <form method="POST"><?= csrf_field() ?><input type="hidden" name="action" value="toggle_rule"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn-outline-dark btn-sm" type="submit"><?= !empty($r['is_active']) ? 'Deactivate' : 'Activate' ?></button></form>
                    <form method="POST" onsubmit="return confirm('Delete this rule?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete_rule"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn-outline-dark btn-sm" type="submit">Delete</button></form>
                </span>
            </div>
        <?php endforeach; ?>
        <form method="POST" style="margin-top:18px">
            <?= csrf_field() ?><input type="hidden" name="action" value="save_rule">
            <div class="row g-3">
                <div class="col-md-4"><label class="form-label">Trigger keywords (comma separated)</label><input type="text" name="trigger_keywords" class="form-control" value="price, how to buy, link" required></div>
                <div class="col-md-4"><label class="form-label">Platforms (comma separated)</label><input type="text" name="platforms" class="form-control" value="instagram,facebook"></div>
                <div class="col-md-4"><label class="form-label">Promo code</label><input type="text" name="promo_discount_code" class="form-control" placeholder="FLASH15"></div>
                <div class="col-md-4"><label class="form-label">Product link</label><input type="url" name="product_link" class="form-control" placeholder="https://…"></div>
                <div class="col-md-8"><label class="form-label">Reply template</label><input type="text" name="reply_template" class="form-control" placeholder="Hi {username}, here is the link: {link} (code {code})" required></div>
            </div>
            <div class="form-check" style="margin-top:10px">
                <input type="checkbox" class="form-check-input" id="rule-dm" name="auto_dm_enabled" value="1" checked><label class="form-check-label" for="rule-dm">Auto-DM on match</label>
                <input type="checkbox" class="form-check-input" id="rule-active" name="is_active" value="1" checked style="margin-left:16px"><label class="form-check-label" for="rule-active">Active</label>
            </div>
            <button type="submit" class="btn-accent btn-sm" style="margin-top:12px">Add Rule</button>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
