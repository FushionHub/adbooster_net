<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
$pageTitle = 'AI Settings — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/ai_engine.php';
require_once __DIR__ . '/modules/step_up.php';
require_once __DIR__ . '/modules/audit_log.php';

$userId = current_user_id();
$message = '';
$providerStatus = AIEngine::getProviderStatus();
$currentProvider = AIEngine::getUserProvider($userId, 'text');

// AI Autopilot guardrails (master prompt §5) — ai_autopilot_configs row.
$autopilot = null;
try {
    $autopilot = db()->fetchOne('SELECT * FROM ai_autopilot_configs WHERE user_id = ?', [$userId]) ?: null;
} catch (\Throwable $e) { /* pre-migration deploy: section renders empty */ }

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!csrf_verify()) {
        $message = '<div class="alert alert-danger">Invalid security token.</div>';
    } else {
        $action = $_POST['action'];

        if ($action === 'set_provider') {
            $provider = trim($_POST['provider'] ?? '');
            if (isset(AIEngine::getProviderStatus()[$provider])) {
                AIEngine::setUserProvider($userId, $provider);
                $currentProvider = $provider;
                $message = '<div class="alert alert-success">Default AI provider updated to ' . ucfirst(e($provider)) . '.</div>';
            }
        } elseif ($action === 'save_autopilot') {
            $num = static function (string $k): ?float {
                $v = trim((string)($_POST[$k] ?? ''));
                return $v === '' ? null : max(0.0, (float)$v);
            };
            $cfg = [
                'is_enabled'                => isset($_POST['is_enabled']) ? 1 : 0,
                'max_daily_budget_usd'      => $num('max_daily_budget_usd'),
                'target_cpa_usd'            => $num('target_cpa_usd'),
                'target_roas'               => $num('target_roas'),
                'min_spend_before_kill_usd' => $num('min_spend_before_kill_usd'),
                'max_scale_step_pct'        => $num('max_scale_step_pct') ?? 25.0,
                'auto_boost_organic'        => isset($_POST['auto_boost_organic']) ? 1 : 0,
                'auto_boost_budget_usd'     => $num('auto_boost_budget_usd'),
                'auto_post_enabled'         => isset($_POST['auto_post_enabled']) ? 1 : 0,
            ];
            // Raising a spend cap needs a fresh second factor (§8 step-up).
            foreach (['max_daily_budget_usd', 'max_scale_step_pct', 'auto_boost_budget_usd'] as $capKey) {
                $old = isset($autopilot[$capKey]) && $autopilot[$capKey] !== null ? (float)$autopilot[$capKey] : null;
                if ($old !== null && $cfg[$capKey] !== null && (float)$cfg[$capKey] > $old) {
                    require_step_up('autopilot_caps');
                }
            }
            $cfg['max_scale_step_pct'] = min(100.0, $cfg['max_scale_step_pct']);
            if ($autopilot) {
                db()->update('ai_autopilot_configs', $cfg, 'user_id = ?', [$userId]);
            } else {
                db()->insert('ai_autopilot_configs', ['user_id' => $userId] + $cfg);
            }
            audit_write('user', (int)$userId, (int)$userId, 'autopilot_config_saved', 'user', (int)$userId, $cfg);
            $message = '<div class="alert alert-success">Autopilot guardrails saved. The media-buyer daemon applies them on its next run; gateway changes are queued and only take effect on Zernio confirmation.</div>';
        } elseif ($action === 'save_keys' && is_admin()) {
            $keys = ['groq_api_key', 'gemini_api_key', 'nvidia_api_key'];
            foreach ($keys as $key) {
                $val = trim($_POST[$key] ?? '');
                if ($val !== '') {
                    db()->query("UPDATE site_settings SET setting_value = ? WHERE setting_key = ?", [$val, $key]);
                }
            }
            $message = '<div class="alert alert-success">API keys saved.</div>';
            $providerStatus = AIEngine::getProviderStatus();
        }
    }
}

