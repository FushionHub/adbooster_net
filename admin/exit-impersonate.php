<?php declare(strict_types=1);

/**
 * Exit impersonation — restores the admin's own session after "view as user".
 */
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/audit_log.php';

if (!empty($_SESSION['impersonator']['id'])) {
    $adminId = (int)$_SESSION['impersonator']['id'];
    $admin   = db()->fetchOne(
        "SELECT * FROM users WHERE id = ? AND role IN ('admin', 'superadmin') AND status = 'active'",
        [$adminId]
    );

    if ($admin) {
        $impersonator = (array)($_SESSION['impersonator'] ?? []);
        $impersonatedId = (int)current_user_id();
        unset($_SESSION['impersonator']);
        auth_login($admin);
        $_SESSION['admin_id']    = (int)$admin['id'];
        $_SESSION['admin_email'] = $admin['email'];
        $_SESSION['admin_name']  = $admin['full_name'];
        // Keep the 2FA gate honest: restore the exact stamp this session
        // held BEFORE impersonating (never a blanket `1`). If that stamp
        // is stale, admin_guard simply re-challenges on the next /admin hit.
        $restoredAt = (int)($impersonator['admin_2fa_verified_at'] ?? 0);
        if ($restoredAt > 1000000000) {
            $_SESSION['admin_2fa_verified'] = $restoredAt;
        } else {
            unset($_SESSION['admin_2fa_verified']);
        }
        audit_write('admin', (int)$admin['id'], $impersonatedId ?: null, 'impersonation_ended', 'user', $impersonatedId ?: null);
        set_flash('success', 'Exited impersonation — you are back in your admin account.');
        redirect(url('admin/users'));
    }
}

// Stash missing or admin no longer valid — end the session cleanly.
$_SESSION = [];
session_destroy();
set_flash('error', 'Session ended. Please sign in again.');
redirect(url('admin-login'));
