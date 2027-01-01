<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';
require_once __DIR__ . '/modules/notification_service.php';

$userId = current_user_id();
$tab = $_GET['tab'] ?? 'all'; // 'all', 'organic', 'ads'

// Start organic connect ON CLICK (server dispatch → OAuth redirect).
// Connect requests are dispatched here so clicking a platform card always
// starts the real gateway flow — no live gateway calls at render time.
if (isset($_GET['action']) && $_GET['action'] === 'connect_organic') {
    $platform = strtolower(trim((string)($_GET['platform'] ?? '')));
    $authUrl  = ThirdPartyGateway::getOrganicConnectUrl($userId, $platform, 'social-connect.php');
    if ($authUrl === '') {
        // The gateway explains WHY it refused (invalid key / paused account /
        // DNS failure / timeout). Show that verbatim — a generic "try again"
        // would send the user chasing the wrong problem.
        $reason = trim((string)(ThirdPartyGateway::lastConnectFailure() ?? ''));
        if ($reason === '') {
            $reason = 'the gateway returned no diagnostic. Check the gateway settings and try again.';
        }
        set_flash('error', 'The organic connection could not start — ' . $reason);
        redirect(url('social-connect'));
    }
    header('Location: ' . $authUrl);
    exit;
}

// Start Zernio ad-account connect ON CLICK (server dispatch → OAuth redirect).
if (isset($_GET['action']) && $_GET['action'] === 'connect_zernio') {
    $network = strtolower(trim((string)($_GET['platform'] ?? '')));
    $authUrl = ThirdPartyGateway::getZernioAdConnectUrl($userId, $network, 'social-connect.php');
    if ($authUrl === '') {
        $reason = trim((string)(ThirdPartyGateway::lastConnectFailure() ?? ''));
        if ($reason === '') {
            $reason = 'the gateway returned no diagnostic. Check the gateway settings and try again.';
        }
        set_flash('error', 'The ad-account connection could not start — ' . $reason);
        redirect(url('social-connect'));
    }
    header('Location: ' . $authUrl);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'connect_zernio_business') {
    $authUrl = ThirdPartyGateway::getZernioGoogleBusinessConnectUrl($userId, 'social-connect.php');
    if ($authUrl === '') {
        $reason = trim((string)(ThirdPartyGateway::lastConnectFailure() ?? ''));
        set_flash('error', 'The Google Business Profile connection could not start — '
            . ($reason !== '' ? $reason : 'check the Zernio gateway settings and try again.'));
        redirect(url('social-connect'));
    }
    header('Location: ' . $authUrl);
    exit;
}

// Handle organic OAuth callback (organic journey — signed, single-use state)
if (isset($_GET['action']) && $_GET['action'] === 'social_connected') {
    // Provider landed back with ?error= (cancelled / refused authorization):
    // report it plainly instead of the misleading "invalid auth state".
    $cbError = trim((string)($_GET['error'] ?? ''));
    if ($cbError !== '') {
        set_flash('error', 'The social connection was not completed: ' . $cbError . '. Please start the connect flow again.');
        redirect(url('social-connect'));
    }
    // Journey-bound state: organic connects are issued with the
    // 'zernio_organic' label, so an ad-account state can never be replayed
    // here (and vice versa).
    $validatedPlatform = ThirdPartyGateway::validateGatewayState($_GET['state'] ?? null, 'zernio_organic', $userId);
    if ($validatedPlatform === null) {
        set_flash('error', 'The organic connection could not be verified (invalid, expired or already-used auth state). Please start the connect flow again.');
        redirect(url('social-connect'));
    }
    $platform = $validatedPlatform;

    // Verify the connection is REAL before recording it: Zernio's account
    // list must actually hold a connected account of this network (checked
    // server-side via GET /v2/accounts). Callback query params are never
    // trusted — earlier code fabricated ids like 'bndl_facebook_…' and
    // marked accounts connected that did not exist, which made every later
    // publish fail with "No social accounts selected".
    $verified = ThirdPartyGateway::verifyOrganicAccount($platform, $userId);
    if (empty($verified['success'])) {
        set_flash('error', 'The ' . ucfirst((string)$platform) . ' connection could not be verified with Zernio (' . ($verified['error'] ?? 'no connected account found') . '). Complete the authorization on the provider site and try again.');
        redirect(url('social-connect'));
    }
    $extId  = (string)$verified['account']['id'];
    $name   = (string)($verified['account']['name'] ?: ucfirst((string)$platform) . ' Profile');
    $avatar = (string)($verified['account']['avatar'] ?? '');

    try {
        db()->query(
            "INSERT INTO connected_accounts (user_id, gateway_provider, account_type, platform_name, external_account_id, display_name, avatar_url, status)
             VALUES (?, 'zernio', 'organic_profile', ?, ?, ?, ?, 'connected')
             ON DUPLICATE KEY UPDATE external_account_id = VALUES(external_account_id), display_name = VALUES(display_name), avatar_url = VALUES(avatar_url), status = 'connected'",
            [$userId, $platform, $extId, $name, $avatar]
        );
        try {
            NotificationService::create(
                $userId,
                'social_connected',
                'Organic Profile Connected',
                "{$name} was successfully linked via Zernio.",
                '/social-connect.php'
            );
        } catch (\Throwable $e) {}
        try {
            require_once __DIR__ . '/modules/notifier.php';
            Notifier::user($userId, 'account_connected', [
                'platform'     => ucfirst((string)$platform),
                'account_name' => $name,
                'account_type' => 'Organic profile (Zernio)',
                'connected_at' => date('c'),
                'link'         => BASE_URL . '/post-creator',
            ]);
        } catch (\Throwable $e) {
            error_log('Account-connected email failed: ' . $e->getMessage());
        }
        set_flash('success', "Organic social profile ({$name}) connected successfully via Zernio!");
    } catch (\Throwable $e) {
        error_log('social-connect organic link failed: ' . $e->getMessage());
        set_flash('error', 'Could not link account. Please try again from Channel Connections.');
    }
    redirect(url('social-connect'));
}

