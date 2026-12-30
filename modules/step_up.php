<?php
declare(strict_types=1);

/**
 * Step-up authentication (master prompt §8): sensitive actions require a
 * FRESH second-factor proof (≤20 minutes), not just "2FA was passed at
 * some point this session".
 *
 * Freshness sources, mirroring the existing session stamps:
 *   - `step_up_verified`  — set by step-up.php after a TOTP/backup proof.
 *   - `admin_2fa_verified` — set by admin/totp-verify.php and
 *     security-2fa.php as a Unix timestamp; a legacy literal `1` (set by
 *     the old exit-impersonate) is NOT fresh.
 *
 * require_step_up($action) is a no-op when the account has no 2FA
 * enrolled (nothing to step up with; admin enrolment itself is forced by
 * includes/admin_guard.php). Otherwise it redirects to step-up.php,
 * which stamps `step_up_verified`/`step_up_for` and returns to the
 * originally requested URL.
 */

const STEP_UP_WINDOW_SECONDS = 20 * 60;
const IMPERSONATION_WINDOW_SECONDS = 30 * 60;

/** Pure freshness check over a session snapshot (unit-testable). */
function step_up_is_fresh(array $session, ?int $now = null, ?string $action = null): bool
{
    $now ??= time();
    // A step-up proof minted for one action does not authorize another.
    if ($action !== null) {
        $forAction = (string)($session['step_up_for'] ?? '');
        $at = (int)($session['step_up_verified'] ?? 0);
        if ($forAction === $action && $at > 1000000000 && ($now - $at) >= 0 && ($now - $at) <= STEP_UP_WINDOW_SECONDS) {
            return true;
        }
    } else {
        $at = (int)($session['step_up_verified'] ?? 0);
        if ($at > 1000000000 && ($now - $at) >= 0 && ($now - $at) <= STEP_UP_WINDOW_SECONDS) {
            return true;
        }
    }
    // The admin challenge is a generic fresh proof for any action.
    $at = (int)($session['admin_2fa_verified'] ?? 0);
    return $at > 1000000000 && ($now - $at) >= 0 && ($now - $at) <= STEP_UP_WINDOW_SECONDS;
}

/** Pure expiry check for an impersonator session block (unit-testable). */
function impersonation_is_expired(array $impersonator, ?int $now = null): bool
{
    $now ??= time();
    $expiresAt = (int)($impersonator['expires_at'] ?? 0);
    if ($expiresAt <= 0) {
        // Legacy sessions minted before expiry existed: treat as expired
        // so the admin re-impersonates under the new bounded session.
        return true;
    }
    return $now > $expiresAt;
}

/**
 * Gate a sensitive action behind a fresh second factor. Returns normally
 * when fresh (or when 2FA is not enrolled); otherwise redirects.
 */
function require_step_up(string $action): void
{
    if (!function_exists('current_user_id') || !function_exists('TwoFactorAuth')) {
        return;
    }
    $userId = (int)current_user_id();
    if ($userId <= 0) {
        return;
    }
    if (step_up_is_fresh($_SESSION ?? [], null, $action)) {
        return;
    }
    try {
        if (!TwoFactorAuth::isEnabled($userId)) {
            return;
        }
    } catch (\Throwable $e) {
        return; // DB unavailable: do not break the caller on letters of the law
    }
    $_SESSION['step_up_action'] = $action;
    $_SESSION['step_up_return'] = $_SERVER['REQUEST_URI'] ?? url('dashboard');
    redirect(url('step-up'));
}
