<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';

if (!is_logged_in()) {
    redirect(url('login'));
}

$user = current_user();
$userId = current_user_id();

if (!empty($user['onboarding_completed'])) {
    redirect(url('dashboard'));
}

require_once __DIR__ . '/modules/firecrawl_scraper.php';
require_once __DIR__ . '/modules/url_campaign_plan.php';

$step = max(1, min(4, (int)($_GET['step'] ?? 1)));
$message = '';
$scrapeResult = null;

require_once __DIR__ . '/modules/ThirdPartyGateway.php';

// Step 1 connections: gateway-shaped rows only (Zernio — organic + ads).
$connections = db()->fetchAll(
    "SELECT platform_name FROM connected_accounts WHERE user_id = ? AND status = 'connected'",
    [$userId]
);
$connectedPlatforms = array_values(array_filter(array_column($connections, 'platform_name')));

// ---------------------------------------------------------------------
// REAL GATEWAY CONNECTS (on click): clicking a platform starts the
// provider OAuth flow like every other connection surface (dashboard,
// social-connect). No live gateway calls at render time.
// ---------------------------------------------------------------------
if (isset($_GET['action']) && $_GET['action'] === 'connect_organic') {
    $platform = strtolower(trim((string)($_GET['platform'] ?? '')));
    $authUrl  = ThirdPartyGateway::getOrganicConnectUrl($userId, $platform, 'onboarding.php');
    if ($authUrl === '') {
        set_flash('error', 'The organic connection could not start — ' . (ThirdPartyGateway::lastConnectFailure() ?? 'gateway key or connectivity issue') . '. Check the gateway settings and try again.');
        redirect(url('onboarding', ['step' => 1]));
    }
    header('Location: ' . $authUrl);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'connect_zernio') {
    $network = strtolower(trim((string)($_GET['platform'] ?? '')));
    $authUrl = ThirdPartyGateway::getZernioAdConnectUrl($userId, $network, 'onboarding.php');
    if ($authUrl === '') {
        set_flash('error', 'The ad-account connection could not start — ' . (ThirdPartyGateway::lastConnectFailure() ?? 'gateway key or connectivity issue') . '. Check the gateway settings and try again.');
        redirect(url('onboarding', ['step' => 1]));
    }
    header('Location: ' . $authUrl);
    exit;
}

// Organic OAuth callback (organic journey — signed, single-use state).
if (isset($_GET['action']) && $_GET['action'] === 'social_connected') {
    $cbError = trim((string)($_GET['error'] ?? ''));
    if ($cbError !== '') {
        set_flash('error', 'The social connection was not completed: ' . $cbError . '. Please start the connect flow again.');
        redirect(url('onboarding', ['step' => 1]));
    }
    // Journey-bound state: organic connects are issued with 'zernio_organic',
    // so an ad-account state can never be replayed here (and vice versa).
    $validatedPlatform = ThirdPartyGateway::validateGatewayState($_GET['state'] ?? null, 'zernio_organic', $userId);
    if ($validatedPlatform === null) {
        set_flash('error', 'The organic connection could not be verified (invalid, expired or already-used auth state). Please start the connect flow again.');
        redirect(url('onboarding', ['step' => 1]));
    }
    $platform = $validatedPlatform;

    // Verify the connection is REAL before recording it (server-side check
    // via Zernio GET /v2/accounts — callback params are never trusted,
    // and ids are never fabricated).
    $verified = ThirdPartyGateway::verifyOrganicAccount($platform, $userId);
    if (empty($verified['success'])) {
        set_flash('error', 'The ' . ucfirst((string)$platform) . ' connection could not be verified with Zernio (' . ($verified['error'] ?? 'no connected account found') . '). Complete the authorization on the provider site and try again.');
        redirect(url('onboarding', ['step' => 1]));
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
        set_flash('success', "{$name} was successfully connected via Zernio!");
    } catch (\Throwable $e) {
        error_log('onboarding organic link failed: ' . $e->getMessage());
        set_flash('error', 'Could not link account. Please try again from Channel Connections.');
    }
    redirect(url('onboarding', ['step' => 1]));
}

