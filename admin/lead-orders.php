<?php declare(strict_types=1);
require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/rate_sheet.php';

$pageTitle = 'Lead Orders';

/**
 * Lead-list fulfilment.
 *
 * The '1,000 Leads' product is delivered by a human: a paid order opens a
 * `lead_orders` row (status 'pending'), an operator attaches the real CSV
 * here, and the buyer downloads it from their Billing page.
 *
 * Nothing here ever generates a lead list — the file is always one the
 * operator uploaded, and the buyer is notified only after the upload landed.
 */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid CSRF token.');
        redirect(url('admin/lead-orders'));
    }

    $act    = (string)($_POST['act'] ?? '');
    $orderId = (int)($_POST['order_id'] ?? 0);

    $order = $orderId > 0
        ? db()->fetchOne("SELECT * FROM lead_orders WHERE id = ?", [$orderId])
        : null;

    if ($order === null) {
        set_flash('error', 'That lead order does not exist.');
        redirect(url('admin/lead-orders'));
    }

    if ($act === 'processing') {
        if ($order['status'] === 'pending') {
            db()->update('lead_orders', [
                'status' => 'processing',
                'notes'  => 'Being prepared by the Adsbooster team.',
            ], 'id = ? AND status = ?', [$orderId, 'pending']);
            set_flash('success', "Order #{$orderId} marked as processing.");
        } else {
            set_flash('error', "Order #{$orderId} is already '{$order['status']}'.");
        }
        redirect(url('admin/lead-orders'));
    }

    if ($act === 'deliver') {
        $file = $_FILES['lead_csv'] ?? null;
        if (!is_array($file) || (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            set_flash('error', 'Choose the CSV lead list to deliver.');
            redirect(url('admin/lead-orders'));
        }

        $problem = validate_upload(
            $file,
            ['csv'],
            ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel'],
            10 * 1024 * 1024
        );
        if ($problem !== null) {
            set_flash('error', 'Upload rejected: ' . $problem);
            redirect(url('admin/lead-orders'));
        }

        $path = store_upload($file, 'uploads/leads', 'csv', 'leads_order_' . $orderId);
        if ($path === null) {
            set_flash('error', 'The file could not be stored — check that uploads/leads is writable.');
            redirect(url('admin/lead-orders'));
        }

        // Replace the previous file so an old list is never downloadable.
        $previous = trim((string)($order['deliverable_path'] ?? ''));
        if ($previous !== '' && $previous !== $path) {
            $oldAbs = realpath(ROOT_PATH . '/' . ltrim($previous, '/'));
            $base   = realpath(ROOT_PATH . '/uploads/leads');
            if ($oldAbs !== false && $base !== false && str_starts_with($oldAbs, $base) && is_file($oldAbs)) {
                @unlink($oldAbs);
            }
        }

        db()->update('lead_orders', [
            'status'          => 'delivered',
            'deliverable_path'=> $path,
            'delivered_at'    => date('Y-m-d H:i:s'),
            'notes'           => trim((string)($_POST['notes'] ?? '')) ?: null,
        ], 'id = ?', [$orderId]);

        // Tell the buyer — email + in-app bell, pointing at the owner-only
        // Billing download. The two channels are reported separately so the
        // operator knows exactly what the buyer received.
        $buyer = db()->fetchOne("SELECT id, email FROM users WHERE id = ?", [(int)$order['user_id']]);
        if ($buyer === null || empty($buyer['email'])) {
            set_flash('success', "Order #{$orderId} delivered"
                . ' — the buyer account could not be found, so no notification was sent. Notify them manually.');
            redirect(url('admin/lead-orders'));
        }

        $notified = false;
        try {
            require_once __DIR__ . '/../modules/notifier.php';
            $notified = Notifier::user((int)$order['user_id'], 'lead_list_ready', [
                'leads_count'  => number_format((int)$order['leads_count']),
                'order_id'     => (string)$orderId,
                'download_link'=> BASE_URL . '/billing?download_lead=' . $orderId,
                'summary'      => 'Your ' . number_format((int)$order['leads_count'])
                                  . '-lead list is ready — download the CSV from your Billing page.',
                'link'         => BASE_URL . '/billing',
            ]);
        } catch (\Throwable $e) {
            error_log('Lead order notification failed: ' . $e->getMessage());
        }

        // Notifier::user writes the in-app bell notice before it attempts the
        // email, so a false return means "the email failed", not "the buyer
        // heard nothing".
        set_flash('success', "Order #{$orderId} delivered"
            . ($notified
                ? ' — the buyer was notified (email + in-app bell).'
                : ' — the in-app bell notice was sent, but the email could not be delivered. Notify them manually if needed.'));
        redirect(url('admin/lead-orders'));
    }

    set_flash('error', 'Unknown action.');
    redirect(url('admin/lead-orders'));
}

$filter = (string)($_GET['status'] ?? 'all');
if (!in_array($filter, ['all', 'pending', 'processing', 'delivered'], true)) {
    $filter = 'all';
}

$orders = [];
try {
    $sql = "SELECT lo.*, u.full_name, u.email
            FROM lead_orders lo
            LEFT JOIN users u ON u.id = lo.user_id";
    $params = [];
    if ($filter !== 'all') {
        $sql .= " WHERE lo.status = ?";
        $params[] = $filter;
    }
    $sql .= " ORDER BY lo.created_at DESC LIMIT 100";
    $orders = db()->fetchAll($sql, $params);
} catch (\Throwable $e) {
    error_log('Lead orders list failed: ' . $e->getMessage());
}