// Handle Zernio Ad Account callback (paid-ads journey — signed, single-use state)
if (isset($_GET['action']) && $_GET['action'] === 'zernio_connected') {
    // Provider landed back with ?error= (cancelled / refused authorization).
    $cbError = trim((string)($_GET['error'] ?? ''));
    if ($cbError !== '') {
        set_flash('error', 'The ad-account connection was not completed: ' . $cbError . '. Please start the connect flow again.');
        redirect(url('social-connect'));
    }
    $validatedNetwork = ThirdPartyGateway::validateGatewayState($_GET['state'] ?? null, 'zernio', $userId);
    if ($validatedNetwork === null) {
        set_flash('error', 'Zernio connection could not be verified (invalid, expired or already-used auth state). Please start the ad-account connect flow again.');
        redirect(url('social-connect'));
    }
    $network = $validatedNetwork;

    // Verify the connection is REAL: GET /v2/accounts must hold a
    // connection on this platform, and its REAL id is stored
    // (earlier code invented ids like 'act_google_…' which made every
    // ad-account lookup and campaign launch fail).
    $isGoogleBusiness = $network === 'google_business';
    $segment = ThirdPartyGateway::zernioPlatformSegment($network) ?: $network;
    // Ad connections may surface either the plain network name or the
    // Zernio '*ads' connection platform on GET /v2/accounts — accept both
    // so every network's callback matches its own account.
    $adsSegment = ThirdPartyGateway::zernioAdsConnectionPlatform($network) ?: $network;
    $match = null;
    foreach (ThirdPartyGateway::zernioListAccountsForUser($userId) as $za) {
        if (in_array(($za['platform'] ?? ''), [$segment, $adsSegment], true) && !empty($za['id'])) {
            $match = $za;
            break;
        }
    }
    if ($match === null) {
        set_flash('error', 'The ' . ucfirst((string)$network) . ' ad-account connection could not be verified with Zernio (no connected account found on the gateway). Complete the authorization on the provider site and try again.');
        redirect(url('social-connect'));
    }
    $extId = (string)$match['id'];
    $name  = (string)($match['name'] ?: (ucfirst((string)$network) . ' Ad Account'));

    try {
        db()->query(
            "INSERT INTO connected_accounts (user_id, gateway_provider, account_type, platform_name, external_account_id, display_name, status)
             VALUES (?, 'zernio', ?, ?, ?, ?, 'connected')
             ON DUPLICATE KEY UPDATE account_type = VALUES(account_type), external_account_id = VALUES(external_account_id), display_name = VALUES(display_name), status = 'connected'",
            [$userId, $isGoogleBusiness ? 'organic_profile' : 'ad_account', $network, $extId, $name]
        );
        try {
            NotificationService::create(
                $userId,
                'social_connected',
                'Ad Manager Connected',
                "{$name} was successfully linked via Zernio.",
                '/social-connect.php'
            );
        } catch (\Throwable $e) {}
        try {
            require_once __DIR__ . '/modules/notifier.php';
            Notifier::user($userId, 'account_connected', [
                'platform'     => $isGoogleBusiness ? 'Google Business Profile' : ucfirst((string)$network) . ' Ads',
                'account_name' => $name,
                'account_type' => $isGoogleBusiness ? 'Business profile (Zernio)' : 'Ad account (Zernio)',
                'connected_at' => date('c'),
                'link'         => BASE_URL . ($isGoogleBusiness ? '/google-business' : '/create-ad'),
            ]);
        } catch (\Throwable $e) {
            error_log('Ad-account-connected email failed: ' . $e->getMessage());
        }
        set_flash('success', $isGoogleBusiness
            ? "Google Business Profile ({$name}) connected successfully via Zernio!"
            : "Ad Manager account ({$name}) connected successfully via Zernio!");
    } catch (\Throwable $e) {
        error_log('social-connect ad-account link failed: ' . $e->getMessage());
        set_flash('error', 'Could not link ad account. Please try again from Ad Accounts.');
    }
    redirect(url('social-connect'));
}

