<?php declare(strict_types=1);
require_once __DIR__ . '/../includes/admin_guard.php';
require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/payment_gateways.php';
require_once __DIR__ . '/../modules/ThirdPartyGateway.php';

$gatewayConfigs    = PaymentGateways::all();
$activeGatewayKeys = PaymentGateways::enabled();

$pageTitle = 'Platform Settings & Integrations';

// Handle POST save
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid CSRF security token.');
    } else {
        $settings = $_POST['settings'] ?? [];
        if (is_array($settings)) {
            // SECURITY: gateway and payment credentials are deliberately NOT
            // settable from the browser. They live in config/keys.local.php or
            // environment variables (see config/apikeys.php) — an admin-panel
            // form must never become a way to read or replace live keys.
            $blockedPrefixes = ['bundle_social_', 'zernio_', 'paystack_', 'flutterwave_'];

            foreach ($settings as $key => $val) {
                $key = trim((string)$key);
                $val = trim((string)$val);
                if ($key === '') {
                    continue;
                }
                $blocked = false;
                foreach ($blockedPrefixes as $bp) {
                    if (str_starts_with($key, $bp)) {
                        $blocked = true; // silently ignore — the fields no longer exist in the UI
                        break;
                    }
                }
                if ($blocked) {
                    continue;
                }

                // Check if key exists
                $exists = db()->fetchOne("SELECT setting_key FROM site_settings WHERE setting_key=?", [$key]);
                if ($exists) {
                    db()->update('site_settings', ['setting_value' => $val], 'setting_key=?', [$key]);
                } else {
                    // Determine group
                    $group = 'general';
                    if (str_contains($key, 'groq') || str_contains($key, 'nvidia') || str_contains($key, 'firecrawl')) $group = 'ai';
                    elseif (str_contains($key, 'google')) $group = 'integrations';
                    elseif (str_contains($key, 'social_')) $group = 'social';
                    elseif (str_contains($key, 'referral') || str_contains($key, 'reward')) $group = 'referrals';
                    elseif (str_contains($key, 'policy') || str_contains($key, 'consent')) $group = 'policies';

                    db()->insert('site_settings', [
                        'setting_key' => $key,
                        'setting_value' => $val,
                        'setting_group' => $group
                    ]);
                }
            }

            set_flash('success', 'Platform settings saved.');
        }
    }
    redirect(url('admin/settings'));
}

// Load current settings as associative map
$rawSettings = db()->fetchAll("SELECT * FROM site_settings");
$currentSettings = [];
foreach ($rawSettings as $r) {
    $currentSettings[$r['setting_key']] = $r['setting_value'];
}

function sval(array $arr, string $k, string $def = ''): string {
    return htmlspecialchars($arr[$k] ?? $def);
}

require_once __DIR__ . '/sidebar.php';
?>

<div class="admin-card mb-4">
    <div class="d-flex align-items-center gap-3">
        <div class="card-icon green"><i class="ph-bold ph-gear"></i></div>
        <div>
            <h5 class="text-white fw-bold mb-1">Global Platform Settings</h5>
            <p class="text-muted small mb-0">Configure site identity, AI engine API credentials, payment gateways, OAuth clients, and compliance parameters.</p>
        </div>
    </div>
</div>

