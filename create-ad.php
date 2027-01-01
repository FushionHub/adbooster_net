<?php declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';

$pageTitle = 'Launch Ad Campaign — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/modules/ai_engine.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';
require_once __DIR__ . '/modules/rate_sheet.php';
require_once __DIR__ . '/modules/ad_destination.php';
require_once __DIR__ . '/modules/team.php';

$userId   = current_user_id();
$userData = current_user();
$adCredits = (float)($userData['ad_credits'] ?? 0);

$errors = [];
$success = [];

// Connected ad accounts via Zernio Gateway
$connections = db()->fetchAll("SELECT * FROM connected_accounts WHERE user_id = ? AND gateway_provider = 'zernio' AND account_type = 'ad_account' AND status = 'connected'", [$userId]);
$connectedPlatforms = array_map(fn($r) => strtolower((string)$r['platform_name']), $connections);

// Ad platforms managed exclusively via Zernio Ad Engine
$dispatchPlatforms = [
    'meta' => ['label' => 'Meta (FB & IG)', 'icon' => 'ph-facebook-logo', 'color' => '#1877F2'],
    'tiktok' => ['label' => 'TikTok Ads', 'icon' => 'ph-tiktok-logo', 'color' => '#00f2fe'],
    'google' => ['label' => 'Google Ads / PMax', 'icon' => 'ph-google-logo', 'color' => '#4285F4'],
    'linkedin' => ['label' => 'LinkedIn Ads', 'icon' => 'ph-linkedin-logo', 'color' => '#0a66c2'],
    'pinterest' => ['label' => 'Pinterest Ads', 'icon' => 'ph-pinterest-logo', 'color' => '#E60023'],
    'x' => ['label' => 'X Ads', 'icon' => 'ph-x-logo', 'color' => '#ffffff'],
    'reddit' => ['label' => 'Reddit Ads', 'icon' => 'ph-reddit-logo', 'color' => '#FF4500'],
    'openai' => ['label' => 'OpenAI / ChatGPT Ads', 'icon' => 'ph-robot', 'color' => '#10A37F'],
    // Snapchat Ads IS in the Zernio V2 enum (verified in the live OpenAPI);
    // availability still depends on the connected account holding Snapchat
    // ads permission — without it Zernio rejects the launch and the worker
    // refunds the fee. It is never simulated as supported.
    'snapchat' => ['label' => 'Snapchat Ads', 'icon' => 'ph-ghost', 'color' => '#FFFC00'],
    'microsoft_ads' => ['label' => 'Microsoft Ads', 'icon' => 'ph-windows-logo', 'color' => '#00A4EF'],
    'amazon' => ['label' => 'Amazon Ads', 'icon' => 'ph-amazon-logo', 'color' => '#FF9900'],
    'apple' => ['label' => 'Apple Ads', 'icon' => 'ph-apple-logo', 'color' => '#A2AAAD'],
    'trade_desk' => ['label' => 'The Trade Desk', 'icon' => 'ph-crosshair', 'color' => '#1B6EF3'],
    'whatsapp' => ['label' => 'WhatsApp Click-to-WhatsApp', 'icon' => 'ph-whatsapp-logo', 'color' => '#25D366'],
];

// connected_accounts.platform_name values that satisfy each network chip —
// the plain chip id plus the aliases the Zernio connection flows may store
// (organic-style names and the '*ads' connection platform forms).
$networkAccountNames = [
    'meta'          => ['meta', 'facebook', 'instagram', 'metaads'],
    'whatsapp'      => ['meta', 'facebook', 'instagram', 'metaads'],
    'tiktok'        => ['tiktok', 'tiktokads'],
    'google'        => ['google', 'google_ads', 'googleads'],
    'linkedin'      => ['linkedin', 'linkedinads'],
    'pinterest'     => ['pinterest', 'pinterestads'],
    'x'             => ['x', 'twitter', 'xads'],
    'reddit'        => ['reddit', 'redditads'],
    'openai'        => ['openai', 'openaiads', 'chatgpt'],
    'snapchat'      => ['snapchat', 'snapchatads'],
    'microsoft_ads' => ['microsoft_ads', 'microsoftads', 'microsoft'],
    'amazon'        => ['amazon', 'amazonads'],
    'apple'         => ['apple', 'appleads'],
    'trade_desk'    => ['trade_desk', 'tradedesk', 'tradedeskads'],
];

// ── AJAX: AI ad copywriter (Groq LPU, 1 credit) ──
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'generate_ad_copy') {
    header('Content-Type: application/json');
    if (!csrf_verify()) {
        echo json_encode(['success' => false, 'error' => 'Your session expired. Refresh the page and try again.']);
        exit;
    }
    $brief    = trim((string)($_POST['brief'] ?? ''));
    $audience = trim((string)($_POST['audience'] ?? ''));
    $plat     = trim((string)($_POST['platform'] ?? 'meta'));
    $dest     = trim((string)($_POST['destination_url'] ?? ''));
    if ($brief === '') {
        echo json_encode(['success' => false, 'error' => 'Describe your product or offer first.']);
        exit;
    }

    $prompt = "You are an elite direct-response ad copywriter. Write one high-converting ad for {$plat}. "
        . "Product / offer: {$brief}. "
        . ($audience !== '' ? "Target audience: {$audience}. " : '')
        . "Return EXACTLY two lines in this format:\n"
        . "HEADLINE: <punchy headline, max 60 characters, no quotes>\n"
        . "PRIMARY: <2-3 sentence ad body with a clear CTA, max 400 characters>";

    $res = AIEngine::generateText($prompt, $userId);
    if (empty($res['success'])) {
        echo json_encode(['success' => false, 'error' => (string)($res['message'] ?? 'AI engine unavailable — write the copy manually.')]);
        exit;
    }

    $output   = (string)($res['result'] ?? '');
    $provider = (string)($res['provider'] ?? '');
    $headline = '';
    $primary  = '';
    if (preg_match('/HEADLINE:\s*(.+)/i', $output, $m)) {
        $headline = trim($m[1], " \t\"'*");
    }
    if (preg_match('/PRIMARY:\s*([\s\S]+)/i', $output, $m)) {
        $primary = trim($m[1]);
    }

    // No LLM key on this node (heuristic fallback echoes the prompt) —
    // build clean, usable copy deterministically so the button always works.
    if ($provider === 'adsbooster-heuristic' || str_contains($output, 'HEADLINE:') === false && $headline === '') {
        $short    = trim((string)preg_replace('/\s+/', ' ', $brief));
        $words    = explode(' ', $short);
        $headline = ucwords(implode(' ', array_slice($words, 0, 8)));
        if ($headline !== '') {
            $headline = 'Stop Scrolling: ' . $headline . '!';
        }
        if (mb_strlen($headline) > 60) {
            $headline = mb_substr($headline, 0, 57) . '...';
        }
        $aud = $audience !== '' ? $audience : 'smart shoppers';
        $primary = $short . "\n\nBuilt for {$aud} — see why everyone is switching. Limited launch pricing available today.";
    }

    if ($headline === '' && $primary === '') {
        // Model ignored the format — use the whole output as primary text.
        $primary = trim($output);
    }
    if ($dest !== '' && stripos($primary, $dest) === false && $primary !== '') {
        $primary .= "\n\n" . $dest;
    }

    echo json_encode([
        'success'     => true,
        'headline'    => $headline,
        'primary'     => $primary,
        'provider'    => (string)($res['provider'] ?? 'ai'),
        'credits'     => (int)($res['credits_remaining'] ?? 0),
    ]);
    exit;
}

// Pre-fill state
$old = [
    'platform'        => trim($_GET['platform'] ?? 'meta'),
    'campaign_name'   => '',
    'objective'       => 'traffic',
    'budget_type'     => 'daily',
    'budget_amount'   => '15000',
    'campaign_days'   => '30',
    'age_min'         => '18',
    'age_max'         => '65',
    'geo'             => 'United States, United Kingdom, Canada',
    'interests'       => 'E-commerce, Digital Marketing, AI Tools',
    'headline'        => trim($_GET['headline'] ?? 'Scale Your Business Faster with Adsbooster'),
    'primary_text'    => trim($_GET['primary_text'] ?? ($_GET['text'] ?? 'Launch high-performing ad campaigns across Meta, TikTok, and Google Ads from one unified dashboard.')),
    'destination_url' => trim($_GET['destination_url'] ?? ($_GET['url'] ?? 'https://adsbooster.net')),
    'destination_type' => AdDestination::normalize($_GET['destination_type'] ?? 'website'),
    'welcome_message'  => '',
    'phone_number'     => '',
    'lead_form_name'   => '',
    'lead_form_privacy_url' => trim($_GET['lead_form_privacy_url'] ?? (BASE_URL . '/privacy')),
    'lead_form_questions'   => ['FULL_NAME', 'EMAIL'],
    'wa_message_template_id' => '',
    'call_to_action'    => AdDestination::normalizeCta((string)($_GET['call_to_action'] ?? 'LEARN_MORE')),
    'utm_source'        => '',
    'utm_medium'        => '',
    'utm_campaign'      => '',
    'bid_strategy'      => '',
    'bid_amount'        => '',
    'roas_average_floor' => '',
    'start_date'        => '',
    'end_date'          => '',
    'placements'        => [],
    'lead_form_custom_questions' => '',
    'execution_mode'  => trim((string)($_GET['execution_mode'] ?? 'autopilot')) === 'copilot' ? 'copilot' : 'autopilot',
    'media_url'       => trim($_GET['media_url'] ?? ($_GET['image_url'] ?? '')),
    'media_type'      => 'image',
    'media_thumb'     => trim($_GET['media_url'] ?? ($_GET['image_url'] ?? ''))
];

// Fetch user's saved audiences (creative media is attached by direct upload)
$userAudiences = db()->fetchAll("SELECT * FROM audience_segments WHERE user_id = ? ORDER BY name ASC", [$userId]);