// Handle Disconnect POST Actions. (The old 'manual_connect_organic' /
// 'manual_connect_ad' paths are deleted on purpose: they wrote connected rows
// with INVENTED gateway ids and zero verification — the exact legacy bug that
// made every later publish fail with "No social accounts selected". The only
// way to link an account is the verified gateway journey above.)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token.');
    } else {
        $action = $_POST['action'];

        if ($action === 'disconnect') {
            $accId = (int)($_POST['account_id'] ?? 0);
            if ($accId > 0) {
                db()->delete('connected_accounts', 'user_id = ? AND id = ?', [$userId, $accId]);
                set_flash('success', 'Account unlinked successfully.');
            }
        }

        if ($action === 'create_wa_template') {
            require_once __DIR__ . '/modules/AsyncQueue.php';
            $accountId = trim((string)($_POST['wa_account_id'] ?? ''));
            $owned = $accountId !== '' ? db()->fetchOne(
                "SELECT id FROM connected_accounts WHERE user_id = ? AND external_account_id = ? AND status = 'connected' LIMIT 1",
                [$userId, $accountId]
            ) : null;
            if (!$owned) {
                set_flash('error', 'Select one of your connected WhatsApp channel accounts.');
            } else {
                $jobId = AsyncQueue::push($userId, 'zernio_wa_template', [
                    'account_id' => $accountId,
                    'spec' => [
                        'name' => trim((string)($_POST['template_name'] ?? '')),
                        'category' => trim((string)($_POST['template_category'] ?? 'UTILITY')),
                        'language' => trim((string)($_POST['template_language'] ?? 'en_US')) ?: 'en_US',
                        'body_text' => trim((string)($_POST['template_body'] ?? '')),
                    ],
                ], null, 'wa-template:' . $accountId . ':' . preg_replace('/[^a-z0-9_]/', '_', strtolower(trim((string)($_POST['template_name'] ?? '')))));
                set_flash($jobId > 0 ? 'success' : 'error', $jobId > 0
                    ? 'WhatsApp template creation queued (job #' . $jobId . ') — the worker creates it on your channel and reports the gateway answer.'
                    : 'Could not queue the template creation. Nothing was sent.');
                if (function_exists('audit_write')) {
                    require_once __DIR__ . '/modules/audit_log.php';
                    audit_write('user', $userId, $userId, 'wa_template_queued', 'whatsapp_account', $accountId, ['job_id' => $jobId]);
                }
            }
        }
    }
    redirect(url('social-connect'));
}

// Fetch user's connected accounts
$allConnected = db()->fetchAll("SELECT * FROM connected_accounts WHERE user_id = ? ORDER BY created_at DESC", [$userId]);
// Zernio is the sole gateway now: organic profiles, ad accounts and Google
// Business profiles share gateway_provider='zernio' and are told apart by
// account_type + platform_name.
$organicAccounts = array_filter($allConnected, fn($a) => ($a['gateway_provider'] ?? '') === 'zernio'
    && ($a['account_type'] ?? '') === 'organic_profile'
    && !in_array($a['platform_name'] ?? '', ['google_business', 'googlebusiness'], true));
$adAccounts      = array_filter($allConnected, fn($a) => ($a['gateway_provider'] ?? '') === 'zernio' && ($a['account_type'] ?? '') === 'ad_account');
$businessAccounts = array_filter($allConnected, fn($a) => ($a['gateway_provider'] ?? '') === 'zernio'
    && ($a['account_type'] ?? '') === 'organic_profile'
    && in_array($a['platform_name'] ?? '', ['google_business', 'googlebusiness'], true));

// Only status='connected' counts as linked (audit H): expired/restricted
// rows render as "Reconnect needed", never as Connected.
$connectedOrganicPlatforms = array_column(array_filter($organicAccounts, fn($a) => ($a['status'] ?? '') === 'connected'), 'platform_name');
$connectedAdPlatforms      = array_column(array_filter($adAccounts, fn($a) => ($a['status'] ?? '') === 'connected'), 'platform_name');
$unhealthyByPlatform = [];
foreach ($allConnected as $uaRow) {
    if (in_array($uaRow['status'] ?? '', ['expired', 'error'], true)) {
        $unhealthyByPlatform[strtolower((string)($uaRow['platform_name'] ?? ''))] = $uaRow;
    }
}

