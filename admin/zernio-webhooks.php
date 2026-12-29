<?php declare(strict_types=1);
require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/ThirdPartyGateway.php';
require_once __DIR__ . '/../modules/zernio_webhook.php';

$pageTitle = 'Zernio Webhooks';

/**
 * Admin management of the INBOUND Zernio webhook subscription
 * (Zernio → Adsbooster). One receiver: api/v1/zernio-webhook.php —
 * Standard Webhooks signature verified there; state applied by the queue
 * worker. The signing secret is platform configuration: shown once at
 * creation, stored through the credential chain (site_settings), masked
 * afterwards and never rendered again in full.
 */

$receiverUrl = rtrim((string)BASE_URL, '/') . '/api/v1/zernio-webhook.php';
$handledEvents = ZernioWebhook::handledActions();
$storedSecret = ZernioWebhook::resolveSecret();
$sandbox = ThirdPartyGateway::isSandboxMode('zernio');

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid CSRF security token.');
        redirect(url('admin/zernio-webhooks.php'));
    }
    $act = (string)($_POST['act'] ?? '');

    if ($act === 'create') {
        $name = trim((string)($_POST['name'] ?? 'Adsbooster receiver'));
        $events = array_values(array_intersect(
            array_map('strval', (array)($_POST['events'] ?? [])),
            array_keys($handledEvents)
        ));
        $res = ThirdPartyGateway::createZernioWebhook($name, $receiverUrl, $events);
        if (!empty($res['data']['simulated'])) {
            set_flash('error', 'Subscription held by the gateway sandbox (placeholder API key) — no endpoint was registered and no secret was issued. Configure the live Zernio key first.');
        } elseif (!empty($res['success'])) {
            $newId = (string)($res['data']['id'] ?? '');
            $secret = (string)($res['data']['secret'] ?? '');
            if ($secret !== '') {
                // Persist through the documented credential chain so the
                // receiver verifies immediately; masked on every later view.
                try {
                    db()->query(
                        "INSERT INTO site_settings (setting_key, setting_value) VALUES ('zernio_webhook_secret', ?)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                        [$secret]
                    );
                } catch (\Throwable $e) {
                    error_log('zernio-webhook secret persistence failed: ' . $e->getMessage());
                }
            }
            $_SESSION['zernio_webhook_secret_once'] = $secret;
            set_flash('success', 'Subscription created (' . ($newId !== '' ? 'id ' . $newId : 'id unavailable') . ').'
                . ($secret !== '' ? ' The signing secret was stored for the receiver and is shown below once.' : ' The gateway did not return a signing secret — set ZERNIO_WEBHOOK_SECRET manually.'));
        } else {
            set_flash('error', 'The gateway refused the subscription: ' . mb_substr((string)($res['error'] ?? ($res['data']['error'] ?? 'unknown gateway error')), 0, 300));
        }
        redirect(url('admin/zernio-webhooks.php'));
    }

    if ($act === 'test') {
        $webhookId = trim((string)($_POST['webhook_id'] ?? ''));
        $res = ThirdPartyGateway::testZernioWebhook($webhookId);
        if (!empty($res['data']['simulated'])) {
            set_flash('warning', (string)($res['data']['errorMessage'] ?? 'Sandbox — no test event was delivered.'));
        } elseif (!empty($res['success'])) {
            $delivered = !empty($res['data']['delivered']);
            $err = trim((string)($res['data']['errorMessage'] ?? ''));
            if ($delivered) {
                set_flash('success', 'Test event delivered — the receiver answered 2xx.');
            } else {
                set_flash('error', 'Test event was NOT delivered' . ($err !== '' ? ': ' . mb_substr($err, 0, 200) : '.'));
            }
        } else {
            set_flash('error', 'The gateway refused the test: ' . mb_substr((string)($res['error'] ?? 'unknown gateway error'), 0, 200));
        }
        redirect(url('admin/zernio-webhooks.php'));
    }

    if ($act === 'delete') {
        $webhookId = trim((string)($_POST['webhook_id'] ?? ''));
        $res = ThirdPartyGateway::deleteZernioWebhook($webhookId);
        if (!empty($res['data']['simulated'])) {
            set_flash('error', 'Sandbox — the endpoint was not deleted (nothing is registered under a placeholder key).');
        } elseif (!empty($res['success'])) {
            set_flash('success', 'Subscription deleted. Remember to remove the stored signing secret if you no longer use webhooks.');
        } else {
            set_flash('error', 'The gateway refused the deletion: ' . mb_substr((string)($res['error'] ?? 'unknown gateway error'), 0, 200));
        }
        redirect(url('admin/zernio-webhooks.php'));
    }

    redirect(url('admin/zernio-webhooks.php'));
}