require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">

        <?= $message ?>

        <div class="page-header" style="margin-bottom:28px">
            <div>
                <h1 class="page-title">AI Provider Settings</h1>
                <p class="page-subtitle">Choose which AI powers your content generation. Configure API keys and set your default provider.</p>
            </div>
            <div>
                <a href="<?= url('post-creator') ?>" class="btn-outline-dark btn-sm">
                    <i class="ph ph-note-pencil"></i> Post Creator
                </a>
            </div>
        </div>

        <!-- Provider Status Cards -->
        <div class="row g-4" style="margin-bottom:32px">
            <?php foreach ($providerStatus as $provider => $info): ?>
                <div class="col-md-4">
                    <div class="card-dark" style="height:100%;padding:20px;<?= $currentProvider === $provider ? 'border-color:var(--accent);border-width:2px' : '' ?>">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px">
                            <h5 style="font-weight:700;color:var(--fg);margin:0;text-transform:capitalize"><?= e($provider) ?></h5>
                            <?php if ($info['configured']): ?>
                                <span class="badge-active">Active</span>
                            <?php else: ?>
                                <span class="badge-inactive">No Key</span>
                            <?php endif; ?>
                        </div>
                        <div style="margin-bottom:12px">
                            <?php if ($info['text_models']): ?>
                                <small style="font-size:12px;color:var(--fg3);display:block">Text: <?= e($info['text_models']) ?></small>
                            <?php endif; ?>
                            <?php if ($info['image_models']): ?>
                                <small style="font-size:12px;color:var(--fg3);display:block">Image: <?= e($info['image_models']) ?></small>
                            <?php endif; ?>
                            <?php if ($info['video_models']): ?>
                                <small style="font-size:12px;color:var(--fg3);display:block">Video: <?= e($info['video_models']) ?></small>
                            <?php endif; ?>
                        </div>
                        <?php if ($info['configured']): ?>
                            <form method="POST">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_provider">
                                <input type="hidden" name="provider" value="<?= e($provider) ?>">
                                <button type="submit" class="<?= $currentProvider === $provider ? 'btn-accent' : 'btn-outline-dark' ?> btn-sm" style="width:100%">
                                    <?= $currentProvider === $provider ? 'Selected' : 'Set as Default' ?>
                                </button>
                            </form>
                        <?php else: ?>
                            <p style="font-size:11px;color:var(--fg3);margin:0">Add your API key below to enable.</p>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- API Key Configuration (admin only) -->
        <?php if (is_admin()): ?>
        <div class="card-dark" style="padding:24px">
            <h5 style="font-weight:700;margin-bottom:16px;color:var(--fg)">API Keys (Admin)</h5>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_keys">
                <div class="row g-4">
                    <?php foreach (['groq_api_key' => 'Groq API Key', 'gemini_api_key' => 'Gemini API Key (text)', 'nvidia_api_key' => 'NVIDIA NIM API Key (text)'] as $key => $label): ?>
                        <div class="col-md-4">
                            <label class="form-label"><?= $label ?></label>
                            <input type="password" name="<?= $key ?>" class="form-control" placeholder="<?= $key === 'nvidia_api_key' ? 'nvapi-... or leave blank' : 'sk-... or leave blank' ?>">
                        </div>
                    <?php endforeach; ?>
                </div>
                <button type="submit" class="btn-accent btn-sm" style="margin-top:16px">
                    <i class="ph ph-floppy-disk" style="margin-right:4px"></i>Save Keys
                </button>
            </form>
        </div>
        <?php endif; ?>

        <!-- AI Autopilot guardrails (master prompt §5) -->
        <div class="card-dark" style="padding:24px;margin-top:24px">
            <h5 style="font-weight:700;margin-bottom:8px;color:var(--fg)">AI Autopilot</h5>
            <p style="font-size:12px;color:var(--fg3);margin-bottom:16px">
                When enabled, the media-buyer daemon classifies each live campaign every run:
                <strong>KILL</strong> (queued pause) when spend reaches your floor without acceptable CPA/conversions,
                <strong>SCALE</strong> (queued budget increase, capped by your daily budget and wallet) when ROAS/CPA targets are met,
                <strong>REWORK</strong> (notification) when underperforming below the kill floor, otherwise <strong>HOLD</strong>.
                Nothing changes on Zernio until the queue worker confirms it. Thresholds are in USD (gateway reporting currency).
                Raising a cap requires a fresh 2FA step-up.
            </p>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_autopilot">
                <div class="form-check" style="margin-bottom:16px">
                    <input type="checkbox" class="form-check-input" id="ap-enabled" name="is_enabled" value="1" <?= !empty($autopilot['is_enabled']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="ap-enabled">Enable autopilot for my campaigns</label>
                </div>
                <div class="row g-4">
                    <?php
                    $apFields = [
                        'max_daily_budget_usd'      => 'Max daily budget (USD)',
                        'target_cpa_usd'            => 'Target CPA (USD)',
                        'target_roas'               => 'Target ROAS',
                        'min_spend_before_kill_usd' => 'Min spend before kill (USD)',
                        'max_scale_step_pct'        => 'Max scale step (% per run)',
                        'auto_boost_budget_usd'     => 'Auto-boost budget per boost (USD)',
                    ];
                    foreach ($apFields as $key => $label): ?>
                        <div class="col-md-4">
                            <label class="form-label"><?= e($label) ?></label>
                            <input type="number" step="any" min="0" name="<?= e($key) ?>" class="form-control"
                                   value="<?= e((string)($autopilot[$key] ?? '')) ?>" placeholder="Not set">
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="form-check" style="margin-top:14px">
                    <input type="checkbox" class="form-check-input" id="ap-boost" name="auto_boost_organic" value="1" <?= !empty($autopilot['auto_boost_organic']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="ap-boost">Auto-boost my top organic post</label>
                </div>
                <div class="form-check" style="margin-top:8px">
                    <input type="checkbox" class="form-check-input" id="ap-post" name="auto_post_enabled" value="1" <?= !empty($autopilot['auto_post_enabled']) ? 'checked' : '' ?>>
                    <label class="form-check-label" for="ap-post">Auto-post an AI variation of my winning post</label>
                </div>
                <p style="font-size:11px;color:var(--fg3);margin-top:8px">When enabled (with a budget above), each daemon run may queue ONE lifetime boost for your single highest-engagement recent post — only when it sits in the top decile of your sampled posts, only once per post per week, and only in your connected ad account's currency (converted from USD; skipped when the currency is unsupported). Every boost is queued, audited, and only counts on Zernio confirmation. Auto-post, when enabled, schedules at most one AI-generated variation per week (AI credits apply; failures schedule nothing and refund the credit).</p>
                <button type="submit" class="btn-accent btn-sm" style="margin-top:8px">
                    <i class="ph ph-floppy-disk" style="margin-right:4px"></i>Save Autopilot Guardrails
                </button>
            </form>
        </div>

    </div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