$counts = ['all' => 0, 'pending' => 0, 'processing' => 0, 'delivered' => 0];
try {
    foreach (db()->fetchAll("SELECT status, COUNT(*) AS n FROM lead_orders GROUP BY status") as $row) {
        $status = (string)$row['status'];
        if (isset($counts[$status])) {
            $counts[$status] = (int)$row['n'];
        }
        $counts['all'] += (int)$row['n'];
    }
} catch (\Throwable $e) {
    error_log('Lead order counts failed: ' . $e->getMessage());
}

require_once __DIR__ . '/sidebar.php';
?>

<div class="row g-3 mb-4">
    <?php foreach ([
        ['all', 'All Orders', 'ph-list-checks', 'cyan'],
        ['pending', 'Awaiting Delivery', 'ph-clock', 'yellow'],
        ['processing', 'Being Prepared', 'ph-spinner-gap', 'green'],
        ['delivered', 'Delivered', 'ph-check-circle', 'blue'],
    ] as [$key, $label, $icon, $tone]): ?>
        <div class="col-xl-3 col-md-6">
            <a href="<?= e(BASE_URL . '/admin/lead-orders?status=' . $key) ?>" class="text-decoration-none">
                <div class="admin-stat">
                    <div class="card-icon <?= e($tone) ?>"><i class="ph-bold <?= e($icon) ?>"></i></div>
                    <div class="stat-meta">
                        <div class="stat-label"><?= e($label) ?></div>
                        <div class="stat-value"><?= (int)($counts[$key] ?? 0) ?></div>
                    </div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>

<div class="admin-card">
    <div class="d-flex align-items-center justify-content-between mb-3">
        <h6 class="text-white fw-bold mb-0">Lead Orders</h6>
        <span class="stat-label"><?= e(RateSheet::leadPackName()) ?> — <?= e(price_ngn_fmt(RateSheet::packPrice())) ?> per <?= number_format(RateSheet::leadPackCount()) ?> leads</span>
    </div>

    <?php if (empty($orders)): ?>
        <p class="text-white-50 mb-0">No lead orders<?= $filter !== 'all' ? ' with that status' : ' yet' ?>. Orders appear here the moment a customer pays for a lead pack.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-dark table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th style="font-size:11px;">Order</th>
                        <th style="font-size:11px;">Customer</th>
                        <th style="font-size:11px;">Leads</th>
                        <th style="font-size:11px;">Paid</th>
                        <th style="font-size:11px;">Status</th>
                        <th style="font-size:11px;">Ordered</th>
                        <th style="font-size:11px;">Delivery</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($orders as $o): ?>
                    <?php
                    $status = (string)($o['status'] ?? '');
                    $badge = match ($status) {
                        'delivered'  => 'bg-success bg-opacity-25 text-success',
                        'processing' => 'bg-warning bg-opacity-25 text-warning',
                        'refunded'   => 'bg-secondary',
                        default      => 'bg-secondary',
                    };
                    ?>
                    <tr>
                        <td class="text-white fw-bold">#<?= (int)$o['id'] ?></td>
                        <td class="text-white">
                            <?= htmlspecialchars((string)($o['full_name'] ?? '—')) ?>
                            <div style="font-size:11px;color:var(--admin-text-muted);"><?= htmlspecialchars((string)($o['email'] ?? '')) ?></div>
                        </td>
                        <td class="text-white"><?= number_format((int)($o['leads_count'] ?? 0)) ?></td>
                        <td class="text-white"><?= e(price_ngn_fmt((float)($o['price_ngn'] ?? 0))) ?></td>
                        <td><span class="badge <?= e($badge) ?> font-size-11 px-2 py-1"><?= e(ucfirst($status)) ?></span></td>
                        <td class="text-white-50" style="font-size:12px;"><?= e((string)($o['created_at'] ?? '')) ?></td>
                        <td>
                            <?php if ($status === 'delivered'): ?>
                                <div style="font-size:11px;color:var(--admin-text-muted);margin-bottom:6px;">
                                    Delivered <?= e((string)($o['delivered_at'] ?? '')) ?>
                                </div>
                                <form method="POST" enctype="multipart/form-data">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="act" value="deliver">
                                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                    <input type="file" name="lead_csv" accept=".csv,text/csv" required
                                           class="form-control-admin form-control-sm mb-2">
                                    <button type="submit" class="btn btn-sm btn-outline-light">Replace file</button>
                                </form>
                            <?php elseif ($status === 'pending'): ?>
                                <form method="POST" class="mb-2">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="act" value="processing">
                                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-light">Mark processing</button>
                                </form>
                                <form method="POST" enctype="multipart/form-data">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="act" value="deliver">
                                    <input type="hidden" name="order_id" value="<?= (int)$o['id'] ?>">
                                    <input type="file" name="lead_csv" accept=".csv,text/csv" required
                                           class="form-control-admin form-control-sm mb-2">
                                    <button type="submit" class="btn btn-sm btn-primary">Deliver CSV</button>
                                </form>
                            <?php else: ?>
                                <span class="text-white-50" style="font-size:12px;"><?= e(ucfirst($status)) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