// Zernio Ad Account callback (paid-ads journey — signed, single-use state).
if (isset($_GET['action']) && $_GET['action'] === 'zernio_connected') {
    $cbError = trim((string)($_GET['error'] ?? ''));
    if ($cbError !== '') {
        set_flash('error', 'The ad-account connection was not completed: ' . $cbError . '. Please start the connect flow again.');
        redirect(url('onboarding', ['step' => 1]));
    }
    $validatedNetwork = ThirdPartyGateway::validateGatewayState($_GET['state'] ?? null, 'zernio', $userId);
    if ($validatedNetwork === null) {
        set_flash('error', 'Zernio connection could not be verified (invalid, expired or already-used auth state). Please start the ad-account connect flow again.');
        redirect(url('onboarding', ['step' => 1]));
    }
    // Normalize to the onboarding platform key ('googleads' → 'google_ads')
    // so the connect-state check below lights up the right card.
    $network = $validatedNetwork === 'googleads' ? 'google_ads' : $validatedNetwork;

    // Verify the connection is REAL: GET /v2/accounts must hold a
    // connection on this platform, and its REAL id is stored
    // (ids are never fabricated).
    $segment = ThirdPartyGateway::zernioPlatformSegment($network) ?: $network;
    $match = null;
    foreach (ThirdPartyGateway::zernioListAccountsForUser($userId) as $za) {
        if (($za['platform'] ?? '') === $segment && !empty($za['id'])) {
            $match = $za;
            break;
        }
    }
    if ($match === null) {
        set_flash('error', 'The ' . ucfirst((string)$network) . ' ad-account connection could not be verified with Zernio (no connected account found on the gateway). Complete the authorization on the provider site and try again.');
        redirect(url('onboarding', ['step' => 1]));
    }
    $extId = (string)$match['id'];
    $name  = (string)($match['name'] ?: (ucfirst((string)$network) . ' Ad Account'));

    try {
        db()->query(
            "INSERT INTO connected_accounts (user_id, gateway_provider, account_type, platform_name, external_account_id, display_name, status)
             VALUES (?, 'zernio', 'ad_account', ?, ?, ?, 'connected')
             ON DUPLICATE KEY UPDATE external_account_id = VALUES(external_account_id), display_name = VALUES(display_name), status = 'connected'",
            [$userId, $network, $extId, $name]
        );
        set_flash('success', "{$name} was successfully connected via Zernio Ad Gateway!");
    } catch (\Throwable $e) {
        error_log('onboarding ad-account link failed: ' . $e->getMessage());
        set_flash('error', 'Could not link ad account. Please try again from Ad Accounts.');
    }
    redirect(url('onboarding', ['step' => 1]));
}

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $message = '<div class="alert alert-danger">Invalid security token.</div>';
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'dismiss_popup') {
            // AJAX: onboarding popup dismissal ("Skip for later" / "Don't
            // show again" checkbox). Session-scoped by default; persisted to
            // users.onboarding_popup_dismissed when the checkbox was ticked.
            $_SESSION['ob_popup_dismissed'] = 1;
            // Kill the first-login quick guide too — skipping the wizard
            // should never leave a second welcome popup waiting for the
            // next page load.
            $_SESSION['quick_guide_seen'] = 1;
            if (!empty($_POST['permanent'])) {
                try {
                    db()->update('users', ['onboarding_popup_dismissed' => 1], 'id = ?', [$userId]);
                } catch (\Throwable $e) {
                    error_log('onboarding_popup_dismissed persist failed: ' . $e->getMessage());
                }
            }
            header('Content-Type: text/plain; charset=utf-8');
            echo 'ok';
            exit;
        }

        if ($action === 'disconnect_social') {
            $platform = trim($_POST['platform'] ?? '');
            db()->delete('connected_accounts', 'user_id = ? AND platform_name = ?', [$userId, $platform]);
            $connectedPlatforms = array_values(array_diff($connectedPlatforms, [$platform]));
            $message = '<div class="alert alert-info">' . ucfirst(str_replace('_', ' ', $platform)) . ' disconnected.</div>';
        } elseif ($action === 'scrape_website') {
            $url = trim($_POST['website_url'] ?? '');
            $briefText = '';
            // Optional PDF brief alongside the URL (validated like uploads).
            if (!empty($_FILES['brief_pdf']['tmp_name']) && ($_FILES['brief_pdf']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $briefMime = (string)(@mime_content_type((string)$_FILES['brief_pdf']['tmp_name']) ?: '');
                $briefExt = strtolower(pathinfo((string)($_FILES['brief_pdf']['name'] ?? ''), PATHINFO_EXTENSION));
                if (($briefMime === 'application/pdf' || $briefExt === 'pdf') && (int)($_FILES['brief_pdf']['size'] ?? 0) <= 20 * 1024 * 1024) {
                    $briefText = UrlCampaignPlan::extractPdfText((string)$_FILES['brief_pdf']['tmp_name']);
                    if ($briefText === '') {
                        $message = '<div class="alert alert-warning">We could not extract readable text from that PDF — continuing with the website only.</div>';
                    }
                } else {
                    $message = '<div class="alert alert-danger">The brief must be a PDF under 20MB.</div>';
                }
            }
            if ($url !== '' && !filter_var($url, FILTER_VALIDATE_URL)) {
                $message = '<div class="alert alert-danger">Please enter a valid URL (or upload a PDF brief).</div>';
            } elseif ($url === '' && $briefText === '') {
                if ($message === '') {
                    $message = '<div class="alert alert-danger">Enter your website URL or upload a PDF brief.</div>';
                }
            } else {
                $scrapeOk = false;
                if ($url !== '') {
                    $scrapeResult = FirecrawlScraper::scrapeUrl($url, ['onlyMainContent' => true]);
                    $scrapeOk = !empty($scrapeResult['success']);
                }
                $title = (string)($scrapeResult['metadata']['title'] ?? '');
                $description = (string)($scrapeResult['metadata']['description'] ?? '');
                $content = (string)($scrapeResult['content'] ?? '');
                if ($briefText !== '') {
                    $content .= "\n" . $briefText;
                    if ($title === '') {
                        $title = 'Your brand brief';
                    }
                }
                if ($scrapeOk || $briefText !== '') {
                    $plan = UrlCampaignPlan::buildPlan($url !== '' ? $url : 'https://example.com', $title, $description, $content);
                    $_SESSION['magic_plan'] = $plan;
                    $successMsg = '<div class="alert alert-success">Magic plan drafted from ' . e($title ?: $url) . ' — review it below, then launch or save the 30-day calendar as drafts.</div>';
                    $message = $message !== '' ? $message . $successMsg : $successMsg;
                } else {
                    $message = '<div class="alert alert-warning">' . e($scrapeResult['message'] ?? 'Scraping failed.') . '</div>';
                }
            }
        } elseif ($action === 'create_magic_drafts') {
            $plan = $_SESSION['magic_plan'] ?? null;
            if (!is_array($plan) || empty($plan['calendar'])) {
                $message = '<div class="alert alert-danger">No magic plan yet — scrape your website first.</div>';
            } else {
                $platform = strtolower(trim((string)($_POST['draft_platform'] ?? 'facebook')));
                $allowed = ['facebook','instagram','tiktok','twitter','linkedin','pinterest','youtube','meta'];
                if (!in_array($platform, $allowed, true)) {
                    $platform = 'facebook';
                }
                $created = 0;
                foreach ((array)$plan['calendar'] as $item) {
                    try {
                        db()->insert('scheduled_posts', [
                            'user_id' => $userId,
                            'platform' => $platform,
                            'post_type' => 'magic_onboarding_draft',
                            'caption' => (string)($item['caption'] ?? ''),
                            'media_type' => 'text_only',
                            'scheduled_time' => (string)($item['date'] ?? date('Y-m-d')) . ' 09:00:00',
                            'status' => 'draft',
                        ]);
                        $created++;
                    } catch (\Throwable $e) {
                        error_log('magic draft insert failed: ' . $e->getMessage());
                    }
                }
                $message = '<div class="alert alert-success">' . $created . ' draft post(s) saved to your calendar on ' . e(ucfirst($platform)) . '. Review and schedule them anytime.</div>';
            }
        } elseif ($action === 'next_step') {
            $step = min(4, $step + 1);
        } elseif ($action === 'prev_step') {
            $step = max(1, $step - 1);
        } elseif ($action === 'complete') {
            db()->update('users', ['onboarding_completed' => 1], 'id = ?', [$userId]);
            // The Quick Guide gate (app_footer) reads onboarding_completed and
            // fires on the very next page unless this is set — completing the
            // wizard must not unlock a SECOND welcome popup.
            $_SESSION['quick_guide_seen'] = 1;
            redirect(url('dashboard'));
        }
    }
}

