<?php declare(strict_types=1);
/**
 * Step-up challenge (master prompt §8): re-prove the second factor within
 * a short freshness window before a sensitive action proceeds. Reached
 * via require_step_up() (modules/step_up.php); on success the session is
 * stamped and the user returns to the originally requested page.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/two_factor.php';
require_once __DIR__ . '/modules/step_up.php';
require_once __DIR__ . '/modules/audit_log.php';

$userId   = (int)current_user_id();
$userData = current_user();
$pageTitle = 'Confirm it is you — ' . get_setting('site_name', 'Adsbooster.net');

$errors = [];

// Already fresh (e.g. just passed the admin challenge): bounce straight back.
$returnTo = (string)($_SESSION['step_up_return'] ?? url('dashboard'));
if (!str_starts_with($returnTo, '/') || str_starts_with($returnTo, '//')) {
    $returnTo = url('dashboard');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && csrf_verify()) {
    if (!check_rate_limit('stepup_' . $userId, 5, 900)) {
        $errors[] = 'Too many attempts. Please wait a few minutes and try again.';
    } else {
        $code = trim((string)($_POST['code'] ?? ''));
        $secret = (string)($userData['two_factor_secret'] ?? '');
        $ok = false;
        if ($code !== '' && $secret !== '' && TwoFactorAuth::verifyCode($secret, $code)) {
            $ok = true;
        } elseif ($code !== '' && TwoFactorAuth::verifyBackupCode($userId, $code)) {
            $ok = true;
        }
        if ($ok) {
            $_SESSION['step_up_verified'] = time();
            $_SESSION['step_up_for'] = (string)($_SESSION['step_up_action'] ?? '');
            audit_write('user', $userId, $userId, 'step_up_verified', 'user', $userId, [
                'action' => (string)($_SESSION['step_up_action'] ?? ''),
            ]);
            unset($_SESSION['step_up_action'], $_SESSION['step_up_return']);
            header('Location: ' . $returnTo);
            exit;
        }
        $errors[] = 'That code did not match. Enter the current 6-digit authenticator code or a backup code.';
    }
}

require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:28px">
        <div>
            <h1 class="page-title">Confirm it is you</h1>
            <p class="page-subtitle">This action needs a fresh second-factor check. Enter your current authenticator code or one backup code.</p>
        </div>
    </div>

    <?php if ($errors): ?>
        <div class="alert alert-danger"><?= e(implode(' ', $errors)) ?></div>
    <?php endif; ?>

    <form method="post" autocomplete="off">
        <?= csrf_field() ?>
        <div class="form-group">
            <label for="stepup-code">Authenticator / backup code</label>
            <input type="text" id="stepup-code" name="code" class="form-control" required autofocus
                   placeholder="123456" style="max-width:320px">
        </div>
        <button type="submit" class="btn btn-primary">Verify and continue</button>
    </form>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