// Read-only gateway inspections
$webhooks = [];
$webhookError = '';
$res = ThirdPartyGateway::listZernioWebhooks();
if (!empty($res['success']) && empty($res['data']['simulated']) && is_array($res['data'] ?? null)) {
    $items = (array)(($res['data']['data'] ?? null) ?? ($res['data']['items'] ?? []));
    foreach ($items as $w) {
        if (is_array($w)) {
            $webhooks[] = $w;
        }
    }
} elseif (!empty($res['data']['simulated'])) {
    $webhookError = 'Sandbox mode (placeholder API key) — no subscriptions can be listed or registered.';
} else {
    $webhookError = 'The gateway could not list subscriptions: ' . mb_substr((string)($res['error'] ?? 'unknown gateway error'), 0, 200);
}

$selectedId = trim((string)($_GET['webhook'] ?? ($webhooks[0]['id'] ?? '')));
$deliveries = [];
$deliveryError = '';
if ($selectedId !== '' && $webhookError === '') {
    $res = ThirdPartyGateway::getZernioWebhookDeliveries($selectedId, ['limit' => 10]);
    if (!empty($res['success']) && empty($res['data']['simulated']) && is_array($res['data'] ?? null)) {
        $items = (array)(($res['data']['data'] ?? null) ?? []);
        foreach ($items as $d) {
            if (is_array($d)) {
                $deliveries[] = $d;
            }
        }
    } elseif (empty($res['data']['simulated'])) {
        $deliveryError = mb_substr((string)($res['error'] ?? 'unknown gateway error'), 0, 200);
    }
}

$secretOnce = '';
if (!empty($_SESSION['zernio_webhook_secret_once'])) {
    $secretOnce = (string)$_SESSION['zernio_webhook_secret_once'];
    unset($_SESSION['zernio_webhook_secret_once']);
}
$secretMasked = $storedSecret !== ''
    ? substr($storedSecret, 0, 7) . '…' . substr($storedSecret, -4)
    : '(not configured)';