// Organic Winner → Paid Ad handoff (audit G): ?post_id=N loads the owner's
// OWN published post into the launcher — caption→primary text, media URL +
// detected type (video exts map to video, fixing the old forced-image bug),
// platform chip mapped to its ad network. Nothing launches until the user
// reviews and submits the form; foreign/unpublished ids are ignored loudly.
$winnerHandoff = null;
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && (int)($_GET['post_id'] ?? 0) > 0) {
    $srcPost = db()->fetchOne(
        "SELECT id, platform, caption, media_url, media_type FROM scheduled_posts WHERE id = ? AND user_id = ? AND status = 'published'",
        [(int)$_GET['post_id'], $userId]
    );
    if ($srcPost) {
        $winnerHandoff = $srcPost;
        $old['primary_text'] = trim((string)($srcPost['caption'] ?? '')) !== '' ? (string)$srcPost['caption'] : $old['primary_text'];
        $srcMedia = trim((string)($srcPost['media_url'] ?? ''));
        if ($srcMedia !== '') {
            $old['media_url'] = $srcMedia;
            $old['media_thumb'] = $srcMedia;
            $srcExt = strtolower(pathinfo($srcMedia, PATHINFO_EXTENSION));
            $old['media_type'] = in_array($srcExt, ['mp4', 'mov', 'webm', 'm4v'], true) || ($srcPost['media_type'] ?? '') === 'video' ? 'video' : 'image';
        }
        $netMap = ['facebook' => 'meta', 'instagram' => 'meta', 'meta' => 'meta', 'tiktok' => 'tiktok', 'twitter' => 'x', 'x' => 'x', 'linkedin' => 'linkedin', 'pinterest' => 'pinterest', 'youtube' => 'google'];
        $srcPlatform = strtolower(trim((string)($srcPost['platform'] ?? '')));
        if (isset($netMap[$srcPlatform])) {
            $old['platform'] = $netMap[$srcPlatform];
        }
        if (trim($old['campaign_name']) === '' || str_contains((string)$old['campaign_name'], 'Summer')) {
            $old['campaign_name'] = 'Boost: ' . mb_substr(trim((string)$srcPost['caption']), 0, 60);
        }
    } else {
        $errors[] = 'That post could not be loaded for the winner handoff (it must be your own published post).';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $errors[] = 'Invalid security token. Please refresh and try again.';
    } elseif (!TeamManager::memberMay($userId, 'manage_ads')) {
        // Workspace-role enforcement: team-member seats need the manage_ads
        // capability (standalone owners always pass).
        $errors[] = TeamManager::capabilityRefusal('manage_ads');
    } elseif (empty($_POST['compliance'])) {
        $errors[] = 'You must confirm ad policy compliance.';
    } else {
        $old['platform']        = trim($_POST['platform'] ?? 'meta');
        $old['campaign_name']   = trim($_POST['campaign_name'] ?? '');
        $old['objective']       = trim($_POST['objective'] ?? 'traffic');
        $old['budget_type']     = trim($_POST['budget_type'] ?? 'daily');
        $old['execution_mode']  = trim((string)($_POST['execution_mode'] ?? 'autopilot')) === 'copilot' ? 'copilot' : 'autopilot';
        $old['budget_amount']   = trim($_POST['budget_amount'] ?? '');
        $old['campaign_days']   = trim($_POST['campaign_days'] ?? '30');
        $old['age_min']         = trim($_POST['age_min'] ?? '18');
        $old['age_max']         = trim($_POST['age_max'] ?? '65');
        $old['geo']             = trim($_POST['geo'] ?? '');
        $old['interests']       = trim($_POST['interests'] ?? '');
        $old['headline']        = trim($_POST['headline'] ?? '');
        $old['primary_text']    = trim($_POST['primary_text'] ?? '');
        $old['destination_url'] = trim($_POST['destination_url'] ?? '');
        if (is_array($_POST['destination_type'] ?? null) || is_array($_POST['welcome_message'] ?? null) || is_array($_POST['phone_number'] ?? null)
            || is_array($_POST['lead_form_name'] ?? null) || is_array($_POST['lead_form_privacy_url'] ?? null)) {
            $errors[] = 'The destination fields must be text.';
            $old['destination_type'] = 'website';
            $old['welcome_message'] = $old['phone_number'] = $old['lead_form_name'] = $old['lead_form_privacy_url'] = '';
        } else {
            $old['destination_type'] = AdDestination::normalize((string)($_POST['destination_type'] ?? 'website'));
            $old['welcome_message']  = trim((string)($_POST['welcome_message'] ?? ''));
            $old['phone_number']     = trim((string)($_POST['phone_number'] ?? ''));
            $old['lead_form_name']   = trim((string)($_POST['lead_form_name'] ?? ''));
            $old['lead_form_privacy_url'] = trim((string)($_POST['lead_form_privacy_url'] ?? ''));
        }
        $old['lead_form_questions'] = AdDestination::normalizeQuestions((array)($_POST['lead_form_questions'] ?? []));
        $templateInput = $_POST['wa_message_template_id'] ?? '';
        if (!is_scalar($templateInput)) {
            $errors[] = 'The WhatsApp message template ID must be text.';
            $templateInput = '';
        }
        $old['wa_message_template_id'] = trim((string)$templateInput);
        $ctaInput = $_POST['call_to_action'] ?? '';
        $old['call_to_action'] = AdDestination::normalizeCta(is_scalar($ctaInput) ? (string)$ctaInput : '');
        $old['utm_source']   = is_scalar($_POST['utm_source'] ?? null) ? trim((string)$_POST['utm_source']) : '';
        $old['utm_medium']   = is_scalar($_POST['utm_medium'] ?? null) ? trim((string)$_POST['utm_medium']) : '';
        $old['utm_campaign'] = is_scalar($_POST['utm_campaign'] ?? null) ? trim((string)$_POST['utm_campaign']) : '';
        $bsRaw = is_scalar($_POST['bid_strategy'] ?? null) ? strtoupper(trim((string)$_POST['bid_strategy'])) : '';
        $old['bid_strategy'] = in_array($bsRaw, ThirdPartyGateway::BID_STRATEGIES, true) ? $bsRaw : '';
        $old['bid_amount'] = is_scalar($_POST['bid_amount'] ?? null) ? trim((string)$_POST['bid_amount']) : '';
        $old['roas_average_floor'] = is_scalar($_POST['roas_average_floor'] ?? null) ? trim((string)$_POST['roas_average_floor']) : '';
        $old['start_date'] = is_scalar($_POST['start_date'] ?? null) ? trim((string)$_POST['start_date']) : '';
        $old['end_date'] = is_scalar($_POST['end_date'] ?? null) ? trim((string)$_POST['end_date']) : '';
        $old['placements'] = ThirdPartyGateway::normalizePlacements(is_array($_POST['placements'] ?? null) ? $_POST['placements'] : []);
        $old['lead_form_custom_questions'] = is_scalar($_POST['lead_form_custom_questions'] ?? null)
            ? mb_substr(trim((string)$_POST['lead_form_custom_questions']), 0, 1000) : '';
        if ((float)$old['bid_amount'] < 0 || (float)$old['roas_average_floor'] < 0) {
            $errors[] = 'Bid amount and ROAS floor cannot be negative.';
        }
        if ($old['start_date'] !== '' && $old['end_date'] !== '' && strtotime($old['end_date']) < strtotime($old['start_date'])) {
            $errors[] = 'The end date cannot be before the start date.';
        }
        $old['media_url']       = trim($_POST['existing_media_url'] ?? '');
        $old['media_type']      = trim($_POST['selected_media_type'] ?? 'image');

        // Multi-network dispatch targets (same direct-API engine the posts use).
        $reqPlatforms = array_values(array_unique(array_filter(array_map(
            fn($p) => strtolower(trim((string)$p)),
            (array)($_POST['platforms'] ?? [])
        ), fn($p) => $p !== '')));
        $validDispatch = array_keys($dispatchPlatforms);
        $reqPlatforms  = array_values(array_intersect($reqPlatforms, $validDispatch));

        if (count($reqPlatforms) === 0) $errors[] = 'Select one connected advertising network.';
        if (count($reqPlatforms) > 1) $errors[] = 'Choose one network per campaign. Create separate campaigns for additional networks.';
        if ($old['campaign_name'] === '') $errors[] = 'Campaign name is required.';
        if ($old['objective'] === '') $errors[] = 'Please select an objective.';
        if (!is_numeric($old['budget_amount']) || (float)$old['budget_amount'] <= 0) $errors[] = 'Please enter a valid budget amount.';
        if (!RateSheet::isValidBudgetType($old['budget_type'])) $errors[] = 'Choose a valid budget structure (daily or lifetime).';

        // Timeline: how many days the committed money is paced over. Any of
        // the published options is valid; the number of leads the budget buys
        // is rate-driven (money ÷ ₦/lead), the timeline only sets daily spend.
        $campaignDays = (int)$old['campaign_days'];
        if (!in_array($campaignDays, RateSheet::durationOptions(), true)) {
            $campaignDays = 30;
        }
        $old['campaign_days'] = (string)$campaignDays;
        if ($old['headline'] === '') $errors[] = 'Headline is required.';
        if ($old['primary_text'] === '') $errors[] = 'Primary text is required.';
        // Destination rules (URL / phone / lead form) are validated together
        // with the selected network below — AdDestination::validate().
        if (strlen($old['wa_message_template_id']) > 255) {
            $errors[] = 'The WhatsApp message template ID must be 255 characters or fewer.';
        }

        $selectedPlatform = $reqPlatforms[0] ?? '';
        $accountPlatformNames = $networkAccountNames[$selectedPlatform] ?? [];
        $campaignAccount = null;
        foreach ($connections as $connection) {
            if (in_array(strtolower((string)$connection['platform_name']), $accountPlatformNames, true)) {
                $campaignAccount = $connection;
                break;
            }
        }
        if ($selectedPlatform !== '' && $campaignAccount === null) {
            $errors[] = $selectedPlatform === 'whatsapp'
                ? 'Connect a verified Meta ad account before launching Click-to-WhatsApp ads.'
                : 'Connect a verified ' . ($dispatchPlatforms[$selectedPlatform]['label'] ?? $selectedPlatform) . ' ad account before launching.';
        }

        // Pre-flight policy scan (audit F): text-only PolicyScanner runs
        // BEFORE any debit/enqueue; a non-compliant score (<70) blocks the
        // launch with the scanner's own messages. Scanner infra failures
        // are logged and do not block (the gateway's own /validations
        // pre-flight still runs at launch in the worker).
        if ($old['headline'] !== '' || $old['primary_text'] !== '') {
            try {
                require_once __DIR__ . '/modules/policy_scanner.php';
                $scan = PolicyScanner::scan(
                    trim($old['headline'] . "\n" . $old['primary_text']),
                    ($old['media_url'] ?? '') !== '' && filter_var($old['media_url'], FILTER_VALIDATE_URL) ? $old['media_url'] : null,
                    $selectedPlatform !== '' ? $selectedPlatform : 'meta'
                );
                try {
                    PolicyScanner::logScan($userId, null, null, (int)$scan['score'], (array)$scan['issues']);
                } catch (\Throwable $logErr) {
                    error_log('PolicyScanner logScan skipped: ' . $logErr->getMessage());
                }
                if (empty($scan['compliant'])) {
                    foreach ((array)$scan['issues'] as $issue) {
                        $errors[] = 'Policy check (' . (int)$scan['score'] . '/100): ' . (string)($issue['message'] ?? 'content issue');
                    }
                    if (($scan['issues'] ?? []) === []) {
                        $errors[] = 'Policy check scored ' . (int)$scan['score'] . '/100 — please revise the copy before launching.';
                    }
                }
            } catch (\Throwable $scanErr) {
                error_log('PolicyScanner unavailable in create-ad: ' . $scanErr->getMessage());
            }
        }

        // Destination contract (Meta destinations: WhatsApp / Messenger /
        // Instagram Direct / call / lead form vs plain website).
        if ($selectedPlatform !== '') {
            foreach (AdDestination::validate($old['destination_type'], $selectedPlatform, $old) as $destErr) {
                $errors[] = $destErr;
            }
        }

        // Budget is entered and stored in ₦ — the platform currency is NGN
        // end-to-end (the ad gateway receives its own currency only at
        // dispatch time). The wallet debit is the campaign's committed
        // budget: a daily budget commits daily × chosen timeline days, a
        // lifetime budget commits its full amount. Campaigns auto-stop when
        // the commitment is spent, and topping up extends the run.
        $budgetAmount = round((float)($old['budget_amount'] ?? 0), 2);
        $estimatedCost = RateSheet::committedCampaignCost(
            $budgetAmount,
            RateSheet::normalizeBudgetType($old['budget_type']),
            $campaignDays
        );

        // The network rejects campaigns below its minimum spend (≈$1), so the
        // floor is enforced HERE — server-side — instead of letting a tiny
        // naira budget become a $10/day campaign at the gateway.
        $minimumBudget = RateSheet::minimumDailyBudgetNgn();
        if ($budgetAmount > 0 && $budgetAmount < $minimumBudget) {
            $errors[] = 'The budget must be at least ' . price_ngn_fmt($minimumBudget)
                . ' — the ad network does not accept campaigns below that.';
        }

        if (empty($errors)) {
            if ($adCredits < $estimatedCost) {
                $errors[] = 'Insufficient ad credits. You need ' . price_ngn_fmt($estimatedCost) . ' but have ' . price_ngn_fmt($adCredits) . '. Please top up your wallet.';
            } else {
                $creativePath = $old['media_url'] ?: null;

                // Handle file upload override — project-standard validation
                // (size ceiling + MIME + extension) via includes/security.php.
                if (!empty($_FILES['creative']['tmp_name']) && $_FILES['creative']['error'] !== UPLOAD_ERR_NO_FILE) {
                    $upErr = validate_upload(
                        $_FILES['creative'],
                        ['jpg', 'jpeg', 'png', 'gif', 'webp', 'mp4', 'mov'],
                        ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/quicktime'],
                        50 * 1024 * 1024
                    );
                    if ($upErr !== null) {
                        $errors[] = $upErr;
                    } else {
                        $ext = strtolower(pathinfo($_FILES['creative']['name'], PATHINFO_EXTENSION));
                        $stored = store_upload($_FILES['creative'], 'uploads/creatives/' . date('Y/m'), $ext);
                        if ($stored === null) {
                            $errors[] = 'Could not store the uploaded creative — try again.';
                        } else {
                            $creativePath = $stored;
                        }
                    }
                }

                // Conversation ads and lead-form ads never run without a
                // creative — Meta rejects them at the gateway otherwise.
                $needsCreative = in_array('whatsapp', $reqPlatforms, true)
                    || AdDestination::isMessaging($old['destination_type'])
                    || $old['destination_type'] === 'lead_form';
                if ($needsCreative && empty($creativePath)) {
                    $errors[] = $old['destination_type'] === 'lead_form'
                        ? 'Lead-form ads require an uploaded image or video creative.'
                        : (in_array('whatsapp', $reqPlatforms, true) && !AdDestination::isMessaging($old['destination_type'])
                            ? 'Click-to-WhatsApp ads require an uploaded image or video creative.'
                            : 'Messaging and call ads require an uploaded image or video creative.');
                }

                if (empty($errors)) {
                    try {
                        db()->query("BEGIN");

                        // The debit is CONDITIONAL: the wallet is debited by
                        // the committed amount only when the balance still
                        // covers it. Writing a previously-read absolute
                        // balance would let two concurrent launches both
                        // succeed while only one charge survived (and would
                        // overwrite a concurrent top-up).
                        $affected = db()->query(
                            "UPDATE users
                                SET ad_credits = ad_credits - ?
                              WHERE id = ? AND ad_credits >= ?",
                            [$estimatedCost, $userId, $estimatedCost]
                        )->rowCount();
                        if ($affected < 1) {
                            throw new \RuntimeException('insufficient ad credits');
                        }

                        $budgetType = RateSheet::normalizeBudgetType($old['budget_type']);
                        // One definition of the commitment + pacing record (the
                        // launcher, the API, the edit page and the worker all
                        // use it), so the wallet debit, the gateway pacing and
                        // the expiry pass can never disagree.
                        $targetingSpec = array_merge([
                            'age_min'   => (int)$old['age_min'],
                            'age_max'   => (int)$old['age_max'],
                            'geo'       => $old['geo'],
                            'interests' => $old['interests'],
                        ], RateSheet::commitmentSpec(
                            $budgetAmount,
                            $budgetType,
                            $campaignDays,
                            null,
                            $estimatedCost
                        ));
                        if (($reqPlatforms[0] ?? '') === 'whatsapp' && $old['wa_message_template_id'] !== '') {
                            $targetingSpec['wa_message_template_id'] = $old['wa_message_template_id'];
                        }
                        // Meta destination block (messaging / call / lead
                        // form) — website destinations store nothing.
                        foreach (AdDestination::specBlock($old['destination_type'], $old) as $destKey => $destValue) {
                            $targetingSpec[$destKey] = $destValue;
                        }
                        // Custom lead-form questions (one label per line):
                        // appended as {label} entries; the gateway derives
                        // the CUSTOM key and sends key+label.
                        if (($targetingSpec['destination_type'] ?? '') === 'lead_form' && trim((string)$old['lead_form_custom_questions']) !== '') {
                            $custom = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', (string)$old['lead_form_custom_questions']) ?: [])));
                            if ($custom !== []) {
                                $targetingSpec['lead_form']['questions'] = array_merge(
                                    (array)($targetingSpec['lead_form']['questions'] ?? []),
                                    array_map(static fn (string $label): array => ['label' => mb_substr($label, 0, 120)], array_slice($custom, 0, 10))
                                );
                            }
                        }
                        // CTA button + UTM tags ride the spec; the launch
                        // worker normalizes the CTA and applies the UTM
                        // parameters to the destination URL at dispatch.
                        $targetingSpec['call_to_action'] = $old['call_to_action'];
                        if ($old['bid_strategy'] !== '') {
                            $targetingSpec['bid_strategy'] = $old['bid_strategy'];
                        }
                        if ((float)($old['bid_amount'] ?? 0) > 0) {
                            $targetingSpec['bid_amount'] = (float)$old['bid_amount'];
                        }
                        if ((float)($old['roas_average_floor'] ?? 0) > 0) {
                            $targetingSpec['roas_average_floor'] = (float)$old['roas_average_floor'];
                        }
                        if ($old['start_date'] !== '') {
                            $targetingSpec['start_date'] = $old['start_date'];
                        }
                        if ($old['end_date'] !== '') {
                            $targetingSpec['end_date'] = $old['end_date'];
                        }
                        if ($old['placements'] !== []) {
                            $targetingSpec['placements'] = $old['placements'];
                        }
                        $utmBlock = AdDestination::utmParams($old);
                        if ($utmBlock !== []) {
                            $targetingSpec['utm'] = $utmBlock;
                        }
                        // The exact wallet debit for THIS campaign (₦) — the
                        // launch worker refunds it (once) if the ad network
                        // permanently rejects the launch.
                        $targetingSpec['launch_fee_ngn'] = $estimatedCost;
                        $campaignId = db()->insert('ad_campaigns', [
                            'user_id'            => $userId,
                            'campaign_name'      => $old['campaign_name'],
                            'campaign_type'      => $reqPlatforms[0] ?? 'meta',
                            'objective'          => $old['objective'],
                            'budget_type'        => $budgetType,
                            'budget_amount'      => $budgetAmount,
                            'targeting_spec'     => json_encode($targetingSpec),
                            'headline'           => $old['headline'],
                            'primary_text'       => $old['primary_text'],
                            'destination_url'    => $old['destination_url'],
                            'creative_media_url' => $creativePath,
                            'status'             => 'pending',
                            'autopilot_enabled'  => (($old['execution_mode'] ?? 'autopilot') === 'autopilot' ? 1 : 0),
                            'execution_mode'     => (($old['execution_mode'] ?? 'autopilot') === 'copilot' ? 'copilot' : 'autopilot')
                        ]);

                        db()->insert('transactions', [
                            'user_id'     => $userId,
                            'gateway'     => 'wallet',
                            'type'        => 'ad_campaign_fee',
                            'amount'      => $estimatedCost,
                            // The wallet is NGN-native: the debit above is
                            // naira, so the ledger row must say so. Labelling
                            // it USD made every invoice and refund read the
                            // amount as dollars.
                            'currency'    => 'NGN',
                            'status'      => 'successful',
                        ]);

                        // ── Launch Ad Campaign ASYNCHRONOUSLY via the Zernio Queue ──
                        // The local row stays 'pending' and no external API call
                        // happens in this request; cron/queue_worker.php performs
                        // the Zernio launch out-of-band and flips the status to
                        // 'active' only when the gateway confirms the launch.
                        //
                        // The queue row is inserted INSIDE the same transaction
                        // as the wallet debit: when the queue is unavailable the
                        // whole thing rolls back, so no money is ever taken for
                        // a campaign that could not be queued (and no job exists
                        // that would launch it later).
                        $adAccountId = (string)($campaignAccount['external_account_id'] ?? '');
                        if (!class_exists('AsyncQueue')) {
                            require_once __DIR__ . '/modules/AsyncQueue.php';
                        }
                        $jobId = AsyncQueue::push($userId, 'zernio_launch_ad', [
                            'internal_campaign_id' => $campaignId,
                            'ad_account_id'        => $adAccountId,
                            'platforms'            => $reqPlatforms,
                        ], null, 'campaign:' . $campaignId);

                        if ($jobId <= 0) {
                            throw new \RuntimeException('queue-unavailable');
                        }

                        // Persist dispatch telemetry (queued state — Zernio ids are
                        // recorded only from the worker's confirmed gateway answer)
                        try {
                            $spec = json_decode((string)db()->fetchOne("SELECT targeting_spec FROM ad_campaigns WHERE id = ?", [$campaignId])['targeting_spec'] ?? '{}', true) ?: [];
                            $spec['platforms'] = $reqPlatforms;
                            $spec['gateway']   = 'zernio';
                            $spec['queued_job_id'] = $jobId;
                            db()->update('ad_campaigns', ['targeting_spec' => json_encode($spec)], 'id = ?', [$campaignId]);
                        } catch (\Throwable $sErr) {
                            error_log('Ad spec log failed: ' . $sErr->getMessage());
                        }

                        db()->query("COMMIT");

                        $okLabels = array_map(fn($p) => $dispatchPlatforms[$p]['label'] ?? ucfirst($p), $reqPlatforms);
                        set_flash('success', "🚀 Ad Campaign '{$old['campaign_name']}' queued for launch via the Zernio Ad Engine across: " . implode(', ', $okLabels) . ". Background workers are provisioning it now — status becomes active on Zernio confirmation (job #{$jobId}).");

                        // Email-first: confirm the queue hand-off now, the
                        // live/failure verdict arrives from the worker.
                        try {
                            require_once __DIR__ . '/modules/notifier.php';
                            Notifier::user($userId, 'ad_launched', [
                                'campaign_name' => (string)$old['campaign_name'],
                                'platforms'     => implode(', ', $okLabels),
                                'budget'        => number_format((float)($old['budget_amount'] ?? 0), 2),
                                'objective'     => (string)($old['objective'] ?? 'conversions'),
                                'link'          => BASE_URL . '/dashboard#campaigns',
                            ]);
                        } catch (\Throwable $mailErr) {
                            error_log('Ad-queued email failed: ' . $mailErr->getMessage());
                        }

                        redirect(url('create-ad') . '?launched=1');

                    } catch (\Throwable $e) {
                        try {
                            db()->query("ROLLBACK");
                        } catch (\Throwable $ignoreRollback) {
                            // No open transaction (the work was already committed).
                        }
                        error_log("Create ad failed: " . $e->getMessage());
                        if ($e->getMessage() === 'queue-unavailable') {
                            $errors[] = 'The background queue is unavailable, so the campaign was not created. No ad credits were taken.';
                        } elseif ($e->getMessage() === 'insufficient ad credits') {
                            $errors[] = 'Insufficient ad credits. You need ' . price_ngn_fmt($estimatedCost)
                                . ' to run this campaign — your wallet did not cover it, so nothing was charged.';
                        } else {
                            $errors[] = 'Failed to create campaign: ' . $e->getMessage();
                        }
                    }
                }
            }
        }
    }
}