$organicList = [
    'facebook'  => ['label' => 'Facebook',       'icon' => 'ph-facebook-logo', 'color' => '#1877F2', 'desc' => 'Pages, groups, and auto-feed scheduling'],
    'instagram' => ['label' => 'Instagram',      'icon' => 'ph-instagram-logo','color' => '#E4405F', 'desc' => 'Feed posts, carousels, and 9:16 reels'],
    'tiktok'    => ['label' => 'TikTok',         'icon' => 'ph-tiktok-logo',   'color' => '#00f2fe', 'desc' => 'Short-form video clips & sounds'],
    'twitter'   => ['label' => 'Twitter / X',    'icon' => 'ph-x-logo',        'color' => '#f8fafc', 'desc' => 'Instant updates, threads, and viral hooks'],
    'linkedin'  => ['label' => 'LinkedIn',       'icon' => 'ph-linkedin-logo', 'color' => '#0A66C2', 'desc' => 'Professional thought leadership & articles'],
    'pinterest' => ['label' => 'Pinterest',      'icon' => 'ph-pinterest-logo','color' => '#E60023', 'desc' => 'Product pins, lifestyle boards & traffic'],
    'youtube'   => ['label' => 'YouTube Shorts', 'icon' => 'ph-youtube-logo',  'color' => '#FF0000', 'desc' => 'Vertical Shorts automated publishing'],
    'whatsapp'  => ['label' => 'WhatsApp Business', 'icon' => 'ph-whatsapp-logo', 'color' => '#25D366', 'desc' => 'Click-to-WhatsApp ads, inbox and message templates (via Meta connection)'],
];

$whatsappAccounts = array_values(array_filter($allConnected, fn($a) => in_array(strtolower((string)($a['platform_name'] ?? '')), ['whatsapp', 'meta', 'facebook', 'instagram', 'metaads'], true) && ($a['status'] ?? '') === 'connected'));
$waTemplateJobs = [];
try {
    $waTemplateJobs = db()->fetchAll(
        "SELECT id, status, error_log, created_at FROM async_job_queue
          WHERE user_id = ? AND job_type = 'zernio_wa_template' ORDER BY id DESC LIMIT 5",
        [$userId]
    );
} catch (\Throwable $e) {
    $waTemplateJobs = [];
}

// WhatsApp channel viewer (read-only GETs on explicit ?wa_view=<accountId>).
$waViewTemplates = null;
$waViewProfile = null;
$waViewSimulated = false;
$waViewError = '';
$waViewAccountId = trim((string)($_GET['wa_view'] ?? ''));
if ($waViewAccountId !== '') {
    $waOwned = null;
    foreach ($whatsappAccounts as $waRow) {
        if ((string)$waRow['external_account_id'] === $waViewAccountId) {
            $waOwned = $waRow;
            break;
        }
    }
    if ($waOwned === null) {
        $waViewError = 'That WhatsApp channel account is not connected to your account.';
    } else {
        $tplRes = ThirdPartyGateway::listWhatsAppTemplates($waViewAccountId);
        if (!empty($tplRes['data']['simulated'])) {
            $waViewSimulated = true;
        } elseif (!empty($tplRes['success'])) {
            $waViewTemplates = is_array($tplRes['data']['data'] ?? null) ? $tplRes['data']['data'] : (is_array($tplRes['data'] ?? null) ? $tplRes['data'] : []);
        } else {
            $waViewError = mb_substr(ThirdPartyGateway::describeFailure('zernio', is_array($tplRes) ? $tplRes : []), 0, 200);
        }
        $profRes = ThirdPartyGateway::getWhatsAppBusinessProfile($waViewAccountId);
        if (!empty($profRes['success']) && empty($profRes['data']['simulated']) && is_array($profRes['data'] ?? null)) {
            $waViewProfile = $profRes['data'];
        }
    }
}

$adList = [
    'meta'      => ['label' => 'Meta Ads (FB & IG)', 'icon' => 'ph-facebook-logo',  'color' => '#1877F2', 'desc' => 'Advantage+ shopping, dynamic creative feeds, and retargeting'],
    'tiktok'    => ['label' => 'TikTok Ads Manager', 'icon' => 'ph-video-camera',   'color' => '#00f2fe', 'desc' => 'Spark ads, in-feed video ads, and high-converting creator video'],
    'google'    => ['label' => 'Google Ads & PMax',  'icon' => 'ph-google-logo',    'color' => '#4285F4', 'desc' => 'High-intent search, Performance Max, and YouTube video ads'],
    'linkedin'  => ['label' => 'LinkedIn Ads',       'icon' => 'ph-linkedin-logo',  'color' => '#0A66C2', 'desc' => 'B2B lead-gen campaigns, sponsored content, and job ads'],
    'pinterest' => ['label' => 'Pinterest Ads',      'icon' => 'ph-pinterest-logo', 'color' => '#E60023', 'desc' => 'Product pins, shopping spotlights, and affinity targeting'],
    'x'         => ['label' => 'X Ads',              'icon' => 'ph-x-logo',         'color' => '#ffffff', 'desc' => 'Promoted posts, keyword targeting, and conversation campaigns'],
    'reddit'    => ['label' => 'Reddit Ads',         'icon' => 'ph-reddit-logo',    'color' => '#FF4500', 'desc' => 'Subreddit targeting, interest communities, and conversation ads'],
    'openai'    => ['label' => 'OpenAI / ChatGPT Ads', 'icon' => 'ph-robot',        'color' => '#10A37F', 'desc' => 'Ads surfaced inside ChatGPT conversations'],
    'snapchat'  => ['label' => 'Snapchat Ads',       'icon' => 'ph-ghost',          'color' => '#FFFC00', 'desc' => 'Snapchat ad campaigns managed through Zernio'],
    'microsoft_ads' => ['label' => 'Microsoft Ads',  'icon' => 'ph-windows-logo',   'color' => '#00A4EF', 'desc' => 'Microsoft Advertising campaigns managed through Zernio'],
    'amazon'    => ['label' => 'Amazon Ads',         'icon' => 'ph-amazon-logo',    'color' => '#FF9900', 'desc' => 'Sponsored Products, Sponsored Brands, and Sponsored Display'],
    'apple'     => ['label' => 'Apple Ads',          'icon' => 'ph-apple-logo',     'color' => '#A2AAAD', 'desc' => 'App Store search campaigns, ad groups, and keywords'],
    'trade_desk' => ['label' => 'The Trade Desk',    'icon' => 'ph-crosshair',      'color' => '#1B6EF3', 'desc' => 'Programmatic DSP campaigns, ad groups, and base bids'],
];