$pageTitle = 'Getting Started — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/header.php';

$socialPlatforms = [
    ['id' => 'meta',       'icon' => 'ph-facebook-logo',  'label' => 'Meta (Facebook)', 'color' => '#1877F2', 'gateway' => 'organic', 'connect' => 'facebook'],
    ['id' => 'instagram',  'icon' => 'ph-instagram-logo', 'label' => 'Instagram',       'color' => '#E4405F', 'gateway' => 'organic', 'connect' => 'instagram'],
    ['id' => 'tiktok',     'icon' => 'ph-music-note',     'label' => 'TikTok',          'color' => '#000000', 'gateway' => 'organic', 'connect' => 'tiktok'],
    ['id' => 'google_ads', 'icon' => 'ph-google-logo',    'label' => 'Google Ads',      'color' => '#4285F4', 'gateway' => 'zernio',  'connect' => 'google_ads'],
    ['id' => 'snapchat',   'icon' => 'ph-ghost',          'label' => 'Snapchat',        'color' => '#FFFC00', 'gateway' => 'organic', 'connect' => 'snapchat'],
];
$businessPlatforms = [
    ['id' => 'google_business',  'icon' => 'ph-storefront',     'label' => 'Google Business Profile', 'color' => '#4285F4'],
    ['id' => 'google_calendar',  'icon' => 'ph-calendar',       'label' => 'Google Calendar',         'color' => '#4285F4'],
];
?>