$estimatedCost = RateSheet::committedCampaignCost(
    (float)$old['budget_amount'],
    RateSheet::normalizeBudgetType($old['budget_type']),
    max(1, (int)$old['campaign_days'])
);

// Rate-sheet projection for the initial render: how many leads the committed
// budget buys at the published per-1k-leads rate. Every number comes from
// modules/rate_sheet.php — never a hardcoded copy.
$rateProjection = RateSheet::projectionForDuration(
    $estimatedCost,
    max(1, (int)$old['campaign_days']),
    'campaign'
);

require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header d-flex align-items-center justify-content-between flex-wrap gap-3 mb-4">
        <div>
            <h1 class="page-title mb-1">
                <i class="ph-bold ph-rocket-launch text-accent me-2"></i> Launch Real-Time Ad Campaign
            </h1>
            <p class="page-subtitle mb-0">Configure targeting and budget, attach your image or video creative, and watch it render live in the multi-platform smartphone preview.</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <a href="<?= url('dashboard') ?>" class="btn btn-outline-dark btn-sm rounded-pill px-3">
                <i class="ph ph-arrow-left me-1"></i> Dashboard
            </a>
        </div>
    </div>

    <?php if (!empty($winnerHandoff)): ?>
        <div class="alert alert-success bg-success bg-opacity-10 border border-success border-opacity-25 rounded-4 p-3 mb-4">
            <i class="ph ph-trophy"></i> Organic Winner handoff loaded from your published post #<?= (int)$winnerHandoff['id'] ?> on <?= e(ucfirst((string)$winnerHandoff['platform'])) ?> — copy, media<?= $old['media_type'] === 'video' ? ' (video detected)' : '' ?> and network are prefilled below. Review everything, set your budget, then launch; nothing has been queued yet.
        </div>
    <?php endif; ?>

    <?php if (!empty($errors)): ?>
        <div class="alert alert-danger bg-danger bg-opacity-10 border border-danger border-opacity-25 text-danger rounded-4 p-3 mb-4">
            <ul class="mb-0 ps-3">
                <?php foreach ($errors as $err): ?>
                    <li><?= e($err) ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- Form Column (Left) -->
        <div class="col-xl-7 col-lg-7">
            <div class="card-dark p-4 rounded-4" style="background:var(--surface-card, #141416) !important; border:1px solid var(--border, #26262b) !important;">
                <form method="POST" action="<?= url('create-ad') ?>" enctype="multipart/form-data" id="adForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="existing_media_url" id="inp_existing_media_url" value="<?= e($old['media_url']) ?>">
                    <input type="hidden" name="selected_media_type" id="inp_selected_media_type" value="<?= e($old['media_type']) ?>">

                    <!-- Platform Selector (Zernio Ad Gateway) -->
                    <div style="margin-bottom:28px;">
                        <label class="form-label fw-bold text-white mb-2" style="font-size:14px;">1. Advertising Networks <span style="font-weight:500;color:var(--blue);font-size:12px;">(managed &amp; orchestrated via Zernio Ad Engine)</span></label>
                        <div style="display:flex;flex-wrap:wrap;gap:10px;">
                            <?php foreach ($dispatchPlatforms as $pId => $pInfo):
                                $accountPlatformNames = $networkAccountNames[$pId] ?? [$pId];
                                $isConnected = count(array_intersect($accountPlatformNames, $connectedPlatforms)) > 0;
                                $connectPlatform = $pId === 'whatsapp' ? 'meta' : $pId;
                                $connectLabel = $pId === 'whatsapp' ? 'Connect Meta account' : '(Connect)';
                            ?>
                            <label class="ad-net-chip" data-net="<?= e($pId) ?>" style="display:flex;align-items:center;gap:8px;padding:11px 14px;border-radius:12px;cursor:pointer;border:1px solid rgba(255,255,255,0.10);background:var(--bg, #0e0e10);transition:all 0.2s;user-select:none;">
                                <input type="checkbox" name="platforms[]" value="<?= e($pId) ?>" <?= $pId === 'meta' ? 'checked' : '' ?> style="display:none;" onchange="toggleNetChip(this)">
                                <i class="ph <?= $pInfo['icon'] ?>" style="font-size:19px;color:<?= $pInfo['color'] ?>;"></i>
                                <span style="color:#fff;font-weight:600;font-size:12.5px;"><?= e($pInfo['label']) ?></span>
                                <?php if ($isConnected): ?>
                                    <span class="badge bg-success bg-opacity-25 text-success font-size-10 px-2 py-1 rounded-pill">Zernio Linked</span>
                                <?php else: ?>
                                    <a href="<?= e(url('dashboard')) ?>?action=connect_zernio&platform=<?= e($connectPlatform) ?>" onclick="event.stopPropagation();" class="font-size-10 text-decoration-none" style="color:var(--blue);" title="Connect ad account via Zernio"><?= e($connectLabel) ?></a>
                                <?php endif; ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div style="font-size:11.5px;color:var(--fg3);margin-top:8px;">
                            <i class="ph-bold ph-shield-check text-info me-1"></i> Choose one network per campaign. WhatsApp ads use Zernio's Meta Click-to-WhatsApp endpoint and require a connected Meta account.
                        </div>
                    </div>

                    <!-- Campaign Name & Objective -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-7">
                            <label for="campaign_name" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Campaign Name</label>
                            <input type="text" id="campaign_name" name="campaign_name" class="form-control" value="<?= e($old['campaign_name'] ?: 'Summer Scale Campaign') ?>" required placeholder="e.g. Summer Growth Campaign 2026" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                        </div>
                        <div class="col-md-5">
                            <label for="objective" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Objective</label>
                            <select id="objective" name="objective" class="form-select" required style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                                <option value="traffic" <?= $old['objective'] === 'traffic' ? 'selected' : '' ?>>Website Traffic</option>
                                <option value="leads" <?= $old['objective'] === 'leads' ? 'selected' : '' ?>>Lead Generation</option>
                                <option value="conversions" <?= $old['objective'] === 'conversions' ? 'selected' : '' ?>>Sales &amp; Conversions</option>
                                <option value="brand_awareness" <?= $old['objective'] === 'brand_awareness' ? 'selected' : '' ?>>Brand Awareness</option>
                                <option value="app_installs" <?= $old['objective'] === 'app_installs' ? 'selected' : '' ?>>App Installs</option>
                            </select>
                        </div>
                    </div>

                    <!-- Budget & Estimated Cost -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-4">
                            <label for="budget_type" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Budget Structure</label>
                            <select id="budget_type" name="budget_type" class="form-select" onchange="updateEstimate()" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                                <option value="daily" <?= $old['budget_type'] === 'daily' ? 'selected' : '' ?>>Daily budget</option>
                                <option value="lifetime" <?= $old['budget_type'] === 'lifetime' ? 'selected' : '' ?>>Lifetime budget</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label for="budget_amount" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Budget Amount (₦ NGN)</label>
                            <input type="number" id="budget_amount" name="budget_amount" step="1" min="1500" class="form-control" value="<?= e($old['budget_amount']) ?>" required placeholder="15000" oninput="updateEstimate()" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                        </div>
                        <div class="col-md-4">
                            <label for="campaign_days" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Timeline (how long the money lasts)</label>
                            <select id="campaign_days" name="campaign_days" class="form-select" onchange="updateEstimate()" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                                <?php foreach (RateSheet::durationOptions() as $daysOption): ?>
                                    <option value="<?= $daysOption ?>" <?= (int)$old['campaign_days'] === $daysOption ? 'selected' : '' ?>>
                                        <?= $daysOption === 1 ? '1 day' : $daysOption . ' days' ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <!-- Pilot mode (audit D): autopilot acts directly; copilot proposes for approval -->
                    <div class="mb-4">
                        <label for="execution_mode" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Automation mode</label>
                        <select id="execution_mode" name="execution_mode" class="form-select" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                            <option value="autopilot" <?= ($old['execution_mode'] ?? 'autopilot') !== 'copilot' ? 'selected' : '' ?>>Autopilot — AI pauses/scales automatically within your guardrails</option>
                            <option value="copilot" <?= ($old['execution_mode'] ?? '') === 'copilot' ? 'selected' : '' ?>>Copilot (approve-first) — AI proposes pauses/budget moves; you approve each one</option>
                        </select>
                        <span style="font-size:11px;color:var(--fg3);display:block;margin-top:6px;">Copilot campaigns are never mutated automatically: every proposed pause or budget increase waits for your 1-click approval on the dashboard.</span>
                    </div>

                    <!-- Bidding, flight window & placements (documented V2 fields) -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <label for="bid_strategy" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Bid Strategy <span class="text-white-50">(optional)</span></label>
                            <select id="bid_strategy" name="bid_strategy" class="form-select" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                                <option value="">Automatic (network default)</option>
                                <?php foreach (ThirdPartyGateway::BID_STRATEGIES as $bs): ?>
                                <option value="<?= e($bs) ?>" <?= ($old['bid_strategy'] ?? '') === $bs ? 'selected' : '' ?>><?= e(ucwords(strtolower(str_replace('_', ' ', $bs)))) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label for="bid_amount" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Bid / Cost Cap <span class="text-white-50">(ad-account currency)</span></label>
                            <input type="number" id="bid_amount" name="bid_amount" step="0.01" min="0" class="form-control" value="<?= e((string)$old['bid_amount']) ?>" placeholder="e.g. 5.00" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label for="start_date" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Start Date <span class="text-white-50">(optional)</span></label>
                            <input type="datetime-local" id="start_date" name="start_date" class="form-control" value="<?= e((string)$old['start_date']) ?>" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                        </div>
                        <div class="col-md-3">
                            <label for="end_date" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">End Date <span class="text-white-50">(optional)</span></label>
                            <input type="datetime-local" id="end_date" name="end_date" class="form-control" value="<?= e((string)$old['end_date']) ?>" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:10px 14px;">
                        </div>
                        <div class="col-12">
                            <span class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Placements <span class="text-white-50">(Meta only — leave all unchecked for automatic placements)</span></span>
                            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:6px;">
                                <?php
                                $placementOptions = [
                                    'publisherPlatforms' => ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'threads' => 'Threads', 'messenger' => 'Messenger', 'audience_network' => 'Audience Network', 'whatsapp' => 'WhatsApp'],
                                ];
                                foreach ($placementOptions['publisherPlatforms'] as $pKey => $pLabel):
                                    $pChecked = in_array($pKey, (array)($old['placements']['publisherPlatforms'] ?? []), true);
                                ?>
                                <label style="display:flex;align-items:center;gap:6px;padding:8px 12px;border-radius:8px;cursor:pointer;border:1px solid rgba(255,255,255,0.10);background:var(--bg, #0e0e10);font-size:12.5px;color:#fff;font-weight:600;">
                                    <input type="checkbox" name="placements[publisherPlatforms][]" value="<?= e($pKey) ?>" <?= $pChecked ? 'checked' : '' ?> style="accent-color:var(--accent);">
                                    <?= e($pLabel) ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                            <span style="font-size:11px;color:var(--fg3);display:block;margin-top:6px;">ROAS floor for MIN_ROAS bidding: <input type="number" name="roas_average_floor" step="0.1" min="0" value="<?= e((string)$old['roas_average_floor']) ?>" placeholder="e.g. 2.0" style="width:110px;background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;border-radius:6px;padding:4px 8px;"> (multiplier: 2.0 = 2× return)</span>
                        </div>
                    </div>

                    <!-- Targeting Details -->
                    <div style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.06);border-radius:12px;padding:18px;margin-bottom:28px;">
                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                            <label class="form-label mb-0" style="font-weight:700;color:#fff;font-size:13px;">
                                <i class="ph-bold ph-users text-accent me-1"></i> Audience &amp; Geographic Targeting
                            </label>
                            <?php if (!empty($userAudiences)): ?>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="text-white-50 font-size-11">Load Saved:</span>
                                    <select id="sel_saved_audience" class="form-select form-select-sm py-1 px-2 font-size-11" style="background:var(--surface-card, #141416);border:1px solid rgba(255,255,255,0.15);color:#fff;width:auto;" onchange="applySavedAudience(this)">
                                        <option value="">-- Pick Saved Segment --</option>
                                        <?php foreach ($userAudiences as $seg): ?>
                                            <option value="<?= e($seg['criteria'] ?? '') ?>"><?= e($seg['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                            <?php else: ?>
                                <a href="<?= url('audience-builder') ?>" target="_blank" class="font-size-11 text-accent text-decoration-none">+ Build Saved Segments</a>
                            <?php endif; ?>
                        </div>
                        <div class="row g-3">
                            <div class="col-md-3">
                                <label class="form-label" style="font-size:11px;color:var(--fg3);">Min Age</label>
                                <input type="number" id="age_min" name="age_min" min="13" max="65" class="form-control" value="<?= e($old['age_min']) ?>" style="background:var(--surface-card, #141416);border:1px solid rgba(255,255,255,0.08);color:#fff;">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label" style="font-size:11px;color:var(--fg3);">Max Age</label>
                                <input type="number" id="age_max" name="age_max" min="13" max="65" class="form-control" value="<?= e($old['age_max']) ?>" style="background:var(--surface-card, #141416);border:1px solid rgba(255,255,255,0.08);color:#fff;">
                            </div>
                            <div class="col-md-6">
                                <label class="form-label" style="font-size:11px;color:var(--fg3);">Locations</label>
                                <input type="text" id="geo" name="geo" class="form-control" value="<?= e($old['geo']) ?>" placeholder="e.g. United States, United Kingdom" style="background:var(--surface-card, #141416);border:1px solid rgba(255,255,255,0.08);color:#fff;">
                            </div>
                            <div class="col-12">
                                <label class="form-label" style="font-size:11px;color:var(--fg3);">Interests &amp; Keywords</label>
                                <input type="text" id="interests" name="interests" class="form-control" value="<?= e($old['interests']) ?>" placeholder="e.g. E-commerce, Fitness, Real Estate" style="background:var(--surface-card, #141416);border:1px solid rgba(255,255,255,0.08);color:#fff;">
                            </div>
                        </div>
                    </div>

                    <!-- Ad Copy & Creative -->
                    <div style="margin-bottom:18px;">
                        <label class="form-label" style="font-weight:700;color:#fff;font-size:13px;display:block;margin-bottom:8px;">
                            <i class="ph-bold ph-sparkle text-warning me-1"></i> AI Ad Copywriter <span style="font-weight:500;color:var(--fg3);font-size:11px;">(Groq LPU · 1 credit)</span>
                        </label>
                        <div class="d-flex gap-2">
                            <input type="text" id="ai_brief" class="form-control" placeholder="e.g. Cloud-knit running shoes, 40% off first pair, free shipping" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:11px 14px;">
                            <button type="button" id="btn-ai-copy" class="btn btn-sm btn-accent rounded-pill px-3 text-nowrap" onclick="generateAdCopy()" style="font-weight:700;">
                                <i class="ph-bold ph-magic-wand me-1"></i> Write my ad
                            </button>
                        </div>
                        <span style="font-size:11px;color:var(--fg3);display:block;margin-top:6px;">Writes the headline and primary text below — edit anything afterwards.</span>
                    </div>

                    <div style="margin-bottom:24px;">
                        <label for="headline" class="form-label" style="font-weight:700;color:#fff;font-size:13px;">Ad Headline</label>
                        <input type="text" id="headline" name="headline" maxlength="150" class="form-control" value="<?= e($old['headline']) ?>" required placeholder="Grab attention with a powerful headline..." oninput="updateLivePreview()" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                    </div>

                    <div style="margin-bottom:24px;">
                        <label for="primary_text" class="form-label" style="font-weight:700;color:#fff;font-size:13px;">Primary Ad Text / Caption</label>
                        <textarea id="primary_text" name="primary_text" rows="4" class="form-control" required placeholder="Describe your product or offer compellingly..." oninput="updateLivePreview()" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;"><?= e($old['primary_text']) ?></textarea>
                    </div>

                    <!-- Destination (Zernio V2 Meta destinations) -->
                    <div style="margin-bottom:24px;" id="destinationSection">
                        <label class="form-label" style="font-weight:700;color:#fff;font-size:13px;display:block;margin-bottom:8px;">Where should the ad send people?</label>
                        <div style="display:flex;flex-wrap:wrap;gap:8px;" id="destinationChips">
                            <?php foreach (AdDestination::labels() as $dType => $dLabel): ?>
                            <label class="dest-chip" data-dest="<?= e($dType) ?>" style="display:flex;align-items:center;gap:7px;padding:9px 14px;border-radius:10px;cursor:pointer;border:1px solid <?= $old['destination_type'] === $dType ? 'var(--accent)' : 'rgba(255,255,255,0.10)' ?>;background:<?= $old['destination_type'] === $dType ? 'rgba(200,255,0,0.08)' : 'var(--bg, #0e0e10)' ?>;transition:all 0.2s;user-select:none;">
                                <input type="radio" name="destination_type" value="<?= e($dType) ?>" <?= $old['destination_type'] === $dType ? 'checked' : '' ?> style="display:none;" onchange="syncDestinationUI()">
                                <span style="color:#fff;font-weight:600;font-size:12.5px;"><?= e($dLabel) ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>
                        <div id="destinationHint" style="font-size:11.5px;color:var(--fg3);margin-top:8px;"></div>

                        <!-- Website / call / lead-form landing URL -->
                        <div id="destUrlGroup" style="margin-top:14px;">
                            <label for="destination_url" class="form-label" id="destUrlLabel" style="font-weight:600;color:var(--fg);font-size:13px;">Destination Landing Page URL</label>
                            <input type="url" id="destination_url" name="destination_url" class="form-control" value="<?= e($old['destination_url']) ?>" placeholder="https://yourwebsite.com/offer" oninput="updateLivePreview()" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                        </div>

                        <!-- CTA button + UTM tags (applied to the landing URL at dispatch) -->
                        <div class="row g-3" style="margin-top:2px;">
                            <div class="col-md-4">
                                <label for="call_to_action" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Button (CTA)</label>
                                <select id="call_to_action" name="call_to_action" class="form-control" onchange="updateLivePreview()" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                                    <?php foreach (AdDestination::CTAS as $ctaKey => $ctaLabel): ?>
                                    <option value="<?= e($ctaKey) ?>" <?= $old['call_to_action'] === $ctaKey ? 'selected' : '' ?>><?= e($ctaLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label for="utm_source" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">UTM Source <span class="text-white-50">(optional)</span></label>
                                <input type="text" id="utm_source" name="utm_source" maxlength="100" class="form-control" value="<?= e($old['utm_source']) ?>" placeholder="e.g. facebook" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                            </div>
                            <div class="col-md-4">
                                <label for="utm_medium" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">UTM Medium <span class="text-white-50">(optional)</span></label>
                                <input type="text" id="utm_medium" name="utm_medium" maxlength="100" class="form-control" value="<?= e($old['utm_medium']) ?>" placeholder="e.g. cpc" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                            </div>
                            <div class="col-12">
                                <label for="utm_campaign" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">UTM Campaign <span class="text-white-50">(optional — appended to the landing URL so your analytics can attribute this ad)</span></label>
                                <input type="text" id="utm_campaign" name="utm_campaign" maxlength="100" class="form-control" value="<?= e($old['utm_campaign']) ?>" placeholder="e.g. summer-launch" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                            </div>
                        </div>

                        <!-- Messaging welcome message (WhatsApp / Messenger / IG Direct) -->
                        <div id="destMessagingGroup" style="margin-top:14px;<?= AdDestination::isMessaging($old['destination_type']) ? '' : 'display:none;' ?>">
                            <label for="welcome_message" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Welcome Message <span class="text-white-50">(shown when the chat opens)</span></label>
                            <textarea id="welcome_message" name="welcome_message" rows="2" maxlength="500" class="form-control" placeholder="Hi! Thanks for reaching out — what can we help you with?" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;"><?= e($old['welcome_message']) ?></textarea>
                        </div>

                        <!-- Phone call -->
                        <div id="destCallGroup" style="margin-top:14px;<?= $old['destination_type'] === 'call' ? '' : 'display:none;' ?>">
                            <label for="phone_number" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Phone Number <span class="text-white-50">(international format, e.g. +15551234567)</span></label>
                            <input type="text" id="phone_number" name="phone_number" class="form-control" value="<?= e($old['phone_number']) ?>" placeholder="+15551234567" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                        </div>

                        <!-- Instant lead form builder -->
                        <div id="destLeadGroup" style="margin-top:14px;<?= $old['destination_type'] === 'lead_form' ? '' : 'display:none;' ?>">
                            <div class="row g-3">
                                <div class="col-md-7">
                                    <label for="lead_form_name" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Lead Form Name</label>
                                    <input type="text" id="lead_form_name" name="lead_form_name" maxlength="200" class="form-control" value="<?= e($old['lead_form_name']) ?>" placeholder="e.g. Demo request form" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                                </div>
                                <div class="col-md-5">
                                    <label for="lead_form_privacy_url" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;">Privacy Policy URL</label>
                                    <input type="url" id="lead_form_privacy_url" name="lead_form_privacy_url" class="form-control" value="<?= e($old['lead_form_privacy_url']) ?>" placeholder="https://yourwebsite.com/privacy" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                                </div>
                                <div class="col-12">
                                    <span class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;display:block;">Questions</span>
                                    <div style="display:flex;flex-wrap:wrap;gap:8px;">
                                        <?php
                                        $questionLabels = ['FULL_NAME' => 'Full name', 'EMAIL' => 'Email', 'PHONE' => 'Phone number'];
                                        foreach ($questionLabels as $qKey => $qLabel): ?>
                                        <label style="display:flex;align-items:center;gap:6px;padding:8px 12px;border-radius:8px;cursor:pointer;border:1px solid rgba(255,255,255,0.10);background:var(--bg, #0e0e10);font-size:12.5px;color:#fff;font-weight:600;">
                                            <input type="checkbox" name="lead_form_questions[]" value="<?= e($qKey) ?>" <?= in_array($qKey, $old['lead_form_questions'], true) ? 'checked' : '' ?> style="accent-color:var(--accent);">
                                            <?= e($qLabel) ?>
                                        </label>
                                        <?php endforeach; ?>
                                    </div>
                                    <span style="font-size:11px;color:var(--fg3);display:block;margin-top:6px;">Leads are collected inside Meta — people never leave the feed. Submissions appear in your Leads inbox once the campaign is live.</span>
                                    <label for="lead_form_custom_questions" class="form-label" style="font-weight:600;color:var(--fg);font-size:13px;margin-top:14px;">Custom Questions <span class="text-white-50">(one per line, optional — max 10)</span></label>
                                    <textarea id="lead_form_custom_questions" name="lead_form_custom_questions" rows="3" maxlength="1000" class="form-control" placeholder="e.g. What is your monthly ad budget?&#10;Which city are you based in?" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;"><?= e((string)($old['lead_form_custom_questions'] ?? '')) ?></textarea>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- WhatsApp template (Click-to-WhatsApp network only) -->
                    <div style="margin-bottom:24px;" id="waTemplateGroup">
                        <div class="alert alert-info" style="font-size:13px;margin:0">
                            Zernio V2 Click-to-WhatsApp ads open the chat with your welcome message (set in the destination block above) — the messaging-ads endpoint has no template-id field, so this field is kept for your records only and is <strong>not</strong> sent to WhatsApp. Manage real WhatsApp message templates for outbound messaging in the WhatsApp channel section (templates are created via Zernio <code>POST /channels/whatsapp/{accountId}/templates</code>).
                        </div>
                        <label for="wa_message_template_id" class="form-label" style="font-weight:700;color:#fff;font-size:13px;margin-top:12px;">WhatsApp Message Template ID <span class="text-white-50">(record only — not sent to the ad network)</span></label>
                        <input type="text" id="wa_message_template_id" name="wa_message_template_id" maxlength="255" class="form-control" value="<?= e($old['wa_message_template_id']) ?>" placeholder="Reference only — the ad opens with your welcome message instead" style="background:var(--bg, #0e0e10);border:1px solid rgba(255,255,255,0.12);color:#fff;padding:12px 16px;">
                    </div>

                    <!-- Creative Media Selector (direct upload) -->
                    <div style="margin-bottom:28px;">
                        <div class="d-flex align-items-center justify-content-between mb-2">
                            <label class="form-label mb-0" style="font-weight:700;color:#fff;font-size:13px;">Creative Media (Image or Video)</label>
                        </div>
                        
                        <div id="selectedCreativeCard" class="p-3 rounded-3 mb-2" style="background:var(--bg, #0e0e10);border:1px solid rgba(200,255,0,0.3);<?= empty($old['media_url']) ? 'display:none;' : '' ?>">
                            <div class="d-flex align-items-center justify-content-between">
                                <div class="d-flex align-items-center gap-3">
                                    <div class="rounded-2 overflow-hidden bg-black" style="width:54px;height:54px;">
                                        <img id="selMediaThumb" src="<?= BASE_URL ?>/<?= e($old['media_thumb'] ?: 'assets/images/thumbs/about-five-img1.png') ?>" class="w-100 h-100 object-fit-cover">
                                    </div>
                                    <div>
                                        <div class="text-white fw-bold font-size-13" id="selMediaTitle">Selected: <?= e(ucfirst($old['media_type'])) ?> Asset</div>
                                        <div class="text-white-50 font-size-11" id="selMediaUrlText"><?= e($old['media_url']) ?></div>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-sm btn-outline-danger rounded-circle p-1" onclick="clearSelectedCreative()" title="Remove">
                                    <i class="ph ph-x"></i>
                                </button>
                            </div>
                        </div>

                        <div id="creativeDropzone" style="border:2px dashed rgba(255,255,255,0.15);border-radius:12px;padding:20px;text-align:center;background:var(--bg, #0e0e10);cursor:pointer;position:relative;" onclick="document.getElementById('creative').click()">
                            <i class="ph ph-upload-simple" style="font-size:28px;color:var(--accent);margin-bottom:6px;"></i>
                            <div style="font-weight:600;color:#fff;font-size:13.5px;">Or Upload New File From Device</div>
                            <span style="font-size:11.5px;color:var(--fg3);">JPG, PNG, WebP, GIF, MP4, MOV (Max 50MB) — click or drag a file here</span>
                            <!-- stopPropagation: the synthetic .click() bubbles back to the
                                 dropzone and would reopen the file dialog in a loop. -->
                            <input type="file" id="creative" name="creative" accept="image/*,video/*" style="display:none;" onclick="event.stopPropagation()" onchange="handleCreativeUpload(this)">
                        </div>
                    </div>

                    <!-- Balance Summary Card -->
                    <div class="money-summary" style="background:rgba(200,255,0,0.06);border:1px solid rgba(200,255,0,0.25);border-radius:12px;padding:18px 24px;margin-bottom:24px;">
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:8px;">
                            <span style="color:var(--fg2);font-size:13px;">Available Ad Credits:</span>
                            <span class="money-num" style="color:#fff;font-weight:700;font-size:15px;"><?= price_ngn_fmt($adCredits) ?></span>
                        </div>
                        <div style="display:flex;align-items:center;justify-content:space-between;">
                            <span style="color:var(--fg2);font-size:13px;">Committed Campaign Cost:</span>
                            <span class="money-num" style="color:var(--accent);font-weight:700;font-size:17px;" id="estCost"><?= price_ngn_fmt($estimatedCost) ?></span>
                        </div>
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-top:6px;">
                            <span style="color:var(--fg2);font-size:12px;">Leads this budget buys <span style="color:var(--fg3);">(projected)</span>:</span>
                            <span class="money-num" style="color:var(--fg);font-weight:600;font-size:12px;" id="estLeads"><?= number_format($rateProjection['leads']) ?> leads</span>
                        </div>
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-top:4px;">
                            <span style="color:var(--fg2);font-size:12px;">Delivery pace <span style="color:var(--fg3);">(projected)</span>:</span>
                            <span class="money-num" style="color:var(--fg);font-weight:600;font-size:12px;" id="estLeadPace"><?= number_format((int)floor($rateProjection['leads'] / max(1, (int)$old['campaign_days']))) ?> leads / day</span>
                        </div>
                        <div style="display:flex;align-items:center;justify-content:space-between;margin-top:4px;">
                            <span style="color:var(--fg2);font-size:12px;">Pacing (<span id="estDaysLabel"><?= (int)$old['campaign_days'] ?></span> days):</span>
                            <span class="money-num" style="color:var(--fg);font-weight:600;font-size:12px;" id="estDaily"><?= price_ngn_fmt($rateProjection['daily_budget_ngn']) ?> / day</span>
                        </div>
                        <div style="font-size:11px;color:var(--fg3);margin-top:8px;line-height:1.5;">
                            <i class="ph-bold ph-info"></i>
                            <?= price_ngn_fmt(RateSheet::ratePer1kLeads('campaign')) ?> per 1,000 leads (self-serve campaign)
                            · <?= price_ngn_fmt(RateSheet::ratePer1kLeads('managed')) ?> per 1,000 leads (Adsbooster-managed ads)
                            · <?= price_ngn_fmt(RateSheet::costPerLead('campaign')) ?> per lead.
                            The campaign keeps running for exactly as long as the committed budget lasts — the timeline only sets daily pacing, topping up extends it.
                        </div>
                    </div>

                    <div class="form-check mb-4">
                        <input class="form-check-input" type="checkbox" name="compliance" id="compliance" required style="cursor:pointer;" checked>
                        <label class="form-check-label" for="compliance" style="color:var(--fg2);font-size:12.5px;cursor:pointer;">
                            I confirm that this ad creative and copy comply with the Advertising Policies of the selected ad network.
                        </label>
                    </div>

                    <button type="submit" class="btn-accent w-100" style="padding:14px;font-size:15px;font-weight:700;border-radius:12px;">
                        <i class="ph ph-rocket me-1"></i> Launch Campaign on Autopilot
                    </button>
                </form>
            </div>
        </div>

        <!-- Live Real-Time Device Mockup Preview Column (Right) -->
        <div class="col-xl-5 col-lg-5">
            <div style="position:sticky;top:90px;">
                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:14px;">
                    <div style="display:flex;align-items:center;gap:8px;">
                        <i class="ph ph-device-mobile" style="font-size:20px;color:var(--accent);"></i>
                        <span style="font-weight:700;color:#fff;font-size:14px;">Real-Time Device Preview</span>
                    </div>
                    <span class="badge-status badge-active" style="font-size:11px;" id="previewNetworkPill"><?= ucfirst($old['platform']) ?> Feed</span>
                </div>

                <!-- Smartphone Mockup Wrapper -->
                <div style="background:var(--bg, #0e0e10);border:3px solid var(--bg3, #1a1a1e);border-radius:36px;box-shadow:0 20px 40px rgba(0,0,0,0.6);padding:14px;max-width:380px;margin:0 auto;position:relative;">
                    <!-- Phone Speaker Notch -->
                    <div style="width:100px;height:4px;background:var(--bg4, #26262b);border-radius:10px;margin:4px auto 14px;"></div>

                    <!-- Screen Inner -->
                    <div style="background:var(--bg2, #121214);border-radius:24px;overflow:hidden;border:1px solid rgba(255,255,255,0.06);">
                        <!-- Ad Header -->
                        <div style="padding:12px 14px;display:flex;align-items:center;justify-content:space-between;border-bottom:1px solid rgba(255,255,255,0.04);">
                            <div style="display:flex;align-items:center;gap:10px;">
                                <div style="width:36px;height:36px;border-radius:50%;background:linear-gradient(135deg, var(--accent), var(--accent2));display:flex;align-items:center;justify-content:center;color:var(--bg, #0e0e10);font-weight:700;font-size:13px;">
                                    <?= strtoupper(substr($userData['full_name'] ?? 'B', 0, 1)) ?>
                                </div>
                                <div>
                                    <div style="font-weight:700;color:#fff;font-size:13px;" id="prevBrandName"><?= htmlspecialchars($userData['full_name'] ?? 'Your Brand') ?></div>
                                    <div style="font-size:10px;color:var(--fg3);display:flex;align-items:center;gap:4px;">
                                        <span>Sponsored</span> • <i class="ph ph-globe" style="font-size:10px;"></i>
                                    </div>
                                </div>
                            </div>
                            <i class="ph ph-dots-three text-muted"></i>
                        </div>

                        <!-- Ad Primary Text -->
                        <div style="padding:10px 14px;font-size:12.5px;color:#f1f5f9;line-height:1.45;" id="prevPrimaryText">
                            <?= htmlspecialchars($old['primary_text']) ?>
                        </div>

                        <!-- Creative Media Container (Image or Video) -->
                        <div id="prevMediaBox" style="width:100%;height:220px;background:var(--bg3, #1a1a1e);display:flex;align-items:center;justify-content:center;overflow:hidden;position:relative;">
                            <?php if (!empty($old['media_url'])): ?>
                            <img id="prevImg" src="<?= e($old['media_url']) ?>" alt="Ad Creative Preview" style="width:100%;height:100%;object-fit:cover;<?= $old['media_type'] === 'image' ? 'display:block;' : 'display:none;' ?>">

                            <video id="prevVideo" src="<?= e($old['media_url']) ?>" poster="<?= e($old['media_thumb']) ?>" controls loop muted style="width:100%;height:100%;object-fit:cover;<?= $old['media_type'] === 'video' ? 'display:block;' : 'display:none;' ?>"></video>
                            <?php else: ?>
                            <img id="prevImg" alt="Ad Creative Preview" style="width:100%;height:100%;object-fit:cover;display:none;">

                            <video id="prevVideo" controls loop muted style="width:100%;height:100%;object-fit:cover;display:none;"></video>
                            <?php endif; ?>

                            <div id="prevPlaceholder" style="text-align:center;padding:20px;color:var(--fg3);<?= !empty($old['media_url']) ? 'display:none;' : '' ?>">
                                <i class="ph ph-image" style="font-size:36px;margin-bottom:6px;display:block;"></i>
                                <span style="font-size:12px;">Live creative preview will render here</span>
                            </div>
                        </div>

                        <!-- Ad CTA Bar -->
                        <div style="padding:12px 14px;background:var(--surface-card, #141416);border-top:1px solid rgba(255,255,255,0.06);display:flex;align-items:center;justify-content:space-between;gap:10px;">
                            <div style="flex:1;min-width:0;">
                                <div style="font-size:10px;color:var(--fg3);text-transform:uppercase;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" id="prevDomain">
                                    ADSBOOSTER.NET
                                </div>
                                <div style="font-weight:700;color:#fff;font-size:13px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" id="prevHeadline">
                                    <?= htmlspecialchars($old['headline']) ?>
                                </div>
                            </div>
                            <button type="button" id="prevCta" class="btn-accent" style="padding:6px 14px;font-size:11.5px;font-weight:700;border-radius:6px;white-space:nowrap;">
                                <?= e(AdDestination::CTAS[$old['call_to_action']] ?? 'Learn more') ?>
                            </button>
                        </div>
                    </div>

                    <!-- Bottom Bar -->
                    <div style="width:120px;height:4px;background:var(--bg4, #26262b);border-radius:10px;margin:14px auto 4px;"></div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
function toggleNetChip(input) {
    const chip = input.closest('.ad-net-chip');
    if (!chip) return;
    chip.style.borderColor = input.checked ? 'var(--accent)' : 'rgba(255,255,255,0.10)';
    chip.style.background  = input.checked ? 'rgba(200,255,0,0.08)' : 'var(--bg, #0e0e10)';

    const pill = document.getElementById('previewNetworkPill');
    if (pill) {
        const names = Array.from(document.querySelectorAll('input[name="platforms[]"]:checked'))
            .map(i => (i.closest('.ad-net-chip')?.querySelector('span')?.textContent || '').trim());
        pill.textContent = names.length ? names.join(' + ') + ' Feed' : 'Multi-Network Feed';
    }
    syncDestinationUI();
}

/* ── Meta destination selector (Zernio V2) ── */
const DEST_HINTS = {
    website:   'Sends viewers to your landing page — available on every network.',
    facebook_page: 'Sends viewers to your Facebook Page instead of a website (Meta only — the campaign runs the page_visits goal).',
    instagram_profile: 'Sends viewers to your Instagram profile (Meta only — the campaign runs the page_visits goal).',
    whatsapp:  'Opens a WhatsApp chat with your Page (Click-to-WhatsApp). Needs a Meta account with a verified WhatsApp Business number.',
    messenger: 'Opens the Page’s Messenger inbox. Needs a connected Meta account.',
    instagram: 'Opens the linked Instagram account’s Direct inbox. Needs a Meta account with a linked Instagram professional profile.',
    call:      'Dials your number from the ad (Call Now). The landing page link is still required by Meta.',
    lead_form: 'Collects leads inside the feed with an instant form — no landing page visit needed, but Meta still requires a landing link on the ad.'
};

function syncDestinationUI() {
    const section = document.getElementById('destinationSection');
    if (!section) return;
    const nets = Array.from(document.querySelectorAll('input[name="platforms[]"]:checked')).map(i => i.value);
    const isMetaNet = nets.includes('meta') || nets.includes('whatsapp');
    const isLinkedin = nets.includes('linkedin');
    const waOnly = nets.includes('whatsapp') && !nets.includes('meta');

    // Destination types each selected network can run — mirrors the server
    // contract (AdDestination::validate): messaging/call/page destinations
    // are Meta-only, instant lead forms run on Meta AND LinkedIn, every
    // other network links to a website.
    let allowed;
    if (waOnly)          allowed = ['whatsapp'];
    else if (isMetaNet)  allowed = ['website', 'facebook_page', 'instagram_profile', 'whatsapp', 'messenger', 'instagram', 'call', 'lead_form'];
    else if (isLinkedin) allowed = ['website', 'lead_form'];
    else                 allowed = ['website'];

    // The WhatsApp network is Click-to-WhatsApp by definition; a type the
    // network cannot run is reset so the server never receives it.
    let type = document.querySelector('input[name="destination_type"]:checked')?.value || 'website';
    if (!allowed.includes(type)) {
        const fallback = document.querySelector(`input[name="destination_type"][value="${allowed[0]}"]`);
        if (fallback) fallback.checked = true;
        type = allowed[0];
    }

    // Section visible whenever a network is selected: every network needs
    // the landing-page URL field (website destination), not just Meta.
    section.style.display = nets.length ? '' : 'none';

    // Hide the destination types the selected network(s) cannot run.
    document.querySelectorAll('.dest-chip').forEach(chip => {
        chip.style.display = allowed.includes(chip.dataset.dest) ? '' : 'none';
    });

    // Chip highlight
    document.querySelectorAll('.dest-chip').forEach(chip => {
        const on = chip.dataset.dest === type;
        chip.style.borderColor = on ? 'var(--accent)' : 'rgba(255,255,255,0.10)';
        chip.style.background = on ? 'rgba(200,255,0,0.08)' : 'var(--bg, #0e0e10)';
    });

    const show = (id, on) => { const el = document.getElementById(id); if (el) el.style.display = on ? '' : 'none'; };
    show('destUrlGroup', ['website', 'call', 'lead_form'].includes(type));
    show('destMessagingGroup', ['whatsapp', 'messenger', 'instagram'].includes(type));
    show('destCallGroup', type === 'call');
    show('destLeadGroup', type === 'lead_form');
    show('waTemplateGroup', nets.includes('whatsapp'));

    const hint = document.getElementById('destinationHint');
    if (hint) hint.textContent = nets.length
        ? (allowed.includes(type) ? (DEST_HINTS[type] || '') : 'This network links to a website destination.')
        : 'Select a network to choose where the ad sends people.';
    const urlLabel = document.getElementById('destUrlLabel');
    if (urlLabel) {
        urlLabel.textContent = type === 'call' ? 'Landing Page URL (required with call ads)'
            : type === 'lead_form' ? 'Landing Page URL (required with lead-form ads)'
            : 'Destination Landing Page URL';
    }
}

/* ── AI Ad Copywriter (Groq LPU) ── */
async function generateAdCopy() {
    const briefEl = document.getElementById('ai_brief');
    const brief = briefEl ? briefEl.value.trim() : '';
    if (!brief) { alert('Describe your product or offer first — one line is enough.'); if (briefEl) briefEl.focus(); return; }

    const btn = document.getElementById('btn-ai-copy');
    const orig = btn.innerHTML;
    btn.disabled = true;
    btn.innerHTML = '<i class="ph-bold ph-circle-notch"></i> Writing…';

    try {
        const fd = new FormData();
        fd.append('action', 'generate_ad_copy');
        fd.append('csrf_token', document.querySelector('input[name="csrf_token"]').value);
        fd.append('brief', brief);
        fd.append('audience', (document.getElementById('interests')?.value || '') + ' ' + (document.getElementById('geo')?.value || ''));
        const nets = Array.from(document.querySelectorAll('input[name="platforms[]"]:checked')).map(i => i.value);
        fd.append('platform', nets[0] || 'meta');
        fd.append('destination_url', document.getElementById('destination_url')?.value || '');

        const res = await fetch(window.location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' });
        const data = await res.json();
        if (!data.success) throw new Error(data.error || 'AI copywriter unavailable — write it manually.');

        const h = document.getElementById('headline');
        const p = document.getElementById('primary_text');
        if (data.headline) h.value = data.headline;
        if (data.primary) p.value = data.primary;
        updateLivePreview();
        toastMsg('Ad copy ready' + (data.provider ? ' via ' + data.provider : '') + '.', 'Credits left: ' + data.credits);
    } catch (e) {
        alert(e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = orig;
    }
}

function toastMsg(msg, sub) {
    const wrap = document.createElement('div');
    wrap.style.cssText = 'position:fixed;bottom:24px;right:24px;z-index:99999;background:var(--surface-card, #141416);border:1px solid rgba(196,240,0,.45);border-radius:12px;padding:14px 18px;color:#fff;font-size:13.5px;box-shadow:0 10px 40px rgba(0,0,0,.5);max-width:340px;';
    wrap.innerHTML = '<b style="color:#c8ff00;display:block;margin-bottom:2px;">' + msg + '</b>' + (sub ? '<span style="color:#94a3b8;font-size:12px;">' + sub + '</span>' : '');
    document.body.appendChild(wrap);
    setTimeout(() => { wrap.style.opacity = '0'; wrap.style.transition = 'opacity .3s'; setTimeout(() => wrap.remove(), 320); }, 4200);
}

function updateEstimate() {
    // The budget is entered and stored in NAIRA — the platform currency is
    // NGN end-to-end, so the estimate is already naira. (It used to be
    // multiplied by the USD exchange rate here, which inflated a ₦250
    // daily budget into ₦11,625,000.)
    const type = document.getElementById('budget_type').value;
    const amount = parseFloat(document.getElementById('budget_amount').value) || 0;
    const daysEl = document.getElementById('campaign_days');
    const days = Math.max(1, parseInt(daysEl ? daysEl.value : '30', 10) || 30);
    // A daily budget commits daily × timeline days; a lifetime budget commits
    // its full amount and runs until the money is spent. Leads are
    // rate-driven either way.
    const total = (type === 'lifetime') ? amount : amount * days;
    document.getElementById('estCost').textContent = '₦' + total.toLocaleString('en-US', { maximumFractionDigits: 0 });

    // Leads the committed budget buys at the published rate. Rounded DOWN so
    // the page never promises more leads than the money pays for.
    const rate = <?= (float) RateSheet::ratePer1kLeads('campaign') ?>;
    const leads = rate > 0 ? Math.floor((total / rate) * 1000) : 0;
    const leadsEl = document.getElementById('estLeads');
    if (leadsEl) {
        leadsEl.textContent = leads.toLocaleString('en-US') + ' leads';
    }

    // Leads per day over the chosen timeline — the pacing view of the same
    // number, so the user can see what each timeline does to delivery.
    const leadPaceEl = document.getElementById('estLeadPace');
    if (leadPaceEl) {
        const perDay = Math.floor(leads / days);
        leadPaceEl.textContent = perDay.toLocaleString('en-US') + ' leads / day';
    }

    // Daily pacing: a daily budget spends `amount` per day; a lifetime budget
    // has no daily cap — it runs until the money is spent (showing an
    // invented "per day" figure for a lifetime budget would be a lie).
    const dailyEl = document.getElementById('estDaily');
    const dailyLabel = document.getElementById('estDailyLabel');
    if (dailyEl) {
        if (type === 'lifetime') {
            dailyEl.textContent = 'runs until spent';
            if (dailyLabel) dailyLabel.textContent = 'Lifetime budget';
        } else {
            dailyEl.textContent = '₦' + amount.toLocaleString('en-US', { maximumFractionDigits: 0 }) + ' / day';
            if (dailyLabel) dailyLabel.textContent = days + ' days';
        }
    }
    const daysLabel = document.getElementById('estDaysLabel');
    if (daysLabel) daysLabel.textContent = days;
}

function updateLivePreview() {
    const headline = document.getElementById('headline').value || 'Your Ad Headline';
    const primaryText = document.getElementById('primary_text').value || 'Your ad primary message will appear here...';
    const url = document.getElementById('destination_url').value || 'https://example.com';

    document.getElementById('prevHeadline').textContent = headline;
    document.getElementById('prevPrimaryText').textContent = primaryText;
    const ctaSelect = document.getElementById('call_to_action');
    const prevCta = document.getElementById('prevCta');
    if (ctaSelect && prevCta) {
        prevCta.textContent = ctaSelect.options[ctaSelect.selectedIndex]?.textContent || 'Learn more';
    }

    try {
        const parsed = new URL(url);
        document.getElementById('prevDomain').textContent = parsed.hostname.toUpperCase();
    } catch(e) {
        document.getElementById('prevDomain').textContent = 'WEBSITE.COM';
    }
}

/* ── Creative media attach + live preview (direct upload) ──
   Blob object URLs give an instant preview without freezing the tab on
   large video files; the previous URL is revoked to avoid memory leaks. */
let adMediaObjectUrl = null;

function adAttachCreativeFile(file) {
    if (!file) return;
    const isVideo = file.type.startsWith('video/');
    const isImage = file.type.startsWith('image/');
    if (!isVideo && !isImage) {
        toastMsg('Only image or video files can be attached.');
        return;
    }

    // Keep the hidden type field truthful for the preview + server form state.
    const typeInput = document.getElementById('inp_selected_media_type');
    if (typeInput) typeInput.value = isVideo ? 'video' : 'image';

    if (adMediaObjectUrl) { URL.revokeObjectURL(adMediaObjectUrl); adMediaObjectUrl = null; }
    adMediaObjectUrl = URL.createObjectURL(file);

    const prevImg = document.getElementById('prevImg');
    const prevVideo = document.getElementById('prevVideo');
    const prevPlaceholder = document.getElementById('prevPlaceholder');

    if (isVideo) {
        if (prevImg) prevImg.style.display = 'none';
        if (prevVideo) {
            prevVideo.src = adMediaObjectUrl;
            prevVideo.style.display = 'block';
            prevVideo.load();
        }
    } else {
        if (prevVideo) prevVideo.style.display = 'none';
        if (prevImg) {
            prevImg.src = adMediaObjectUrl;
            prevImg.style.display = 'block';
        }
    }
    if (prevPlaceholder) prevPlaceholder.style.display = 'none';

    const card = document.getElementById('selectedCreativeCard');
    if (card) {
        card.style.display = 'block';
        const titleEl = document.getElementById('selMediaTitle');
        const urlEl = document.getElementById('selMediaUrlText');
        const thumbEl = document.getElementById('selMediaThumb');
        if (titleEl) titleEl.textContent = 'Uploaded: ' + file.name;
        if (urlEl) urlEl.textContent = (file.size / 1024 / 1024).toFixed(2) + ' MB';
        if (thumbEl) thumbEl.src = adMediaObjectUrl;
    }
}

function handleCreativeUpload(input) {
    if (input.files && input.files[0]) {
        adAttachCreativeFile(input.files[0]);
    }
}

function clearSelectedCreative() {
    document.getElementById('inp_existing_media_url').value = '';
    document.getElementById('inp_selected_media_type').value = 'image';
    const card = document.getElementById('selectedCreativeCard');
    if (card) card.style.display = 'none';

    if (adMediaObjectUrl) { URL.revokeObjectURL(adMediaObjectUrl); adMediaObjectUrl = null; }

    const prevImg = document.getElementById('prevImg');
    const prevVideo = document.getElementById('prevVideo');
    const prevPlaceholder = document.getElementById('prevPlaceholder');
    if (prevImg) prevImg.style.display = 'none';
    if (prevVideo) prevVideo.style.display = 'none';
    if (prevPlaceholder) prevPlaceholder.style.display = 'block';
}

/* Drag & drop on the creative dropzone (previously advertised, never wired). */
document.addEventListener('DOMContentLoaded', function () {
    syncDestinationUI();
    const dz = document.getElementById('creativeDropzone');
    const input = document.getElementById('creative');
    if (!dz || !input) return;
    ['dragenter', 'dragover'].forEach(ev => dz.addEventListener(ev, function (e) {
        e.preventDefault(); e.stopPropagation();
        dz.style.borderColor = 'var(--accent)';
        dz.style.background = 'rgba(200,255,0,0.06)';
    }));
    ['dragleave', 'drop'].forEach(ev => dz.addEventListener(ev, function (e) {
        e.preventDefault(); e.stopPropagation();
        dz.style.borderColor = 'rgba(255,255,255,0.15)';
        dz.style.background = 'var(--bg, #0e0e10)';
    }));
    dz.addEventListener('drop', function (e) {
        const files = e.dataTransfer && e.dataTransfer.files;
        if (files && files.length) {
            input.files = files;
            adAttachCreativeFile(files[0]);
        }
    });
});
function applySavedAudience(sel) {
    if (!sel || !sel.value) return;
    try {
        const crit = typeof sel.value === 'string' ? JSON.parse(sel.value) : sel.value;
        if (crit.age_min && document.getElementById('age_min')) document.getElementById('age_min').value = crit.age_min;
        if (crit.age_max && document.getElementById('age_max')) document.getElementById('age_max').value = crit.age_max;
        if (crit.geo && document.getElementById('geo')) document.getElementById('geo').value = crit.geo;
        if (crit.interests && document.getElementById('interests')) document.getElementById('interests').value = crit.interests;
        updateEstimate();
    } catch (e) {
        console.error('Failed to parse saved audience criteria', e);
    }
}
</script>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