$pageTitle = 'Connected Accounts & Third-Party Gateways — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <!-- Header -->
    <div class="page-header" style="margin-bottom:28px">
        <div>
            <h1 class="page-title">Channel Connections &amp; Gateways</h1>
            <p class="page-subtitle">Route 100% of social media and advertising activity through unified high-speed third-party gateways.</p>
        </div>
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap">
            <span class="badge-status badge-active" style="font-size:12px;padding:6px 14px">
                <i class="ph ph-share-network"></i> <?= count($organicAccounts) ?> Organic (Zernio)
            </span>
            <span class="badge-status badge-info" style="font-size:12px;padding:6px 14px">
                <i class="ph ph-megaphone"></i> <?= count($adAccounts) ?> Ad Accounts (Zernio)
            </span>
            <?php $gwHealth = ThirdPartyGateway::connectionHealth(); ?>
            <span class="badge-status <?= ($gwHealth['zernio']['mode'] ?? 'sandbox') === 'live' ? 'badge-active' : 'badge-inactive' ?>" title="Gateway key <?= e($gwHealth['zernio']['key_masked'] ?? '') ?>" style="font-size:12px;padding:6px 14px">
                <i class="ph ph-pulse"></i> Zernio gateway (organic + ads): <?= ($gwHealth['zernio']['mode'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox (placeholder key)' ?>
            </span>
        </div>
    </div>

    <!-- Architecture Callout Banner -->
    <div style="background:linear-gradient(135deg, rgba(200,255,0,0.06), rgba(56,189,248,0.06));border:1px solid rgba(255,255,255,0.08);border-radius:16px;padding:20px 24px;margin-bottom:28px">
        <div style="display:flex;align-items:flex-start;gap:16px;flex-wrap:wrap">
            <div style="width:44px;height:44px;border-radius:12px;background:rgba(200,255,0,0.12);display:flex;align-items:center;justify-content:center;color:var(--accent);font-size:22px;flex-shrink:0">
                <i class="ph ph-plugs-connected"></i>
            </div>
            <div style="flex:1;min-width:260px">
                <h5 style="color:#fff;font-size:15px;font-weight:700;margin:0 0 4px">Unified Gateway Architecture</h5>
                <p style="color:var(--fg2);font-size:13px;line-height:1.5;margin:0">
                    Legacy direct social API tokens have been replaced by a single dedicated gateway.
                    <strong style="color:var(--blue)">Zernio API</strong> handles organic post scheduling, video publishing, and calendar sync, and manages multi-network ad launches, budget scaling, and real-time pause/resume.
                </p>
            </div>
        </div>
    </div>

    <!-- WhatsApp Business Channel -->
    <div class="card-dark" style="margin-bottom:32px;padding:24px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;gap:12px">
            <div style="display:flex;align-items:center;gap:12px">
                <div style="width:40px;height:40px;border-radius:10px;background:rgba(37,211,102,0.12);display:flex;align-items:center;justify-content:center;color:#25D366;font-size:20px">
                    <i class="ph ph-whatsapp-logo"></i>
                </div>
                <div>
                    <h4 style="margin:0;font-size:16px;font-weight:700;color:#fff">WhatsApp Business (Zernio channel)</h4>
                    <p style="margin:2px 0 0;font-size:12.5px;color:var(--fg3)">Click-to-WhatsApp attribution (ctwa_clid) flows into conversion tracking automatically. Create outbound message templates here — the worker submits them to your channel.</p>
                </div>
            </div>
        </div>
        <?php if ($whatsappAccounts === []): ?>
            <p style="font-size:13px;color:var(--fg2);margin:0">No WhatsApp/Meta account is connected yet. Connect WhatsApp Business (or Meta) in the organic hub below, then come back to create templates.</p>
        <?php else: ?>
        <form method="POST" action="<?= url('social-connect') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="create_wa_template">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px">
                <div>
                    <label class="form-label" for="wa_account_id">Channel account</label>
                    <select id="wa_account_id" name="wa_account_id" class="form-control" required>
                        <?php foreach ($whatsappAccounts as $wa): ?>
                        <option value="<?= e((string)$wa['external_account_id']) ?>"><?= e((string)($wa['display_name'] ?: $wa['platform_name'])) ?> (<?= e((string)$wa['platform_name']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="template_name">Template name (snake_case)</label>
                    <input type="text" id="template_name" name="template_name" class="form-control" required pattern="[a-z0-9_]+" placeholder="order_update">
                </div>
                <div>
                    <label class="form-label" for="template_category">Category</label>
                    <select id="template_category" name="template_category" class="form-control">
                        <option value="UTILITY">Utility</option>
                        <option value="MARKETING">Marketing</option>
                        <option value="AUTHENTICATION">Authentication</option>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="template_language">Language</label>
                    <input type="text" id="template_language" name="template_language" class="form-control" value="en_US">
                </div>
            </div>
            <div style="margin-top:14px">
                <label class="form-label" for="template_body">Body text (use {{1}} for variables)</label>
                <textarea id="template_body" name="template_body" class="form-control" rows="2" maxlength="1024" required placeholder="Hi {{1}}, your order is on its way."></textarea>
            </div>
            <button type="submit" class="btn-accent btn-sm" style="margin-top:14px"><i class="ph ph-plus"></i> Queue template creation</button>
        </form>
        <?php endif; ?>
        <form method="GET" action="<?= url('social-connect') ?>" style="margin-top:18px;display:flex;gap:8px;flex-wrap:wrap;align-items:end">
            <div>
                <label class="form-label" for="wa_view">View channel templates &amp; profile</label>
                <select id="wa_view" name="wa_view" class="form-control" required>
                    <?php foreach ($whatsappAccounts as $wa): ?>
                    <option value="<?= e((string)$wa['external_account_id']) ?>" <?= $waViewAccountId === (string)$wa['external_account_id'] ? 'selected' : '' ?>><?= e((string)($wa['display_name'] ?: $wa['platform_name'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn-outline-dark btn-sm">View</button>
        </form>
        <?php if ($waViewError !== ''): ?>
            <div class="alert alert-danger" style="margin-top:14px;font-size:13px"><?= e($waViewError) ?></div>
        <?php elseif ($waViewSimulated): ?>
            <div class="alert alert-info" style="margin-top:14px;font-size:13px">Sandbox answer (placeholder Zernio key) — real channel data appears with live credentials.</div>
        <?php elseif ($waViewAccountId !== ''): ?>
            <div style="margin-top:14px;font-size:13px;color:var(--fg2)">
                <?php if (is_array($waViewProfile)): ?>
                <div><strong style="color:var(--fg)">Business profile:</strong> <?= e((string)($waViewProfile['name'] ?? ($waViewProfile['businessName'] ?? '—'))) ?><?= !empty($waViewProfile['about']) ? ' — ' . e(mb_substr((string)$waViewProfile['about'], 0, 160)) : '' ?></div>
                <?php endif; ?>
                <div style="margin-top:8px"><strong style="color:var(--fg)">Templates:</strong> <?= is_array($waViewTemplates) ? count($waViewTemplates) : 0 ?> found</div>
                <?php if (is_array($waViewTemplates) && $waViewTemplates !== []): ?>
                <div style="display:flex;flex-wrap:wrap;gap:6px;margin-top:6px">
                    <?php foreach (array_slice($waViewTemplates, 0, 20) as $tpl): if (!is_array($tpl)) { continue; } ?>
                    <span class="badge-status"><?= e((string)($tpl['name'] ?? 'template')) ?> · <?= e((string)($tpl['status'] ?? ($tpl['category'] ?? ''))) ?></span>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <?php if ($waTemplateJobs !== []): ?>
        <div style="margin-top:16px;font-size:12.5px;color:var(--fg3)">
            Recent template jobs:
            <?php foreach ($waTemplateJobs as $wj): ?>
            <span class="badge-status" style="margin-left:6px">#<?= (int)$wj['id'] ?> <?= e((string)$wj['status']) ?></span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

    <!-- Gateway 1: Zernio Organic Hub -->
    <div class="card-dark" style="margin-bottom:32px;padding:24px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;flex-wrap:wrap;gap:12px">
            <div style="display:flex;align-items:center;gap:12px">
                <div style="width:40px;height:40px;border-radius:10px;background:rgba(56,189,248,0.12);display:flex;align-items:center;justify-content:center;color:var(--blue);font-size:20px">
                    <i class="ph ph-share-network"></i>
                </div>
                <div>
                    <h4 style="margin:0;font-size:16px;font-weight:700;color:#fff">Zernio — Organic Publishing Gateway</h4>
                    <p style="margin:2px 0 0;font-size:12.5px;color:var(--fg3)">Multi-account organic post scheduling, short-form video distribution, and calendar sync.</p>
                </div>
            </div>
            <a href="<?= url('post-creator') ?>" class="btn-accent btn-sm">
                <i class="ph ph-paper-plane-tilt"></i> Open Post Studio
            </a>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px">
            <?php foreach ($organicList as $opKey => $op):
                $isLinked = in_array($opKey, $connectedOrganicPlatforms, true);
                $linkedAccount = null;
                foreach ($organicAccounts as $oa) {
                    if (($oa['platform_name'] ?? '') === $opKey) {
                        $linkedAccount = $oa;
                        break;
                    }
                }
                // Connect happens ON CLICK via the server-dispatch route — the
                // gateway OAuth URL is only resolved when the user initiates it.
                $connectUrl = url('social-connect') . '?action=connect_organic&platform=' . rawurlencode($opKey);
            ?>
                <div style="background:var(--bg);border:1px solid <?= $isLinked ? 'rgba(200,255,0,0.3)' : 'var(--border)' ?>;border-radius:14px;padding:16px;display:flex;flex-direction:column;justify-content:space-between">
                    <div>
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
                            <div style="display:flex;align-items:center;gap:10px">
                                <div style="width:34px;height:34px;border-radius:8px;background:rgba(255,255,255,0.05);display:flex;align-items:center;justify-content:center;color:<?= $op['color'] ?>;font-size:18px">
                                    <i class="ph <?= $op['icon'] ?>"></i>
                                </div>
                                <strong style="color:#fff;font-size:14px"><?= $op['label'] ?></strong>
                            </div>
                            <?php if ($isLinked): ?>
                                <span class="badge-status badge-active" style="font-size:10.5px">Connected</span>
                            <?php elseif (isset($unhealthyByPlatform[strtolower($opKey)])): ?>
                                <span class="badge-status badge-danger" style="font-size:10.5px">Reconnect needed</span>
                            <?php else: ?>
                                <span class="badge-status badge-inactive" style="font-size:10.5px">Unlinked</span>
                            <?php endif; ?>
                        </div>
                        <p style="font-size:12px;color:var(--fg3);margin:0 0 14px;line-height:1.4"><?= $op['desc'] ?></p>
                        <?php if ($linkedAccount): ?>
                            <div style="background:rgba(255,255,255,0.03);padding:8px 10px;border-radius:8px;margin-bottom:12px;font-size:11.5px">
                                <div style="color:var(--fg);font-weight:600"><?= e($linkedAccount['display_name']) ?></div>
                                <div style="color:var(--fg3);font-family:'JetBrains Mono',monospace;font-size:10px"><?= e($linkedAccount['external_account_id']) ?></div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <?php if ($isLinked && $linkedAccount): ?>
                            <form method="POST" onsubmit="return confirm('Disconnect this account from Zernio?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="disconnect">
                                <input type="hidden" name="account_id" value="<?= (int)$linkedAccount['id'] ?>">
                                <button type="submit" class="btn-outline-dark btn-sm w-100" style="color:#f43f5e;border-color:rgba(244,63,94,0.3)">
                                    <i class="ph ph-link-break"></i> Disconnect
                                </button>
                            </form>
                        <?php else: ?>
                            <a href="<?= e($connectUrl) ?>" class="btn-accent btn-sm w-100" style="justify-content:center" onclick="return confirm('You will now be taken to the network sign-in page via Zernio. Sign in and approve there — you will return here automatically and the connection will be verified. Continue?')">
                                <i class="ph ph-plug"></i> Connect via Zernio
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Gateway 2: Zernio Paid Advertising Manager -->
    <div class="card-dark" style="margin-bottom:32px;padding:24px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:20px;flex-wrap:wrap;gap:12px">
            <div style="display:flex;align-items:center;gap:12px">
                <div style="width:40px;height:40px;border-radius:10px;background:rgba(56,189,248,0.12);display:flex;align-items:center;justify-content:center;color:var(--blue);font-size:20px">
                    <i class="ph ph-megaphone"></i>
                </div>
                <div>
                    <h4 style="margin:0;font-size:16px;font-weight:700;color:#fff">Zernio — Paid Advertising Gateway</h4>
                    <p style="margin:2px 0 0;font-size:12.5px;color:var(--fg3)">Multi-network campaign launcher, automated budget scaling, and ROAS telemetry.</p>
                </div>
            </div>
            <a href="<?= url('create-ad') ?>" class="btn-outline-dark btn-sm" style="color:var(--blue);border-color:rgba(56,189,248,0.3)">
                <i class="ph ph-rocket-launch"></i> Launch Campaign
            </a>
        </div>

        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px">
            <?php foreach ($adList as $apKey => $ap):
                $isLinked = in_array($apKey, $connectedAdPlatforms, true);
                $linkedAccount = null;
                foreach ($adAccounts as $aa) {
                    if (($aa['platform_name'] ?? '') === $apKey) {
                        $linkedAccount = $aa;
                        break;
                    }
                }
                // Connect happens ON CLICK via the server-dispatch route — the
                // gateway OAuth URL is only resolved when the user initiates it.
                $connectUrl = url('social-connect') . '?action=connect_zernio&platform=' . rawurlencode($apKey);
            ?>
                <div style="background:var(--bg);border:1px solid <?= $isLinked ? 'rgba(56,189,248,0.35)' : 'var(--border)' ?>;border-radius:14px;padding:16px;display:flex;flex-direction:column;justify-content:space-between">
                    <div>
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:10px">
                            <div style="display:flex;align-items:center;gap:10px">
                                <div style="width:34px;height:34px;border-radius:8px;background:rgba(255,255,255,0.05);display:flex;align-items:center;justify-content:center;color:<?= $ap['color'] ?>;font-size:18px">
                                    <i class="ph <?= $ap['icon'] ?>"></i>
                                </div>
                                <strong style="color:#fff;font-size:14px"><?= $ap['label'] ?></strong>
                            </div>
                            <?php if ($isLinked): ?>
                                <span class="badge-status badge-info" style="font-size:10.5px">Active</span>
                            <?php elseif (isset($unhealthyByPlatform[strtolower($apKey)])): ?>
                                <span class="badge-status badge-danger" style="font-size:10.5px">Reconnect needed</span>
                            <?php else: ?>
                                <span class="badge-status badge-inactive" style="font-size:10.5px">Unlinked</span>
                            <?php endif; ?>
                        </div>
                        <p style="font-size:12px;color:var(--fg3);margin:0 0 14px;line-height:1.4"><?= $ap['desc'] ?></p>
                        <?php if ($linkedAccount): ?>
                            <div style="background:rgba(255,255,255,0.03);padding:8px 10px;border-radius:8px;margin-bottom:12px;font-size:11.5px">
                                <div style="color:var(--fg);font-weight:600"><?= e($linkedAccount['display_name']) ?></div>
                                <div style="color:var(--blue);font-family:'JetBrains Mono',monospace;font-size:10px"><?= e($linkedAccount['external_account_id']) ?></div>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div>
                        <?php if ($isLinked && $linkedAccount): ?>
                            <form method="POST" onsubmit="return confirm('Disconnect this ad account from Zernio?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="disconnect">
                                <input type="hidden" name="account_id" value="<?= (int)$linkedAccount['id'] ?>">
                                <button type="submit" class="btn-outline-dark btn-sm w-100" style="color:#f43f5e;border-color:rgba(244,63,94,0.3)">
                                    <i class="ph ph-link-break"></i> Disconnect
                                </button>
                            </form>
                        <?php else: ?>
                            <a href="<?= e($connectUrl) ?>" class="btn-outline-dark btn-sm w-100" style="justify-content:center;color:var(--blue);border-color:rgba(56,189,248,0.3)" onclick="return confirm('You will now be taken to the ad network sign-in page via Zernio. Sign in and approve there — you will return here automatically and the account will be verified. Continue?')">
                                <i class="ph ph-plug"></i> Connect Ad Account via Zernio
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- Zernio Google Business Profile publishing -->
    <div class="card-dark" style="margin-bottom:32px;padding:24px">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:16px;flex-wrap:wrap;gap:12px">
            <div>
                <h4 style="margin:0;font-size:16px;font-weight:700;color:#fff">Google Business Profile via Zernio</h4>
                <p style="margin:4px 0 0;font-size:12.5px;color:var(--fg3)">Connect a verified business profile and queue profile updates through the Zernio V2 API.</p>
            </div>
            <a href="<?= e(url('google-business')) ?>" class="btn-outline-dark btn-sm">Open Google Business</a>
        </div>
        <?php $businessAccount = reset($businessAccounts) ?: null; ?>
        <?php if ($businessAccount): ?>
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-3">
                <div>
                    <div class="fw-bold text-white"><?= e((string)$businessAccount['display_name']) ?></div>
                    <div class="text-white-50 small"><?= e((string)$businessAccount['external_account_id']) ?></div>
                </div>
                <form method="POST" onsubmit="return confirm('Disconnect this Google Business Profile from Zernio?')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="disconnect">
                    <input type="hidden" name="account_id" value="<?= (int)$businessAccount['id'] ?>">
                    <button type="submit" class="btn-outline-dark btn-sm" style="color:#f43f5e;border-color:rgba(244,63,94,0.3)">
                        <i class="ph ph-link-break"></i> Disconnect
                    </button>
                </form>
            </div>
        <?php else: ?>
            <a href="<?= e(url('social-connect')) ?>?action=connect_zernio_business" class="btn-accent btn-sm">
                <i class="ph ph-plug"></i> Connect Google Business via Zernio
            </a>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