<form method="POST">
    <?= csrf_field() ?>

    <div class="row g-4">
        <!-- Site Identity -->
        <div class="col-lg-6">
            <div class="admin-card h-100">
                <h6 class="text-white fw-bold mb-3"><i class="ph-bold ph-globe text-primary"></i> Site Identity & Contact</h6>
                
                <div class="mb-3">
                    <label class="form-label-admin">Platform Brand Name</label>
                    <input type="text" name="settings[site_name]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'site_name', 'Adsbooster.net') ?>" required>
                </div>
                <div class="mb-3">
                    <label class="form-label-admin">Platform Slogan</label>
                    <input type="text" name="settings[site_slogan]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'site_slogan', 'Multi-Network AI Advertising Platform') ?>">
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label-admin">Support Email</label>
                        <input type="email" name="settings[site_email]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'site_email', 'support@adsbooster.net') ?>" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label-admin">Currency Symbol</label>
                        <input type="text" name="settings[currency_symbol]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'currency_symbol', '$') ?>" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label-admin">Contact Phone</label>
                    <input type="text" name="settings[site_phone]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'site_phone', '+1 (555) 123-4567') ?>">
                </div>
                <div>
                    <label class="form-label-admin">Business Physical Address</label>
                    <input type="text" name="settings[site_address]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'site_address', 'New York, NY 10002, United States') ?>">
                </div>
            </div>
        </div>

        <!-- AI Engine & Model Credentials -->
        <div class="col-lg-6">
            <div class="admin-card h-100">
                <h6 class="text-white fw-bold mb-3"><i class="ph-bold ph-cpu text-info"></i> AI & LLM Engine API Keys</h6>
                
                <div class="mb-3">
                    <label class="form-label-admin">Google Gemini API Key</label>
                    <small class="text-muted" style="font-size: 11px;">Powers AI text fallbacks. Get a key at aistudio.google.com/apikey.</small>
                </div>
                <div class="mb-3">
                    <label class="form-label-admin">Default Video Provider</label>
                    <select name="settings[ai_video_provider]" class="form-select-admin w-100">
                        <option value="" <?= sval($currentSettings, 'ai_video_provider') === '' ? 'selected' : '' ?>>Auto (Veo when keyed, else the free Pollinations/Storyboard route)</option>
                        <option value="veo" <?= sval($currentSettings, 'ai_video_provider') === 'veo' ? 'selected' : '' ?>>Google Veo (requires Gemini key)</option>
                        <option value="pollinations" <?= sval($currentSettings, 'ai_video_provider') === 'pollinations' ? 'selected' : '' ?>>Pollinations (FREE, keyless — Flux stills + browser compositor)</option>
                        <option value="storyboard" <?= sval($currentSettings, 'ai_video_provider') === 'storyboard' ? 'selected' : '' ?>>Storyboard Studio only (free, browser-rendered)</option>
                    </select>
                    <small class="text-muted" style="font-size: 11px;">Cloud renders automatically fall back to the free Pollinations/Storyboard route if the provider rejects a request.</small>
                </div>
                <div class="mb-3">
                    <label class="form-label-admin">Groq Fast LLM API Key</label>
                    <input type="password" name="settings[groq_api_key]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'groq_api_key') ?>" placeholder="gsk_...">
                </div>
                <div class="mb-3">
                    <label class="form-label-admin">NVIDIA NIM API Key (extended LLM fallback)</label>
                    <input type="password" name="settings[nvidia_api_key]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'nvidia_api_key') ?>" placeholder="nvapi-...">
                </div>
                <div>
                    <label class="form-label-admin">Firecrawl Scraping API Key</label>
                    <input type="password" name="settings[firecrawl_api_key]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'firecrawl_api_key') ?>" placeholder="fc-...">
                </div>
            </div>
        </div>

        <!-- Payment Gateways (READ-ONLY: keys live server-side, never in the browser) -->
        <div class="col-lg-6">
            <div class="admin-card h-100">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h6 class="text-white fw-bold mb-0"><i class="ph-bold ph-credit-card text-warning"></i> Payment Gateways</h6>
                    <span class="badge-status <?= empty($activeGatewayKeys) ? 'failed' : 'active' ?>">
                        <?= empty($activeGatewayKeys) ? 'All offline' : count($activeGatewayKeys) . ' active' ?>
                    </span>
                </div>
                <p class="text-muted mb-3" style="font-size:.8rem;line-height:1.6;">
                    Payment credentials are configured server-side only (config/keys.local.php or
                    environment variables) and are intentionally not editable from the browser —
                    the admin panel must never be a way to read or replace live payment keys.
                    Rotate keys by updating the server file and redeploying.
                </p>
                <div style="border:1px solid var(--admin-border);border-radius:10px;overflow:hidden;">
                    <?php foreach ($gatewayConfigs as $gwKey => $gw): ?>
                        <?php $gwOn = !empty($gw['configured']); ?>
                        <div style="display:flex;align-items:center;justify-content:space-between;gap:10px;padding:11px 14px;border-bottom:1px solid var(--admin-border);background:rgba(255,255,255,0.015);">
                            <span style="color:#e5e7eb;font-size:.85rem;">
                                <i class="ph <?= htmlspecialchars($gw['icon']) ?> me-2" style="color:var(--admin-accent);"></i>
                                <?= htmlspecialchars($gw['label']) ?>
                            </span>
                            <span class="badge-status <?= $gwOn ? 'active' : 'draft' ?>"><?= $gwOn ? 'Active' : 'Not configured' ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- OAuth, Social & Policy Thresholds -->
        <div class="col-lg-6">
            <div class="admin-card h-100">
                <h6 class="text-white fw-bold mb-3"><i class="ph-bold ph-shield-check text-success"></i> OAuth & Compliance Policies</h6>
                
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label-admin">Google OAuth Client ID</label>
                        <input type="text" name="settings[google_client_id]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'google_client_id') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label-admin">Google Client Secret</label>
                        <input type="password" name="settings[google_client_secret]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'google_client_secret') ?>">
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label-admin">Policy Compliance Min %</label>
                        <input type="number" name="settings[policy_compliance_threshold]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'policy_compliance_threshold', '70') ?>" min="1" max="100">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label-admin">Cookie Consent Default</label>
                        <select name="settings[consent_mode_default]" class="form-select-admin w-100">
                            <option value="denied" <?= ($currentSettings['consent_mode_default'] ?? '') === 'denied' ? 'selected' : '' ?>>Denied (GDPR Strict)</option>
                            <option value="granted" <?= ($currentSettings['consent_mode_default'] ?? '') === 'granted' ? 'selected' : '' ?>>Granted</option>
                        </select>
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col-md-6">
                        <label class="form-label-admin">Referral Reward ($)</label>
                        <input type="number" step="0.01" name="settings[referral_reward_amount]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'referral_reward_amount', '50') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label-admin">Refill Reward Credits</label>
                        <input type="number" name="settings[auto_refill_reward_credits]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'auto_refill_reward_credits', '10') ?>">
                    </div>
                </div>
            </div>
        </div>

        <!-- Third-Party Gateways (READ-ONLY health: credentials live server-side) -->
        <div class="col-12">
            <div class="admin-card">
                <div class="d-flex align-items-center justify-content-between mb-3">
                    <h6 class="text-white fw-bold mb-0">
                        <i class="ph-bold ph-plugs-connected text-accent me-1"></i> Third-Party Unified API Gateways
                    </h6>
                    <span class="badge bg-success bg-opacity-25 text-success font-size-11 px-2 py-1">Dual Gateway Architecture Active</span>
                </div>
                <p class="text-muted small mb-4">
                    100% of external platform traffic routes through these two gateways. Direct social
                    network API credentials (Meta Graph, TikTok, Google Ads, Snapchat) have been eliminated.
                    Gateway keys are provisioned server-side (config/keys.local.php or environment variables)
                    and cannot be edited from the browser.
                </p>
                <div class="row g-4">
                    <?php
                    // Read-only health from the gateway itself — no key material is
                    // ever rendered here (only a masked preview and the mode).
                    $gatewayHealth = class_exists('ThirdPartyGateway') ? ThirdPartyGateway::connectionHealth() : [];
                    $gwMeta = [
                        'bundle_social' => ['icon' => 'ph-share-network',   'name' => 'Bundle.social', 'role' => 'Organic publishing, scheduled queue, comment moderation, calendar'],
                        'zernio'        => ['icon' => 'ph-megaphone',       'name' => 'Zernio',        'role' => 'Paid ad launches, live metrics, pause/resume, anti-burn sync'],
                    ];
                    ?>
                    <?php foreach ($gwMeta as $provKey => $meta): ?>
                        <?php $h = $gatewayHealth[$provKey] ?? ['mode' => 'sandbox', 'key_masked' => '(not configured)']; ?>
                        <?php $isLive = ($h['mode'] ?? '') === 'live'; ?>
                        <div class="col-lg-6">
                            <div class="p-3 rounded-3" style="background: rgba(255,255,255,0.02); border: 1px solid rgba(255,255,255,0.08);">
                                <div class="d-flex align-items-center justify-content-between mb-2">
                                    <div class="d-flex align-items-center gap-2">
                                        <i class="ph-bold <?= $meta['icon'] ?> <?= $isLive ? 'text-info' : 'text-muted' ?> fs-5"></i>
                                        <span class="text-white fw-bold"><?= htmlspecialchars($meta['name']) ?></span>
                                    </div>
                                    <span class="badge-status <?= $isLive ? 'active' : 'draft' ?>"><?= $isLive ? 'Live' : 'Sandbox' ?></span>
                                </div>
                                <p class="text-muted font-size-12 mb-2"><?= htmlspecialchars($meta['role']) ?>.</p>
                                <div style="font-family:'IBM Plex Mono',monospace;font-size:11px;color:var(--admin-muted,#8ea0bd);">
                                    Key: <?= htmlspecialchars($h['key_masked'] ?? '(not configured)') ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <!-- Site Access & Maintenance -->
        <div class="col-12">
            <div class="admin-card">
                <h6 class="text-white fw-bold mb-3"><i class="ph-bold ph-power text-danger"></i> Site Access & Maintenance</h6>
                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label-admin">Maintenance Mode</label>
                        <select name="settings[maintenance_mode]" class="form-select-admin w-100">
                            <option value="0" <?= sval($currentSettings, 'maintenance_mode', '0') === '0' ? 'selected' : '' ?>>Off — site fully public</option>
                            <option value="1" <?= sval($currentSettings, 'maintenance_mode') === '1' ? 'selected' : '' ?>>On — public sees a maintenance page (admins still have access)</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-admin">Open Registration</label>
                        <select name="settings[registration_open]" class="form-select-admin w-100">
                            <option value="1" <?= sval($currentSettings, 'registration_open', '1') === '1' ? 'selected' : '' ?>>Open — anyone can create an account</option>
                            <option value="0" <?= sval($currentSettings, 'registration_open') === '0' ? 'selected' : '' ?>>Closed — registration page shows a waiting notice</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label-admin">New User AI Credit Grant</label>
                        <input type="number" name="settings[signup_ai_credits]" class="form-control-admin w-100" value="<?= sval($currentSettings, 'signup_ai_credits', '100') ?>" min="0">
                        <small class="text-muted" style="font-size: 11px;">AI credits granted automatically when a new user registers.</small>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="mt-4 text-end">
        <button type="submit" class="btn-admin btn-admin-green px-4 py-2" style="font-size: 0.95rem;">
            <i class="ph-bold ph-floppy-disk"></i> Save All Platform Settings
        </button>
    </div>
</form>

<?php require_once __DIR__ . '/footer.php'; ?>
