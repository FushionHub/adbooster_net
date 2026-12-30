<?php
declare(strict_types=1);

/**
 * Admin Authentication Guard
 * Adsbooster.net
 *
 * Protects everything under /admin/. Requires an authenticated session with
 * role = 'admin' and a completed 2FA challenge.
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';

// â”€â”€ 1. Must be an authenticated admin â”€â”€
if (!is_logged_in() || !in_array(current_user_role(), ['admin', 'superadmin'], true)) {
    set_flash('error', 'Unauthorized access. Admin login required.');
    redirect(url('admin-login'));
}

// â”€â”€ 2. Account must still be active â”€â”€
$adminRow = db()->fetchOne(
    "SELECT id, status, two_factor_enabled, totp_enabled FROM users WHERE id = ? AND role IN ('admin', 'superadmin')",
    [current_user_id()]
);

if (!$adminRow || $adminRow['status'] !== 'active') {
    $_SESSION = [];
    session_destroy();
    set_flash('error', 'Admin account has been suspended.');
    redirect(url('admin-login'));
}

// â”€â”€ 3. Enforce two-factor for every admin â”€â”€
// Columns differ across releases (`two_factor_enabled` is the canonical one,
// `totp_enabled` predates it) so both are accepted.
$adminHas2FA = !empty($adminRow['two_factor_enabled']) || !empty($adminRow['totp_enabled']);

// Freshness window (master prompt §8): a challenge passed long ago must not
// ride the whole session. admin_2fa_verified is a Unix timestamp (set by
// admin/totp-verify.php + security-2fa.php); a legacy literal `1` is stale.
$admin2faVerifiedAt = (int)($_SESSION['admin_2fa_verified'] ?? 0);
$admin2faFresh = $admin2faVerifiedAt > 1000000000 && (time() - $admin2faVerifiedAt) <= 30 * 60;

if ($adminHas2FA && !$admin2faFresh) {
    // Remember where we were headed so 2FA can return the user there.
    if (empty($_SESSION['admin_post_2fa_url'])) {
        $_SESSION['admin_post_2fa_url'] = $_SERVER['REQUEST_URI'] ?? '/admin/index.php';
    }
    redirect(url('admin/totp-verify'));
}

// Admins without 2FA are FORCED to enrol: the code below used to only flash
// a warning once and then grant full admin access unprotected — the comment
// said "forced to enrol" while the code did nothing of the sort. Now the
// guard redirects to the 2FA setup page and refuses every admin surface
// until enrollment completes. (security-2fa.php is a user page outside the
// admin guard, so there is no redirect loop; enrollment flips
// two_factor_enabled/totp_enabled on the row above.)
if (!$adminHas2FA) {
    if (empty($_SESSION['admin_post_2fa_url'])) {
        $_SESSION['admin_post_2fa_url'] = $_SERVER['REQUEST_URI'] ?? url('admin/index.php');
    }
    set_flash('warning', 'Two-factor authentication is required for admin accounts. Set it up below to continue.');
    redirect(url('security-2fa'));
}