<section class="section-padding py-5" style="min-height:80vh;display:flex;align-items:center;">
    <div class="container" style="max-width:700px;">

        <div class="text-center tw-mb-6">
            <h1 class="h2 text-white fw-bold">Welcome, <?= e($user['full_name']) ?>!</h1>
            <p class="text-white-50 tw-mt-2">Set up your Adsbooster account in a few quick steps.</p>
        </div>

        <!-- Progress -->
        <div class="d-flex justify-content-center tw-gap-2 tw-mb-8">
            <?php for ($i = 1; $i <= 4; $i++): ?>
                <div class="tw-w-10 tw-h-10 tw-rounded-full d-flex align-items-center justify-content-center fw-bold tw-text-sm <?= $i <= $step ? 'bg-main-600 text-white' : 'bg-dark-900 text-white-50 border border-neutral-700' ?>">
                    <?= $i ?>
                </div>
            <?php endfor; ?>
        </div>

        <?= $message ?>

        <!-- Step 1: Connect Social Accounts -->
        <?php if ($step === 1): ?>
        <div class="bg-white-06 border border-neutral-700 tw-rounded-xl tw-p-6 tw-mb-6">
            <h4 class="text-white fw-bold tw-mb-2">Connect Social Accounts</h4>
            <p class="text-white-50 tw-text-sm tw-mb-6">Link your accounts to run ads and schedule posts. All connections are optional.</p>

            <div class="row g-3">
                <?php foreach ($socialPlatforms as $p):
                    $isConnected = in_array($p['id'], $connectedPlatforms);
                    $connectHref = $p['gateway'] === 'organic'
                        ? url('onboarding') . '?action=connect_organic&platform=' . rawurlencode($p['connect'])
                        : url('onboarding') . '?action=connect_zernio&platform=' . rawurlencode($p['connect']);
                ?>
                    <div class="col-md-6">
                        <div class="bg-dark-900 border <?= $isConnected ? 'border-success-600' : 'border-neutral-700' ?> tw-rounded-lg tw-p-4 d-flex align-items-center tw-gap-3">
                            <i class="ph-bold <?= $p['icon'] ?> tw-text-xl" style="color:<?= $p['color'] ?>"></i>
                            <span class="text-white fw-medium tw-text-sm flex-grow-1"><?= e($p['label']) ?></span>
                            <?php if ($isConnected): ?>
                                <form method="POST" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="disconnect_social">
                                    <input type="hidden" name="platform" value="<?= e($p['id']) ?>">
                                    <button type="submit" class="badge bg-success-600 bg-opacity-15 text-success-600 rounded-pill tw-px-3 tw-py-1 tw-text-xs border-0 cursor-pointer">Connected</button>
                                </form>
                            <?php else: ?>
                                <a href="<?= e($connectHref) ?>" class="badge bg-main-600 bg-opacity-15 text-main-600 rounded-pill tw-px-3 tw-py-1 tw-text-xs text-decoration-none"
                                   title="Connect <?= e($p['label']) ?> via the real <?= $p['gateway'] === 'zernio' ? 'Zernio Ad Gateway' : 'Zernio Organic Gateway' ?> OAuth flow"
                                   onclick="return confirm('You will now be taken to the network sign-in page. Sign in and approve there — you will return here automatically and the connection will be verified. Continue?')">Connect</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Step 2: Google Business & Calendar -->
        <?php elseif ($step === 2): ?>
        <div class="bg-white-06 border border-neutral-700 tw-rounded-xl tw-p-6 tw-mb-6">
            <h4 class="text-white fw-bold tw-mb-2">Business Integrations</h4>
            <p class="text-white-50 tw-text-sm tw-mb-6">Optionally connect Google Business Profile and Calendar for local ads and scheduling.</p>

            <div class="row g-3">
                <?php foreach ($businessPlatforms as $p):
                    $isConnected = in_array($p['id'], $connectedPlatforms);
                ?>
                    <div class="col-md-6">
                        <div class="bg-dark-900 border <?= $isConnected ? 'border-success-600' : 'border-neutral-700' ?> tw-rounded-lg tw-p-4 d-flex align-items-center tw-gap-3">
                            <i class="ph-bold <?= $p['icon'] ?> tw-text-xl" style="color:<?= $p['color'] ?>"></i>
                            <span class="text-white fw-medium tw-text-sm flex-grow-1"><?= e($p['label']) ?></span>
                            <?php if ($isConnected): ?>
                                <form method="POST" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="disconnect_social">
                                    <input type="hidden" name="platform" value="<?= e($p['id']) ?>">
                                    <button type="submit" class="badge bg-success-600 bg-opacity-15 text-success-600 rounded-pill tw-px-3 tw-py-1 tw-text-xs border-0 cursor-pointer">Connected</button>
                                </form>
                            <?php else: ?>
                                <a href="<?= e(url('social-connect')) ?>" class="badge bg-neutral-600 bg-opacity-40 text-white-60 rounded-pill tw-px-3 tw-py-1 tw-text-xs text-decoration-none"
                                   title="Business integrations are managed from the Channel Connections hub">Manage</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Step 3: Website Scraping -->
        <?php elseif ($step === 3): ?>
        <div class="bg-white-06 border border-neutral-700 tw-rounded-xl tw-p-6 tw-mb-6">
            <h4 class="text-white fw-bold tw-mb-2">Scrape Your Website <span class="badge bg-white-06 text-white-50 tw-text-xs fw-normal">Optional</span></h4>
            <p class="text-white-50 tw-text-sm tw-mb-6">Enter your website URL to extract content for AI-powered ad generation. This helps us create better ad copy and targeting.</p>

            <form method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="scrape_website">
                <div class="d-flex tw-gap-3">
                    <input type="url" name="website_url" class="form-control bg-dark-900 text-white border-neutral-700 tw-p-3" placeholder="https://yourwebsite.com">
                    <button type="submit" class="btn btn-main rounded-pill tw-px-5 tw-text-sm fw-semibold flex-shrink-0">
                        <i class="ph-bold ph-spider tw-me-1"></i>Scrape
                    </button>
                </div>
                <div class="tw-mt-3">
                    <label class="text-white-50 tw-text-sm">…or upload a brand brief (PDF, optional)</label>
                    <input type="file" name="brief_pdf" accept="application/pdf" class="form-control bg-dark-900 text-white border-neutral-700 tw-p-3">
                </div>
            </form>

            <?php if ($scrapeResult && $scrapeResult['success']): ?>
                <div class="tw-mt-4 tw-p-4 bg-dark-900 border border-success-600 border-opacity-25 rounded-lg">
                    <h6 class="text-success-600 fw-bold tw-mb-2"><i class="ph-bold ph-check-circle tw-me-1"></i>Content Extracted</h6>
                    <p class="text-white-50 tw-text-sm tw-mb-1"><strong>Title:</strong> <?= e($scrapeResult['metadata']['title'] ?? 'N/A') ?></p>
                    <p class="text-white-50 tw-text-sm tw-mb-1"><strong>Description:</strong> <?= e(mb_substr($scrapeResult['metadata']['description'] ?? '', 0, 200)) ?></p>
                    <p class="text-white-50 tw-text-sm tw-mb-0"><strong>Content preview:</strong> <?= e(mb_substr($scrapeResult['content'] ?? '', 0, 300)) ?>...</p>
                </div>
            <?php endif; ?>

            <?php $magicPlan = $_SESSION['magic_plan'] ?? null; ?>
            <?php if (is_array($magicPlan)): ?>
                <div class="tw-mt-4 tw-p-4 bg-dark-900 border border-neutral-700 rounded-lg">
                    <h6 class="text-white fw-bold tw-mb-2"><i class="ph-bold ph-sparkle tw-me-1"></i>Your campaign plan (draft — review before launching)</h6>
                    <p class="text-white-50 tw-text-sm tw-mb-1"><strong>Keywords:</strong> <?= e(implode(', ', (array)($magicPlan['keywords'] ?? []))) ?></p>
                    <p class="text-white-50 tw-text-sm tw-mb-1"><strong>Headline:</strong> <?= e((string)($magicPlan['headline'] ?? '')) ?></p>
                    <p class="text-white-50 tw-text-sm tw-mb-1"><strong>Primary text:</strong> <?= e((string)($magicPlan['primary_text'] ?? '')) ?></p>
                    <p class="text-white-50 tw-text-sm tw-mb-1"><strong>WhatsApp opener:</strong> <?= e((string)($magicPlan['whatsapp_script'] ?? '')) ?></p>
                    <p class="text-white-50 tw-text-sm tw-mb-3"><strong>Comment-to-DM keywords:</strong> <?= e(implode(', ', (array)($magicPlan['comment_dm_keywords'] ?? []))) ?> (add them as an inbox rule after connecting)</p>
                    <div class="d-flex tw-gap-3 flex-wrap">
                        <a class="btn btn-main rounded-pill tw-px-5 tw-py-2 fw-semibold" href="<?= url('create-ad') . '?' . e(http_build_query(['headline' => $magicPlan['headline'] ?? '', 'primary_text' => $magicPlan['primary_text'] ?? '', 'destination_url' => $magicPlan['source_url'] ?? '', 'destination_type' => 'website'])) ?>">Review &amp; launch ad <i class="ph-bold ph-arrow-right tw-ms-1"></i></a>
                        <form method="POST" class="d-flex tw-gap-2 align-items-center">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="create_magic_drafts">
                            <select name="draft_platform" class="form-control bg-dark-900 text-white border-neutral-700" style="width:auto">
                                <?php foreach (['facebook','instagram','tiktok','linkedin','youtube'] as $dp): ?><option value="<?= e($dp) ?>"><?= e(ucfirst($dp)) ?></option><?php endforeach; ?>
                            </select>
                            <button type="submit" class="btn bg-white-06 border border-neutral-700 text-white rounded-pill tw-px-5 tw-py-2 fw-semibold">Save 30-day calendar as drafts</button>
                        </form>
                    </div>
                    <details class="tw-mt-3">
                        <summary class="text-white-50 tw-text-sm">Preview the 30-day calendar</summary>
                        <ol class="text-white-50 tw-text-sm tw-mt-2" style="max-height:240px;overflow:auto">
                            <?php foreach ((array)($magicPlan['calendar'] ?? []) as $cal): ?>
                            <li><?= e((string)($cal['date'] ?? '')) ?> — <?= e(mb_substr((string)($cal['caption'] ?? ''), 0, 160)) ?></li>
                            <?php endforeach; ?>
                        </ol>
                    </details>
                </div>
            <?php endif; ?>
        </div>

        <!-- Step 4: Launch -->
        <?php elseif ($step === 4): ?>
        <div class="bg-white-06 border border-neutral-700 tw-rounded-xl tw-p-6 tw-mb-6 text-center">
            <div class="tw-w-20 tw-h-20 bg-main-600 bg-opacity-15 rounded-circle d-inline-flex align-items-center justify-content-center tw-mb-4">
                <i class="ph-bold ph-rocket-launch tw-text-3xl text-main-600"></i>
            </div>
            <h4 class="text-white fw-bold tw-mb-2">You're All Set!</h4>
            <p class="text-white-50 tw-mb-0">Your account is ready. Head to the dashboard to create your first campaign.</p>
        </div>
        <?php endif; ?>

        <!-- Navigation -->
        <div class="d-flex tw-gap-3 justify-content-between">
            <?php if ($step > 1): ?>
                <form method="POST" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="prev_step">
                    <input type="hidden" name="step" value="<?= $step - 1 ?>">
                    <button type="submit" class="btn bg-white-06 border-neutral-700 text-white tw-px-6 tw-py-3 rounded-pill fw-medium">
                        <i class="ph-bold ph-arrow-left tw-me-1"></i>Back
                    </button>
                </form>
            <?php else: ?>
                <div></div>
            <?php endif; ?>

            <?php if ($step < 4): ?>
                <form method="POST" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="next_step">
                    <button type="submit" class="btn btn-main rounded-pill tw-px-6 tw-py-3 fw-semibold">
                        <?= $step === 3 ? 'Continue' : 'Next' ?> <i class="ph-bold ph-arrow-right tw-ms-1"></i>
                    </button>
                </form>
            <?php else: ?>
                <form method="POST" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="complete">
                    <button type="submit" class="btn btn-main rounded-pill tw-px-6 tw-py-3 fw-semibold">
                        Go to Dashboard <i class="ph-bold ph-arrow-right tw-ms-1"></i>
                    </button>
                </form>
            <?php endif; ?>
        </div>

        <!-- Skip link -->
        <?php if ($step === 1): ?>
            <div class="text-center tw-mt-6">
                <form method="POST" class="d-inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="complete">
                    <button type="submit" class="text-white-50 hover-text-white tw-text-sm border-0 bg-transparent text-decoration-underline">Skip onboarding</button>
                </form>
            </div>
        <?php endif; ?>

    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