require_once __DIR__ . '/../includes/admin_guard.php'; // keeps guards consistent for render
?>
<style>
    .zwh-card { background: var(--ui-surface, #14161b); border: 1px solid var(--ui-border, rgba(255,255,255,.08)); border-radius: 12px; padding: 22px; margin-bottom: 20px; }
    .zwh-table { width: 100%; font-size: 13px; border-collapse: collapse; }
    .zwh-table th { text-align: left; color: var(--ui-fg2, #9aa3b2); font-weight: 600; padding: 8px 10px; border-bottom: 1px solid var(--ui-border, rgba(255,255,255,.08)); }
    .zwh-table td { padding: 9px 10px; border-bottom: 1px solid var(--ui-border, rgba(255,255,255,.06)); word-break: break-word; }
    .zwh-badge { display: inline-block; padding: 2px 9px; border-radius: 999px; font-size: 11px; font-weight: 600; }
    .zwh-ok { background: rgba(34,197,94,.15); color: #4ade80; }
    .zwh-bad { background: rgba(239,68,68,.15); color: #f87171; }
    .zwh-off { background: rgba(148,163,184,.15); color: #cbd5e1; }
    .zwh-events { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 6px 18px; }
    .zwh-events label { font-size: 13px; display: flex; gap: 8px; align-items: baseline; }
    .zwh-events .desc { color: var(--ui-fg2, #9aa3b2); font-size: 12px; }
    .zwh-code { font-family: ui-monospace, monospace; font-size: 12px; background: rgba(148,163,184,.1); border-radius: 6px; padding: 2px 7px; word-break: break-all; }
</style>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4">
    <div>
        <h1 class="h4 fw-bold mb-1">Zernio webhooks</h1>
        <p class="text-white-50 mb-0" style="font-size:14px">The inbound subscription that lets Zernio tell Adsbooster what happened — posts published or failed on the platforms, connections changing. One receiver, signature-verified.</p>
    </div>
</div>

<?php if ($flash = get_flash('success')): ?><div class="alert alert-success"><?= e($flash) ?></div><?php endif; ?>
<?php if ($flash = get_flash('error')): ?><div class="alert alert-danger"><?= e($flash) ?></div><?php endif; ?>
<?php if ($flash = get_flash('warning')): ?><div class="alert alert-warning"><?= e($flash) ?></div><?php endif; ?>

<?php if ($sandbox): ?>
<div class="alert alert-warning">
    <strong>Sandbox mode.</strong> The Zernio API key is a placeholder — no subscription can be registered and no event can ever be delivered. Configure the live key first; this page will show and manage the real subscription afterwards.
</div>
<?php endif; ?>

<?php if ($secretOnce !== ''): ?>
<div class="alert alert-warning">
    <strong>Signing secret — shown once.</strong> It is already stored for the receiver
    (site_settings <span class="zwh-code">zernio_webhook_secret</span>). To keep it in configuration instead, put
    <span class="zwh-code">'zernio_webhook_secret' => '<?= e($secretOnce) ?>'</span> in <span class="zwh-code">config/keys.local.php</span> and clear the setting. This value is never displayed again.
</div>
<?php endif; ?>

<div class="zwh-card">
    <h2 class="h6 fw-bold mb-3">Receiver</h2>
    <table class="zwh-table">
        <tr><th style="width:220px">Endpoint URL</th><td><span class="zwh-code"><?= e($receiverUrl) ?></span></td></tr>
        <tr><th>Signature</th><td>Standard Webhooks <span class="zwh-code">v1</span> HMAC-SHA256 over <span class="zwh-code">{id}.{timestamp}.{body}</span>, verified on every delivery (±5 min freshness)</td></tr>
        <tr><th>Processing</th><td>Events are stored (unique per event id — duplicates and redeliveries never double-apply) and applied by the async worker: post published/failed sync, platform deletions notify the owner, account connection changes update status.</td></tr>
        <tr><th>Stored secret</th><td><span class="zwh-code"><?= e($secretMasked) ?></span></td></tr>
    </table>
</div>

<div class="zwh-card">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <h2 class="h6 fw-bold mb-0">Registered endpoints</h2>
    </div>
    <?php if ($webhookError !== ''): ?>
        <div class="alert alert-warning mb-0"><?= e($webhookError) ?></div>
    <?php elseif ($webhooks === []): ?>
        <p class="text-white-50 mb-0" style="font-size:14px">No webhook endpoint is registered yet. Create one below — Zernio will then push events to Adsbooster instead of the platform waiting for polls.</p>
    <?php else: ?>
        <table class="zwh-table">
            <thead><tr><th>Name</th><th>Endpoint</th><th>Events</th><th>Status</th><th>Failures</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($webhooks as $w): ?>
                <tr>
                    <td class="fw-semibold"><?= e((string)($w['name'] ?? '—')) ?><div class="text-white-50" style="font-size:11px"><?= e((string)($w['id'] ?? '')) ?></div></td>
                    <td><span class="zwh-code"><?= e((string)($w['url'] ?? '')) ?></span></td>
                    <td style="max-width:260px"><?= e(implode(', ', array_slice((array)($w['events'] ?? []), 0, 5))) . (count((array)($w['events'] ?? [])) > 5 ? ' …' : '') ?></td>
                    <td>
                        <?php $active = !empty($w['isActive']); ?>
                        <span class="zwh-badge <?= $active ? 'zwh-ok' : 'zwh-off' ?>"><?= $active ? 'Active' : 'Paused/disabled' ?></span>
                    </td>
                    <td><?= (int)($w['failureCount'] ?? 0) ?></td>
                    <td>
                        <div class="d-flex gap-2">
                            <a class="btn btn-sm btn-outline-light" href="<?= e(url('admin/zernio-webhooks.php') . '?webhook=' . urlencode((string)($w['id'] ?? ''))) ?>">Deliveries</a>
                            <form method="POST" onsubmit="return confirm('Delete this webhook subscription? Events will stop flowing.')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="act" value="delete">
                                <input type="hidden" name="webhook_id" value="<?= e((string)($w['id'] ?? '')) ?>">
                                <button class="btn btn-sm btn-outline-light" type="submit">Delete</button>
                            </form>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>

<?php if ($selectedId !== '' && $webhookError === ''): ?>
<div class="zwh-card">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <h2 class="h6 fw-bold mb-0">Recent delivery attempts <span class="text-white-50 fw-normal" style="font-size:12px">(last 10 — each row is one attempt)</span></h2>
        <form method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="act" value="test">
            <input type="hidden" name="webhook_id" value="<?= e($selectedId) ?>">
            <button class="btn btn-sm btn-main-600" type="submit"><i class="ph ph-paper-plane-tilt"></i> Send test event</button>
        </form>
    </div>
    <?php if ($deliveryError !== ''): ?>
        <div class="alert alert-warning mb-0"><?= e($deliveryError) ?></div>
    <?php elseif ($deliveries === []): ?>
        <p class="text-white-50 mb-0" style="font-size:14px">No delivery attempts recorded in the last 24 hours.</p>
    <?php else: ?>
        <table class="zwh-table">
            <thead><tr><th>When</th><th>Event</th><th>Attempt</th><th>HTTP</th><th>Outcome</th></tr></thead>
            <tbody>
            <?php foreach ($deliveries as $d): ?>
                <?php $ok = !empty($d['success']) || ((int)($d['statusCode'] ?? 0) >= 200 && (int)($d['statusCode'] ?? 0) < 300); ?>
                <tr>
                    <td><?= e(!empty($d['createdAt']) ? date('j M H:i:s', strtotime((string)$d['createdAt'])) : '—') ?></td>
                    <td class="fw-semibold"><?= e((string)($d['eventType'] ?? ($d['eventId'] ?? '—'))) ?></td>
                    <td><?= (int)($d['attemptNumber'] ?? 1) ?></td>
                    <td><?= $d['statusCode'] !== null ? (int)$d['statusCode'] : '—' ?></td>
                    <td><span class="zwh-badge <?= $ok ? 'zwh-ok' : 'zwh-bad' ?>"><?= $ok ? 'Delivered' : e(mb_substr((string)($d['errorMessage'] ?? 'failed'), 0, 60)) ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="zwh-card">
    <h2 class="h6 fw-bold mb-1">Create the subscription</h2>
    <p class="text-white-50" style="font-size:13px">Subscribe only to the events the receiver applies. The gateway signs deliveries with a secret it generates — store it when asked.</p>
    <form method="POST">
        <?= csrf_field() ?>
        <input type="hidden" name="act" value="create">
        <div class="row g-3">
            <div class="col-md-5">
                <label class="form-label" for="zwh_name">Endpoint name</label>
                <input class="form-control" id="zwh_name" name="name" value="Adsbooster receiver" required>
            </div>
            <div class="col-md-7">
                <label class="form-label">Receiver URL (fixed)</label>
                <input class="form-control" value="<?= e($receiverUrl) ?>" disabled>
            </div>
        </div>
        <div class="mt-3 mb-3">
            <label class="form-label">Events to receive</label>
            <div class="zwh-events">
                <?php foreach ($handledEvents as $evt => $desc): ?>
                <label>
                    <input type="checkbox" name="events[]" value="<?= e($evt) ?>" <?= in_array($evt, ['post.published', 'post.failed', 'account.disconnected'], true) ? 'checked' : '' ?>>
                    <span><span class="zwh-code"><?= e($evt) ?></span><br><span class="desc"><?= e($desc) ?></span></span>
                </label>
                <?php endforeach; ?>
            </div>
        </div>
        <button class="btn btn-main-600" type="submit" <?= $sandbox ? 'disabled' : '' ?>><i class="ph ph-plus"></i> Create subscription</button>
        <?php if ($sandbox): ?><span class="text-white-50 ms-2" style="font-size:13px">disabled in sandbox mode</span><?php endif; ?>
    </form>
</div>
