<?php declare(strict_types=1);
require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';
require_once __DIR__ . '/modules/rate_sheet.php';
require_once __DIR__ . '/modules/team.php';

$userId   = current_user_id();
$userData = current_user();

// Start organic connect (server dispatch → OAuth URL redirect). The
// gateway call is done HERE, not at render time, so the dashboard never
// makes live upstream calls while painting the page.
if (isset($_GET['action']) && $_GET['action'] === 'connect_organic') {
    $platform = strtolower(trim((string)($_GET['platform'] ?? '')));
    $authUrl  = ThirdPartyGateway::getOrganicConnectUrl($userId, $platform);
    if ($authUrl === '') {
        set_flash('error', 'The organic connection could not start — ' . (ThirdPartyGateway::lastConnectFailure() ?? 'gateway key or connectivity issue') . '. Check the gateway settings and try again.');
        redirect(url('dashboard'));
    }
    header('Location: ' . $authUrl);
    exit;
}

// Start Zernio ad-account connect (server dispatch → OAuth URL redirect).
if (isset($_GET['action']) && $_GET['action'] === 'connect_zernio') {
    $network = strtolower(trim((string)($_GET['platform'] ?? '')));
    $authUrl = ThirdPartyGateway::getZernioAdConnectUrl($userId, $network);
    if ($authUrl === '') {
        set_flash('error', 'The ad-account connection could not start — ' . (ThirdPartyGateway::lastConnectFailure() ?? 'gateway key or connectivity issue') . '. Check the gateway settings and try again.');
        redirect(url('dashboard'));
    }
    header('Location: ' . $authUrl);
    exit;
}

// Gateway OAuth callbacks land here (the connect links default to this page).
// They are FORWARDED to the Channel Connections hub, which owns the verified
// persistence flow: the connection is re-checked server-side with the gateway
// (Zernio GET /v2/accounts) and the REAL id is stored. This page previously
// invented ids like 'bndl_facebook_…' and 'act_google_…' from callback query
// params, marking accounts connected that did not exist — every later publish
// then failed with "No social accounts selected".
if (isset($_GET['action']) && in_array($_GET['action'], ['social_connected', 'zernio_connected'], true)) {
    $cbKind  = $_GET['action'] === 'zernio_connected' ? 'ad-account' : 'social';
    $cbError = trim((string)($_GET['error'] ?? ''));
    if ($cbError !== '') {
        // The provider landed back with ?error= appended (cancelled or
        // refused authorization) — there is no valid state to process.
        set_flash('error', 'The ' . $cbKind . ' connection was not completed: ' . $cbError . '. Please start the connect flow again.');
        redirect(url('social-connect'));
    }
    $cbQuery = ['action' => (string)$_GET['action']];
    if (isset($_GET['state'])) {
        $cbQuery['state'] = (string)$_GET['state'];
    }
    redirect(url('social-connect') . '?' . http_build_query($cbQuery));
}

// Handle Campaign Pause/Resume Toggle — ASYNCHRONOUS via the Zernio queue.
// The request only enqueues the job and answers instantly; the local status
// stays untouched until cron/queue_worker.php reports Zernio's confirmation
// (the gateway remains the single source of truth).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'toggle_campaign') {
    if (csrf_verify() && !\TeamManager::memberMay($userId, 'manage_ads')) {
        set_flash('error', \TeamManager::capabilityRefusal('manage_ads'));
        redirect(url('dashboard'));
    }
    if (csrf_verify()) {
        $cId = (int)($_POST['campaign_id'] ?? 0);
        $campaign = db()->fetchOne("SELECT * FROM ad_campaigns WHERE id = ? AND user_id = ?", [$cId, $userId]);
        if ($campaign) {
            $newStatus = ($campaign['status'] === 'active') ? 'paused' : 'active';

            if (!class_exists('AsyncQueue')) {
                require_once __DIR__ . '/modules/AsyncQueue.php';
            }
            $jobId = AsyncQueue::push($userId, 'zernio_toggle_status', [
                'internal_campaign_id' => $cId,
                'zernio_campaign_id'   => (string)($campaign['zernio_campaign_id'] ?? ''),
                'target_status'        => $newStatus,
            ], null, 'campaign-toggle:' . $cId);

            if ($jobId > 0) {
                set_flash('success', " '{$campaign['campaign_name']}' {$newStatus} request queued for Zernio (job #{$jobId}). Background workers are applying it now — status updates automatically on gateway confirmation.");
            } else {
                set_flash('error', "Background queue temporarily unavailable — '{$campaign['campaign_name']}' status left unchanged.");
            }
        }
    }
    redirect(url('dashboard'));
}

// Copilot proposals (audit D): approve queues the stored job payload from
// the audit row; discard records the decision. Append-only audit — the
// original proposal row is never edited, a decision row references it.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($_POST['action'] ?? '', ['approve_proposal', 'discard_proposal'], true)) {
    $act = (string)$_POST['action'];
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token. Please try again.');
        redirect(url('dashboard'));
    }
    if (!\TeamManager::memberMay($userId, 'manage_ads')) {
        set_flash('error', \TeamManager::capabilityRefusal('manage_ads'));
        redirect(url('dashboard'));
    }
    require_once __DIR__ . '/modules/audit_log.php';
    $proposalId = (int)($_POST['proposal_id'] ?? 0);
    $proposal = $proposalId > 0 ? db()->fetchOne(
        "SELECT * FROM audit_logs WHERE id = ? AND user_id = ? AND action = 'autopilot_proposal_pending'",
        [$proposalId, $userId]
    ) : null;
    if (!$proposal) {
        set_flash('error', 'That proposal was not found (or it is not yours).');
        redirect(url('dashboard'));
    }
    $diff = json_decode((string)($proposal['diff_json'] ?? ''), true) ?: [];
    $job = is_array($diff['proposed_job'] ?? null) ? $diff['proposed_job'] : [];
    $campaignId = (int)($proposal['entity_id'] ?? 0);
    if ($act === 'discard_proposal') {
        audit_write('user', $userId, $userId, 'autopilot_proposal_discarded', 'ad_campaign', $campaignId, [
            'proposal_id' => $proposalId, 'verdict' => (string)($diff['verdict'] ?? ''),
            'reason' => 'Owner discarded the copilot proposal; nothing was queued.',
        ]);
        set_flash('success', 'Proposal discarded — nothing was queued or changed.');
        redirect(url('dashboard'));
    }
    $jobType = (string)($job['job_type'] ?? '');
    $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];
    $subject = (string)($job['subject_key'] ?? '');
    if ($jobType === '' || $payload === [] || (int)($payload['internal_campaign_id'] ?? 0) !== $campaignId) {
        set_flash('error', 'This proposal has no valid queued action stored — ask the autopilot to re-evaluate.');
        redirect(url('dashboard'));
    }
    if (!class_exists('AsyncQueue')) {
        require_once __DIR__ . '/modules/AsyncQueue.php';
    }
    $jobId = AsyncQueue::push($userId, $jobType, $payload, null, $subject !== '' ? $subject : null);
    if ($jobId > 0) {
        audit_write('user', $userId, $userId, 'autopilot_proposal_approved', 'ad_campaign', $campaignId, [
            'proposal_id' => $proposalId, 'verdict' => (string)($diff['verdict'] ?? ''), 'job_id' => $jobId,
            'reason' => 'Owner approved the copilot proposal; the stored job was queued (gateway confirmation still governs local state).',
        ]);
        set_flash('success', "Proposal approved — job #{$jobId} queued. Local state follows on gateway confirmation.");
    } else {
        set_flash('error', 'The background queue is unavailable, so the approved proposal was not queued.');
    }
    redirect(url('dashboard'));
}

// Campaign delete / duplicate — async via the Zernio queue, mirroring the
// toggle: delete flips local status only on gateway confirmation (worker);
// duplicate is a NEW campaign (fresh commitment debit + queued launch).
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && in_array($_POST['action'] ?? '', ['delete_campaign', 'duplicate_campaign'], true)) {
    $action = (string)$_POST['action'];
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token. Please try again.');
        redirect(url('dashboard'));
    }
    if (!\TeamManager::memberMay($userId, 'manage_ads')) {
        set_flash('error', \TeamManager::capabilityRefusal('manage_ads'));
        redirect(url('dashboard'));
    }
    if (!class_exists('AsyncQueue')) {
        require_once __DIR__ . '/modules/AsyncQueue.php';
    }
    $cId = (int)($_POST['campaign_id'] ?? 0);
    $campaign = db()->fetchOne("SELECT * FROM ad_campaigns WHERE id = ? AND user_id = ?", [$cId, $userId]);
    if (!$campaign) {
        set_flash('error', 'Campaign not found.');
        redirect(url('dashboard'));
    }

    if ($action === 'delete_campaign') {
        if (($campaign['status'] ?? '') === 'deleted') {
            set_flash('error', "Campaign '{$campaign['campaign_name']}' is already deleted.");
            redirect(url('dashboard'));
        }
        $jobId = AsyncQueue::push($userId, 'zernio_delete_campaign', [
            'internal_campaign_id' => $cId,
        ], null, 'campaign-delete:' . $cId);
        if ($jobId > 0) {
            set_flash('success', "Delete for '{$campaign['campaign_name']}' queued (job #{$jobId}) — it disappears once Zernio confirms.");
        } else {
            set_flash('error', "Background queue temporarily unavailable — '{$campaign['campaign_name']}' was not deleted.");
        }
        redirect(url('dashboard'));
    }

    // Duplicate: terminal campaigns can be re-launched as a fresh copy.
    if (in_array((string)($campaign['status'] ?? ''), ['deleted'], true)) {
        set_flash('error', 'A deleted campaign cannot be duplicated — restore it from history or create a new one.');
        redirect(url('dashboard'));
    }
    $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
    $budgetType = RateSheet::normalizeBudgetType((string)($campaign['budget_type'] ?? 'daily'));
    $campaignDays = max(1, min(365, (int)($spec['campaign_days'] ?? 30)));
    $budgetAmount = round((float)($campaign['budget_amount'] ?? 0), 2);
    $estimatedCost = RateSheet::committedCampaignCost($budgetAmount, $budgetType, $campaignDays);
    if ($budgetAmount <= 0 || $estimatedCost <= 0) {
        set_flash('error', 'This campaign has no valid budget to duplicate.');
        redirect(url('dashboard'));
    }
    $platform = strtolower(trim((string)($campaign['campaign_type'] ?? 'meta'))) ?: 'meta';
    $adAccountId = trim((string)($campaign['zernio_ad_account_id'] ?? ($spec['zernio_ad_account_id'] ?? '')));
    if ($adAccountId === '') {
        $names = in_array($platform, ['meta', 'whatsapp'], true)
            ? ['meta', 'facebook', 'instagram', 'metaads']
            : [$platform];
        $marks = implode(',', array_fill(0, count($names), '?'));
        $acct = db()->fetchOne(
            "SELECT external_account_id FROM connected_accounts
              WHERE user_id = ? AND gateway_provider = 'zernio' AND account_type = 'ad_account'
                AND status = 'connected' AND LOWER(platform_name) IN ({$marks})
              ORDER BY id ASC LIMIT 1",
            array_merge([$userId], $names)
        );
        $adAccountId = trim((string)($acct['external_account_id'] ?? ''));
    }
    if ($adAccountId === '') {
        set_flash('error', 'No connected ad account was found for this campaign\'s network — connect it, then duplicate again.');
        redirect(url('dashboard'));
    }

    $newName = mb_substr((string)$campaign['campaign_name'] . ' (copy)', 0, 190);
    try {
        db()->query("BEGIN");
        $affected = db()->query(
            "UPDATE users SET ad_credits = ad_credits - ? WHERE id = ? AND ad_credits >= ?",
            [$estimatedCost, $userId, $estimatedCost]
        )->rowCount();
        if ($affected < 1) {
            throw new \RuntimeException('insufficient ad credits');
        }
        unset($spec['credits_refunded_at'], $spec['queued_job_id']);
        $spec = array_merge($spec, RateSheet::commitmentSpec($budgetAmount, $budgetType, $campaignDays, null, $estimatedCost));
        $spec['launch_fee_ngn'] = $estimatedCost;
        $spec['platforms'] = [$platform];
        $spec['gateway'] = 'zernio';
        $spec['duplicated_from'] = $cId;
        $newId = db()->insert('ad_campaigns', [
            'user_id'            => $userId,
            'campaign_name'      => $newName,
            'campaign_type'      => $platform,
            'objective'          => (string)($campaign['objective'] ?? 'conversions'),
            'budget_type'        => $budgetType,
            'budget_amount'      => $budgetAmount,
            'targeting_spec'     => json_encode($spec),
            'headline'           => (string)($campaign['headline'] ?? ''),
            'primary_text'       => (string)($campaign['primary_text'] ?? ''),
            'destination_url'    => (string)($campaign['destination_url'] ?? ''),
            'creative_media_url' => (string)($campaign['creative_media_url'] ?? ''),
            'status'             => 'pending',
            'autopilot_enabled'  => (int)($campaign['autopilot_enabled'] ?? 0),
            'execution_mode'     => (($campaign['execution_mode'] ?? 'autopilot') === 'copilot' ? 'copilot' : 'autopilot'),
        ]);
        db()->insert('transactions', [
            'user_id'  => $userId,
            'gateway'  => 'wallet',
            'type'     => 'ad_campaign_fee',
            'amount'   => $estimatedCost,
            'currency' => 'NGN',
            'status'   => 'successful',
        ]);
        $jobId = AsyncQueue::push($userId, 'zernio_launch_ad', [
            'internal_campaign_id' => $newId,
            'ad_account_id'        => $adAccountId,
            'platforms'            => [$platform],
        ], null, 'campaign:' . $newId);
        if ($jobId <= 0) {
            throw new \RuntimeException('queue-unavailable');
        }
        db()->query("COMMIT");
        set_flash('success', "Duplicated as '{$newName}' and queued for launch (job #{$jobId}). The committed budget of " . price_ngn_fmt($estimatedCost) . " was charged again, exactly like a fresh campaign.");
    } catch (\Throwable $e) {
        try { db()->query("ROLLBACK"); } catch (\Throwable $ignored) {}
        if ($e->getMessage() === 'insufficient ad credits') {
            set_flash('error', 'Insufficient ad credits to duplicate this campaign — you need ' . price_ngn_fmt($estimatedCost) . '. Please top up your wallet.');
        } else {
            error_log('Campaign duplicate failed: ' . $e->getMessage());
            set_flash('error', "Could not duplicate '{$campaign['campaign_name']}' — nothing was charged. Please try again.");
        }
    }
    redirect(url('dashboard'));
}

$pageTitle = 'Dashboard — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/app_header.php';

$adCredits    = (float)($userData['ad_credits'] ?? 0);
$aiCredits    = (int)($userData['ai_credits'] ?? 0);
$referralCode = $userData['referral_code'] ?? '';
$referralCount = 0;
try { $referralCount = db()->count('users', 'referred_by = ?', [$referralCode]); } catch (\Throwable $e) {}

$planRow = null;
try {
    $planRow = db()->fetchOne(
        "SELECT p.name as plan_name, t.created_at as expires_at FROM transactions t JOIN pricing_plans p ON p.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(t.metadata, '$.plan_id')) AS UNSIGNED) WHERE t.user_id = ? AND t.type = 'plan_subscription' AND t.status = 'successful' ORDER BY t.created_at DESC LIMIT 1",
        [$userId]
    );
} catch (\Throwable $e) {}
$planName = $planRow['plan_name'] ?? 'Free Tier';

// Gateway-specific account lookups (Zernio is the sole gateway: organic
// profiles and ad accounts are distinguished by account_type).
$organicAccounts = db()->fetchAll(
    "SELECT * FROM connected_accounts WHERE user_id = ? AND gateway_provider = 'zernio' AND account_type = 'organic_profile' AND status = 'connected'",
    [$userId]
);
$adAccounts = db()->fetchAll(
    "SELECT * FROM connected_accounts WHERE user_id = ? AND gateway_provider = 'zernio' AND account_type = 'ad_account' AND status = 'connected'",
    [$userId]
);
$connectedOrganicPlatforms = array_column($organicAccounts, 'platform_name');
$connectedAdPlatforms = array_column($adAccounts, 'platform_name');

// Account health (audit H): expired/restricted rows must not look like
// never-connected. Webhook sync writes these statuses; surface them with
// a reconnect deep-link instead of silently hiding them.
$unhealthyAccounts = [];
try {
    $unhealthyAccounts = db()->fetchAll(
        "SELECT id, platform_name, account_type, display_name, status, updated_at
           FROM connected_accounts
          WHERE user_id = ? AND gateway_provider = 'zernio' AND status IN ('expired', 'error')
          ORDER BY updated_at DESC",
        [$userId]
    );
} catch (\Throwable $e) {
    $unhealthyAccounts = [];
}
$unhealthyByPlatform = [];
foreach ((array)$unhealthyAccounts as $ua) {
    $unhealthyByPlatform[strtolower((string)$ua['platform_name'])] = $ua;
}

// Backward compatibility array
$connectedPlatforms = array_merge($connectedOrganicPlatforms, $connectedAdPlatforms);

// Workspace switching (real, not decorative): ?workspace=agency scopes the
// campaign list to this agency's linked client accounts
// (agency_client_accounts.client_user_id); personal (default) is own data.
// Team-member seats keep owner scoping in the action handlers above.
$workspace = ($_GET['workspace'] ?? 'personal') === 'agency' ? 'agency' : 'personal';
$workspaceOwnerIds = [$userId];
$workspaceLabel = 'Personal workspace';
if ($workspace === 'agency') {
    try {
        $clientRows = db()->fetchAll(
            "SELECT DISTINCT client_user_id FROM agency_client_accounts
              WHERE agency_user_id = ? AND client_user_id IS NOT NULL AND status = 'active'",
            [$userId]
        );
        $workspaceOwnerIds = array_values(array_unique(array_merge(
            [$userId],
            array_map(static fn ($r): int => (int)$r['client_user_id'], $clientRows)
        )));
        $workspaceLabel = 'Agency workspace (' . count($workspaceOwnerIds) . ' account' . (count($workspaceOwnerIds) === 1 ? '' : 's') . ')';
    } catch (\Throwable $e) {
        $workspace = 'personal';
    }
}
$wsMarks = implode(',', array_fill(0, count($workspaceOwnerIds), '?'));
// Campaign search/filter (name LIKE + status), workspace-scoped.
$campaignQ = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
$campaignStatusFilter = (string)($_GET['cstatus'] ?? '');
if (!in_array($campaignStatusFilter, ['active', 'paused', 'pending', 'completed', 'failed'], true)) {
    $campaignStatusFilter = '';
}
$campaignWhere = "user_id IN ({$wsMarks}) AND status <> 'deleted'";
$campaignParams = $workspaceOwnerIds;
if ($campaignQ !== '') {
    $campaignWhere .= " AND campaign_name LIKE ?";
    $campaignParams[] = '%' . $campaignQ . '%';
}
if ($campaignStatusFilter !== '') {
    $campaignWhere .= " AND status = ?";
    $campaignParams[] = $campaignStatusFilter;
}
$campaignLimit = ($campaignQ !== '' || $campaignStatusFilter !== '') ? 25 : 6;
$recentCampaigns = db()->fetchAll("SELECT id, campaign_name, campaign_type, status, budget_amount, zernio_campaign_id, created_at FROM ad_campaigns WHERE {$campaignWhere} ORDER BY created_at DESC LIMIT {$campaignLimit}", $campaignParams);

// Copilot proposals awaiting approval (audit D): pending rows with no
// later decision row referencing them.
$pendingProposals = [];
try {
    $propRows = db()->fetchAll(
        "SELECT id, entity_id, diff_json, created_at FROM audit_logs
          WHERE user_id = ? AND actor_type = 'ai_autopilot' AND action = 'autopilot_proposal_pending'
          ORDER BY created_at DESC LIMIT 20",
        [$userId]
    );
    $decided = [];
    foreach ((array)$propRows as $pr) {
        $d = json_decode((string)($pr['diff_json'] ?? ''), true) ?: [];
        $pjid = (int)($d['proposed_job']['payload']['internal_campaign_id'] ?? 0);
        $decided[] = $pjid;
    }
    $decisionRows = db()->fetchAll(
        "SELECT diff_json FROM audit_logs WHERE user_id = ? AND action IN ('autopilot_proposal_approved','autopilot_proposal_discarded') ORDER BY id DESC LIMIT 50",
        [$userId]
    );
    $decidedIds = [];
    foreach ((array)$decisionRows as $dr) {
        $dd = json_decode((string)($dr['diff_json'] ?? ''), true) ?: [];
        if (!empty($dd['proposal_id'])) {
            $decidedIds[(int)$dd['proposal_id']] = true;
        }
    }
    foreach ((array)$propRows as $pr) {
        if (isset($decidedIds[(int)$pr['id']])) {
            continue;
        }
        $pd = json_decode((string)($pr['diff_json'] ?? ''), true) ?: [];
        $pendingProposals[] = [
            'id' => (int)$pr['id'],
            'campaign_id' => (int)($pr['entity_id'] ?? 0),
            'verdict' => (string)($pd['verdict'] ?? ''),
            'reason' => (string)($pd['reason'] ?? 'Autopilot proposal'),
            'created_at' => (string)($pr['created_at'] ?? ''),
        ];
    }
    $pendingProposals = array_slice($pendingProposals, 0, 5);
} catch (\Throwable $e) {
    $pendingProposals = [];
}

// Autopilot proof-of-savings (confirmed kills only; see AutopilotSavings).
$savings = ['total_ngn' => 0.0, 'total_usd' => 0.0, 'days_paused' => 0, 'kills' => 0, 'recent' => []];
try {
    require_once __DIR__ . '/modules/autopilot_savings.php';
    $savings = AutopilotSavings::forUser($userId);
} catch (\Throwable $e) {
    error_log('Dashboard savings card failed: ' . $e->getMessage());
}
// Organic-winner suggestion (top-decile engagement among recent posts).
$winnerSuggestion = null;
try {
    $winnerRows = db()->fetchAll(
        "SELECT id, caption, gateway_post_id FROM scheduled_posts
          WHERE user_id = ? AND status = 'published' AND gateway_post_id IS NOT NULL AND gateway_post_id <> ''
          ORDER BY created_at DESC LIMIT 10",
        [$userId]
    );
    if (count($winnerRows) >= 3) {
        $metricsRes = ThirdPartyGateway::getOrganicPostsMetrics(array_column($winnerRows, 'gateway_post_id'));
        if (!empty($metricsRes['success']) && !empty($metricsRes['data']['simulated']) === false && is_array($metricsRes['data']['data'] ?? null)) {
            require_once __DIR__ . '/modules/ai_autopilot.php';
            $engById = [];
            foreach ($metricsRes['data']['data'] as $mRow) {
                if (!is_array($mRow)) {
                    continue;
                }
                $pid = trim((string)($mRow['postId'] ?? ($mRow['externalPostId'] ?? '')));
                $eng = AiAutopilot::engagementOf(is_array($mRow['metrics'] ?? null) ? $mRow['metrics'] : []);
                if ($pid !== '' && $eng !== null) {
                    $engById[$pid] = $eng;
                }
            }
            $threshold = AiAutopilot::topDecileThreshold(array_values($engById));
            if ($threshold !== null && $threshold > 0) {
                foreach ($winnerRows as $wRow) {
                    $eng = $engById[(string)$wRow['gateway_post_id']] ?? null;
                    if ($eng !== null && $eng >= $threshold) {
                        $winnerSuggestion = ['post_id' => (int)$wRow['id'], 'engagement' => $eng];
                        break;
                    }
                }
            }
        }
    }
} catch (\Throwable $e) {
    $winnerSuggestion = null;
}
$recentTransactions = db()->fetchAll("SELECT id, type, amount, currency, gateway, gateway_reference, status, created_at FROM transactions WHERE user_id = ? ORDER BY created_at DESC LIMIT 6", [$userId]);

$hour = (int)date('H');
$timeGreeting = match (true) {
    $hour < 12 => 'Good morning',
    $hour < 17 => 'Good afternoon',
    default    => 'Good evening',
};
$referralUrl = BASE_URL . '/register.php?ref=' . urlencode($referralCode);
?>

<!-- Top Welcome & Quick Action Bar (3D network stage) -->
<div class="page-header ui-stage" style="margin-bottom:28px;position:relative;overflow:hidden;border-radius:16px;border:1px solid var(--border-soft);background:linear-gradient(155deg, rgba(16,24,40,.55), rgba(10,14,22,.2));padding:26px 26px 24px">
    <canvas data-canvas="network" aria-hidden="true"
            style="position:absolute;inset:0;width:100%;height:100%;opacity:.5;pointer-events:none"></canvas>
    <div style="position:relative;display:flex;justify-content:space-between;align-items:flex-end;gap:18px;flex-wrap:wrap">
        <div style="min-width:0">
            <h1 class="page-title" style="margin:0"><?= $timeGreeting ?>, <?= $_appName ?></h1>
            <p class="page-subtitle" style="margin-top:6px">
                <span style="font-family:'IBM Plex Mono',monospace;font-size:11px;letter-spacing:.08em;text-transform:uppercase"><?= e($planName) ?></span>
                <span style="color:var(--fg3)">— campaigns and posts both run through your connected Zernio accounts</span>
            </p>
        </div>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;position:relative">
            <a href="<?= url('create-ad') ?>" class="btn-accent">
                <i class="ph ph-plus-circle" style="font-size:18px"></i> New Campaign
            </a>
            <a href="<?= url('post-creator') ?>" class="btn-outline-dark">
                <i class="ph ph-note-pencil" style="font-size:18px"></i> Create Post
            </a>
            <a href="<?= url('billing') ?>" class="btn-outline-dark">
                <i class="ph ph-wallet" style="font-size:18px"></i> Add Funds
            </a>
        </div>
    </div>
</div>

<?php if ($unhealthyAccounts !== []): ?>
<div class="card-dark" style="padding:14px 20px;margin-bottom:20px;border:1px solid rgba(244,63,94,0.45)">
    <div style="font-weight:600;font-size:14px;color:#f87171"><i class="ph ph-warning-circle"></i> Reconnect needed</div>
    <div style="display:flex;flex-direction:column;gap:8px;margin-top:10px">
        <?php foreach ($unhealthyAccounts as $ua): ?>
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:10px;font-size:13px">
            <span style="color:var(--fg2)">
                <strong style="color:var(--fg)"><?= e((string)($ua['display_name'] ?: $ua['platform_name'])) ?></strong>
                (<?= e((string)$ua['platform_name']) ?> · <?= e((string)$ua['account_type']) ?>)
                — <?= ($ua['status'] ?? '') === 'error' ? 'restricted by the platform' : 'connection expired' ?>
                <?php if (!empty($ua['updated_at'])): ?>· since <?= e(date('M d, Y', strtotime((string)$ua['updated_at']))) ?><?php endif; ?>
            </span>
            <a href="<?= url('social-connect') ?>" class="btn-outline-dark btn-sm" style="border-color:rgba(244,63,94,0.4);color:#f87171"><i class="ph ph-arrow-counter-clockwise"></i> Reconnect</a>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($savings['kills'] > 0): ?>
<div class="card-dark" style="padding:18px 22px;margin-bottom:20px">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px">
        <div>
            <div style="font-size:12px;color:var(--fg3);text-transform:uppercase;letter-spacing:.06em">Autopilot Savings</div>
            <div style="font-size:1.6rem;font-weight:800;color:var(--accent)">+$<?= number_format((float)$savings['total_usd'], 2) ?></div>
            <div style="font-size:12.5px;color:var(--fg3)">Estimated avoided spend: <?= (int)$savings['kills'] ?> underperforming campaign(s) paused by autopilot, held paused for <?= (int)$savings['days_paused'] ?> day(s) total at their previous daily budgets (capped 30 days each). Calculated only from gateway-confirmed autopilot kills in your audit log.</div>
        </div>
        <button type="button" class="btn-outline-dark btn-sm" onclick="navigator.clipboard&&navigator.clipboard.writeText('Adsbooster Autopilot saved me an estimated $<?= number_format((float)$savings['total_usd'], 2) ?> in wasted ad spend by pausing underperformers.').then(function(){this.textContent='Copied';}.bind(this))"><i class="ph ph-share-network"></i> Share</button>
    </div>
    <?php if (!empty($savings['recent'])): ?>
    <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:12px">
        <?php foreach ($savings['recent'] as $sv): ?>
        <span class="badge-status" title="<?= e('Paused ' . $sv['killed_at']) ?>"><?= e($sv['campaign_name']) ?> — paused<?= $sv['cpa_usd'] !== null ? ' at $' . number_format((float)$sv['cpa_usd'], 2) . ' CPA' : '' ?><?= $sv['still_paused'] ? '' : ' (resumed)' ?></span>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php foreach ($pendingProposals as $prop): ?>
<div class="card-dark" style="padding:14px 20px;margin-bottom:20px;border:1px solid var(--accent)">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px">
        <div style="min-width:0">
            <div style="font-weight:600;font-size:14px;color:var(--fg)"><i class="ph ph-hand-pointing"></i> Copilot proposal awaiting approval <span class="badge-status badge-pending"><?= e(strtoupper($prop['verdict'])) ?></span></div>
            <div style="font-size:13px;color:var(--fg2);margin-top:4px"><?= e($prop['reason']) ?></div>
            <div style="font-size:12px;color:var(--fg3)"><?= e(date('M d, Y H:i', strtotime($prop['created_at'] ?: 'now'))) ?> · Nothing has been queued yet.</div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
            <form method="POST" action="<?= url('dashboard') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="approve_proposal">
                <input type="hidden" name="proposal_id" value="<?= (int)$prop['id'] ?>">
                <button type="submit" class="btn-accent btn-sm"><i class="ph ph-check"></i> Approve &amp; queue</button>
            </form>
            <form method="POST" action="<?= url('dashboard') ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="discard_proposal">
                <input type="hidden" name="proposal_id" value="<?= (int)$prop['id'] ?>">
                <button type="submit" class="btn-outline-dark btn-sm">Discard</button>
            </form>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?php if ($winnerSuggestion !== null): ?>
<div class="card-dark" style="padding:14px 20px;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px">
    <div style="display:flex;align-items:center;gap:10px">
        <i class="ph-fill ph-trophy" style="color:var(--accent);font-size:20px"></i>
        <div>
            <div style="font-weight:600;font-size:14px;color:var(--fg)">Organic winner detected <span class="badge-status badge-active">Top 10% engagement</span></div>
            <div style="font-size:12.5px;color:var(--fg3)">One of your recent posts is outperforming 90% of your others. Boost it as a paid ad with Autopilot guardrails.</div>
        </div>
    </div>
    <span style="display:flex;gap:8px;flex-wrap:wrap">
        <a href="<?= url('create-ad') ?>?post_id=<?= (int)$winnerSuggestion['post_id'] ?>" class="btn-accent btn-sm">Turn into Paid Ad</a>
        <a href="<?= url('post-history') ?>" class="btn-outline-dark btn-sm">Boost in Post History</a>
    </span>
</div>
<?php endif; ?>

<div style="font-size:12px;color:var(--fg3);margin-bottom:16px">Workspace: <strong style="color:var(--fg)"><?= e($workspaceLabel) ?></strong>
    · <a href="<?= url('dashboard') ?>?workspace=personal" style="color:var(--accent)">Personal</a>
    · <a href="<?= url('dashboard') ?>?workspace=agency" style="color:var(--accent)">Agency</a>
</div>

<?php
// Review prompt eligibility: Pro users anytime; Free users after 5 days of usage
$showReviewPrompt = false;
$promptDismissed = (int)($_SESSION['review_prompt_dismissed'] ?? $_COOKIE['review_prompt_dismissed'] ?? 0);
if (time() > $promptDismissed) {
    try {
        $hasReviewed = (bool)db()->fetchOne("SELECT id FROM site_reviews WHERE user_id = ?", [$userId]);
        if (!$hasReviewed) {
            $createdAt = strtotime($userData['created_at'] ?? 'now');
            $daysSinceSignup = (int)floor((time() - $createdAt) / 86400);
            $isProUser = in_array($userData['role'] ?? '', ['admin', 'pro', 'agency'], true) || !empty($planRow);
            if ($isProUser || $daysSinceSignup >= 5) {
                $showReviewPrompt = true;
            }
        }
    } catch (\Throwable $e) {}
}
?>
<?php if ($showReviewPrompt): ?>
    <div class="card-dark" style="padding:16px 20px;margin-bottom:20px;display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:14px">
        <div style="display:flex;align-items:center;gap:14px;min-width:0">
            <i class="ph-fill ph-star" style="font-size:20px;color:var(--accent);flex-shrink:0"></i>
            <div style="min-width:0">
                <div style="font-weight:600;font-size:14px;color:var(--fg)">How is scaling with Adsbooster.net going?</div>
                <div style="font-size:12.5px;color:var(--fg3);margin-top:2px">Rate your experience — good reviews are featured on the community homepage.</div>
            </div>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-shrink:0">
            <a href="<?= url('reviews') ?>" class="btn-accent btn-sm">
                <i class="ph-bold ph-pencil-simple"></i> Leave Review
            </a>
            <a href="<?= url('reviews', ['skip' => 1]) ?>" class="btn-outline-dark btn-sm">Skip</a>
        </div>
    </div>
<?php endif; ?>

<!-- Stats Row: KPI ticker band (label / value / link, ledger style) -->
<div class="kpi-band">
    <a href="<?= url('billing') ?>" class="kpi-cell ui-reveal">
        <div class="kpi-label">Ad Wallet Credits</div>
        <div class="kpi-value money"><?= e(price_ngn_fmt($adCredits)) ?></div>
        <div class="kpi-delta"><span class="kpi-link">Top up →</span></div>
    </a>
    <a href="<?= url('post-creator') ?>" class="kpi-cell ui-reveal">
        <div class="kpi-label">AI Credits</div>
        <div class="kpi-value" data-count="<?= (int)$aiCredits ?>"><?= number_format($aiCredits) ?></div>
        <div class="kpi-delta"><span class="kpi-link">Generate →</span></div>
    </a>
    <a href="<?= url('analytics') ?>" class="kpi-cell ui-reveal">
        <div class="kpi-label">Campaigns Launched</div>
        <div class="kpi-value" data-count="<?= count($recentCampaigns) ?>"><?= count($recentCampaigns) ?></div>
        <div class="kpi-delta"><span class="kpi-link">Analytics →</span></div>
    </a>
    <a href="<?= url('social-connect') ?>" class="kpi-cell ui-reveal">
        <div class="kpi-label">Connected Accounts</div>
        <div class="kpi-value" data-count="<?= count($organicAccounts) + count($adAccounts) ?>"><?= count($organicAccounts) + count($adAccounts) ?></div>
        <div class="kpi-delta"><span class="kpi-link"><?= count($organicAccounts) ?> organic · <?= count($adAccounts) ?> ads →</span></div>
    </a>
</div>

<!-- Lead economics: the published rate sheet, applied to this wallet -->
<div class="card-dark" style="margin-bottom:24px;padding:20px 22px">
    <div style="display:flex;align-items:baseline;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:8px">
        <h6 style="margin:0;font-size:13px;font-weight:600;font-family:'IBM Plex Mono',monospace;letter-spacing:.09em;text-transform:uppercase;color:var(--fg3)">Lead Economics</h6>
        <a href="<?= url('pricing-plan') ?>" style="font-family:'IBM Plex Mono',monospace;font-size:11px;color:var(--fg3);text-decoration:none;border-bottom:1px solid var(--border2);padding-bottom:1px">Rate sheet →</a>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(170px,100%),1fr));gap:1px;background:var(--border-soft);border:1px solid var(--border-soft);border-radius:10px;overflow:hidden">
        <div style="background:var(--surface);padding:13px 15px">
            <div style="font-family:'IBM Plex Mono',monospace;font-size:10px;letter-spacing:.08em;text-transform:uppercase;color:var(--fg3);margin-bottom:5px">Wallet buys (self-serve)</div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--fg)"><?= number_format(RateSheet::leadsForBudget($adCredits, 'campaign')) ?> leads</div>
            <div style="font-size:11px;color:var(--fg3);margin-top:2px"><?= e(price_ngn_fmt(RateSheet::ratePer1kLeads('campaign'))) ?> / 1,000</div>
        </div>
        <div style="background:var(--surface);padding:13px 15px">
            <div style="font-family:'IBM Plex Mono',monospace;font-size:10px;letter-spacing:.08em;text-transform:uppercase;color:var(--fg3);margin-bottom:5px">Wallet buys (managed)</div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--fg)"><?= number_format(RateSheet::leadsForBudget($adCredits, 'managed')) ?> leads</div>
            <div style="font-size:11px;color:var(--fg3);margin-top:2px"><?= e(price_ngn_fmt(RateSheet::ratePer1kLeads('managed'))) ?> / 1,000</div>
        </div>
        <div style="background:var(--surface);padding:13px 15px">
            <div style="font-family:'IBM Plex Mono',monospace;font-size:10px;letter-spacing:.08em;text-transform:uppercase;color:var(--fg3);margin-bottom:5px">Cost per lead</div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--fg)"><?= e(price_ngn_fmt(RateSheet::costPerLead('campaign'))) ?></div>
            <div style="font-size:11px;color:var(--fg3);margin-top:2px">self-serve · no platform fee</div>
        </div>
        <div style="background:var(--surface);padding:13px 15px">
            <div style="font-family:'IBM Plex Mono',monospace;font-size:10px;letter-spacing:.08em;text-transform:uppercase;color:var(--fg3);margin-bottom:5px">Minimum top-up</div>
            <div style="font-size:1.05rem;font-weight:700;color:var(--fg)"><?= e(price_ngn_fmt(RateSheet::minTopupNgn())) ?></div>
            <div style="font-size:11px;color:var(--fg3);margin-top:2px">one wallet, all campaigns</div>
        </div>
    </div>
</div>

<!-- Tool directory: two columns of hairline rows, mono index, no icon tiles -->
<div class="card-dark" style="margin-bottom:24px;padding:20px 22px">
    <div style="display:flex;align-items:baseline;justify-content:space-between;margin-bottom:14px;flex-wrap:wrap;gap:8px">
        <h6 style="margin:0;font-size:13px;font-weight:600;font-family:'IBM Plex Mono',monospace;letter-spacing:.09em;text-transform:uppercase;color:var(--fg3)">Tool Directory</h6>
        <span style="font-family:'IBM Plex Mono',monospace;font-size:11px;color:var(--fg3)">15 tools</span>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(300px,100%),1fr));gap:0 32px">
        <?php
        $dashTools = [
            ['create-ad',         'ph-megaphone',      'Create Ad',          'Launch a paid campaign via Zernio'],
            ['post-creator',      'ph-note-pencil',    'Post Creator',       'AI organic posts, schedule or publish'],
            ['analytics',         'ph-chart-line-up',  'Analytics',          'Spend, reach and performance by network'],
            ['ab-test',           'ph-git-fork',       'A/B Testing',        'Split variants, auto-pick the winner'],
            ['ai-media-buyer',    'ph-shield-warning', 'AI Media Buyer',     'Autonomous budget rules and kill-switch'],
            ['ad-spy',            'ph-detective',      'Ad Spy',             'Competitive briefs from proven templates'],
            ['audience-builder',  'ph-users-three',    'Audience Builder',   'Segments and lookalike audiences'],
            ['marketplace',       'ph-storefront',     'Marketplace',        'Listings and business directory'],
            ['ecommerce-sync',    'ph-shopping-bag',   'E-Com Sync',         'Shopify and WooCommerce sync'],
            ['bounties',          'ph-hand-coins',     'Creator Bounties',   'Escrow-backed creative jobs'],
            ['agency-portal',     'ph-buildings',      'Agency Portal',      'Whitelabel client portal builder'],
            ['server-tracking',   'ph-broadcast',      'Server Tracking',    'Meta CAPI / TikTok conversion events'],
            ['calendar',          'ph-calendar-blank', 'Content Calendar',   'Scheduled posts and campaign dates'],
        ];
        $half = (int)ceil(count($dashTools) / 2);
        ?>
        <?php foreach ($dashTools as $i => $tool): ?>
            <?php if ($i === $half): ?>
        </div>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(300px,100%),1fr));gap:0 32px;margin-top:2px">
            <?php endif; ?>
            <a href="<?= url($tool[0]) ?>" style="display:flex;align-items:center;gap:12px;padding:9px 0;border-bottom:1px solid var(--border-soft);text-decoration:none;color:var(--fg)">
                <span style="font-family:'IBM Plex Mono',monospace;font-size:10.5px;color:var(--fg3);width:20px;flex-shrink:0"><?= str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) ?></span>
                <i class="ph <?= $tool[1] ?>" style="font-size:16px;color:var(--fg3);flex-shrink:0"></i>
                <span style="font-size:13.5px;font-weight:600;white-space:nowrap"><?= e($tool[2]) ?></span>
                <span style="font-size:12px;color:var(--fg3);overflow:hidden;text-overflow:ellipsis;white-space:nowrap;margin-left:auto"><?= e($tool[3]) ?></span>
            </a>
        <?php endforeach; ?>
    </div>
</div>

<!-- Third-Party Unified Gateway Hub: Zernio (Organic Publishing + Paid Ads) -->
<div class="grid-2" style="margin-bottom:28px">
    <!-- 1. Organic Profiles Gateway (Zernio) -->
    <div class="card-dark" style="display:flex;flex-direction:column;justify-content:space-between;padding:20px 22px">
        <div>
            <div style="display:flex;align-items:baseline;justify-content:space-between;margin-bottom:6px;flex-wrap:wrap;gap:8px">
                <h6 style="margin:0;font-size:13px;font-weight:600;font-family:'IBM Plex Mono',monospace;letter-spacing:.09em;text-transform:uppercase;color:var(--fg3)">Organic Social Hub</h6>
                <span style="font-family:'IBM Plex Mono',monospace;font-size:11px;color:<?= count($organicAccounts) > 0 ? 'var(--green)' : 'var(--fg3)' ?>;"><?= count($organicAccounts) ?> connected</span>
            </div>
            <p style="margin:0 0 14px;font-size:12.5px;color:var(--fg3);line-height:1.5">
                Schedule posts and publish across 15+ networks from one queue.
            </p>
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px">
                <?php
                $organicPlatformList = [
                    'facebook'  => ['label' => 'Facebook', 'icon' => 'ph-facebook-logo'],
                    'instagram' => ['label' => 'Instagram', 'icon' => 'ph-instagram-logo'],
                    'tiktok'    => ['label' => 'TikTok', 'icon' => 'ph-tiktok-logo'],
                    'twitter'   => ['label' => 'X / Twitter', 'icon' => 'ph-x-logo'],
                    'linkedin'  => ['label' => 'LinkedIn', 'icon' => 'ph-linkedin-logo'],
                    'pinterest' => ['label' => 'Pinterest', 'icon' => 'ph-pinterest-logo'],
                ];
                foreach ($organicPlatformList as $opKey => $op):
                    $isConnected = in_array($opKey, $connectedOrganicPlatforms, true);
                    $isUnhealthy = isset($unhealthyByPlatform[strtolower($opKey)]);
                ?>
                    <a href="<?= e(url('dashboard')) ?>?action=connect_organic&platform=<?= e($opKey) ?>" class="platform-card <?= $isConnected ? 'selected' : '' ?>" style="flex:0 0 auto;padding:6px 12px;gap:8px;border-radius:99px;font-size:12px" title="<?= $isConnected ? 'Connected' : ($isUnhealthy ? 'Reconnect needed — connection expired/restricted' : 'Click to connect via Zernio') ?>" <?= $isConnected ? '' : 'onclick="return confirm(\'You will now be taken to the network sign-in page via Zernio. Sign in and approve there — you will return here automatically and the connection will be verified. Continue?\')"' ?>>
                        <i class="ph <?= $op['icon'] ?>" style="font-size:15px;color:<?= $isConnected ? 'var(--accent)' : ($isUnhealthy ? '#f87171' : 'var(--fg3)') ?>"></i>
                        <span><?= $op['label'] ?></span>
                        <span style="width:7px;height:7px;border-radius:50%;background:<?= $isConnected ? 'var(--green)' : ($isUnhealthy ? '#f87171' : 'var(--fg3)') ?>;flex-shrink:0"></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div style="display:flex;gap:10px">
            <a href="<?= url('post-creator') ?>" class="btn-accent btn-sm" style="flex:1;justify-content:center">
                <i class="ph ph-paper-plane-tilt"></i> Create Organic Post
            </a>
            <a href="<?= url('social-connect') ?>?tab=organic" class="btn-outline-dark btn-sm">
                <i class="ph ph-gear"></i> Manage
            </a>
        </div>
    </div>

    <!-- 2. Paid Ads Gateway (Zernio) -->
    <div class="card-dark" style="display:flex;flex-direction:column;justify-content:space-between;padding:20px 22px">
        <div>
            <div style="display:flex;align-items:baseline;justify-content:space-between;margin-bottom:6px;flex-wrap:wrap;gap:8px">
                <h6 style="margin:0;font-size:13px;font-weight:600;font-family:'IBM Plex Mono',monospace;letter-spacing:.09em;text-transform:uppercase;color:var(--fg3)">Paid Ad Manager</h6>
                <span style="font-family:'IBM Plex Mono',monospace;font-size:11px;color:<?= count($adAccounts) > 0 ? 'var(--blue)' : 'var(--fg3)' ?>;"><?= count($adAccounts) ?> ad accounts</span>
            </div>
            <p style="margin:0 0 14px;font-size:12.5px;color:var(--fg3);line-height:1.5">
                Launch, monitor, and auto-optimize campaigns across Meta, Google, TikTok, LinkedIn, X, Reddit, Microsoft and more.
            </p>
            <div style="display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px">
                <?php
                $adPlatformList = [
                    'meta'     => ['label' => 'Meta Ads', 'icon' => 'ph-facebook-logo'],
                    'tiktok'   => ['label' => 'TikTok Ads', 'icon' => 'ph-video-camera'],
                    'google'   => ['label' => 'Google Ads', 'icon' => 'ph-google-logo'],
                    'linkedin' => ['label' => 'LinkedIn Ads', 'icon' => 'ph-linkedin-logo'],
                    'pinterest'=> ['label' => 'Pinterest Ads', 'icon' => 'ph-pinterest-logo'],
                ];
                foreach ($adPlatformList as $apKey => $ap):
                    $isConnected = in_array($apKey, $connectedAdPlatforms, true);
                ?>
                    <a href="<?= e(url('dashboard')) ?>?action=connect_zernio&platform=<?= e($apKey) ?>" class="platform-card <?= $isConnected ? 'selected' : '' ?>" style="flex:0 0 auto;padding:6px 12px;gap:8px;border-radius:99px;font-size:12px" title="<?= $isConnected ? 'Connected' : 'Click to link Ad Account via Zernio' ?>" <?= $isConnected ? '' : 'onclick="return confirm(\'You will now be taken to the ad network sign-in page via Zernio. Sign in and approve there — you will return here automatically and the account will be verified. Continue?\')"' ?>>
                        <i class="ph <?= $ap['icon'] ?>" style="font-size:15px;color:<?= $isConnected ? 'var(--blue)' : 'var(--fg3)' ?>"></i>
                        <span><?= $ap['label'] ?></span>
                        <span style="width:7px;height:7px;border-radius:50%;background:<?= $isConnected ? 'var(--green)' : 'var(--fg3)' ?>;flex-shrink:0"></span>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
        <div style="display:flex;gap:10px">
            <a href="<?= url('create-ad') ?>" class="btn-outline-dark btn-sm" style="flex:1;justify-content:center">
                <i class="ph ph-rocket-launch"></i> Launch Paid Ad
            </a>
            <a href="<?= url('social-connect') ?>?tab=ads" class="btn-outline-dark btn-sm">
                <i class="ph ph-gear"></i> Manage
            </a>
        </div>
    </div>
</div>

<!-- Main Data Split: Campaigns & Transactions -->
<div class="grid-2" style="margin-bottom:28px">
    <!-- Recent Campaigns -->
    <div class="card-dark" style="padding:0;overflow:hidden;display:flex;flex-direction:column">
        <div style="padding:14px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between">
            <h6 style="margin:0;font-size:12px;font-weight:600;font-family:'IBM Plex Mono',monospace;letter-spacing:.09em;text-transform:uppercase;color:var(--fg3)">Campaigns · Zernio</h6>
            <a href="<?= url('create-ad') ?>" class="btn-accent btn-sm">
                <i class="ph ph-plus"></i> New
            </a>
        </div>
        <form method="GET" action="<?= url('dashboard') ?>" style="display:flex;gap:8px;flex-wrap:wrap;padding:12px 20px;border-bottom:1px solid var(--border)">
            <input type="hidden" name="workspace" value="<?= e($workspace) ?>">
            <input type="search" name="q" value="<?= e($campaignQ) ?>" placeholder="Search campaigns…" class="form-control" style="flex:1;min-width:140px">
            <select name="cstatus" class="form-control" style="width:auto">
                <option value="">All statuses</option>
                <?php foreach (['active','paused','pending','completed','failed'] as $cs): ?>
                <option value="<?= e($cs) ?>" <?= $campaignStatusFilter === $cs ? 'selected' : '' ?>><?= e(ucfirst($cs)) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn-outline-dark btn-sm"><i class="ph ph-magnifying-glass"></i> Filter</button>
            <?php if ($campaignQ !== '' || $campaignStatusFilter !== ''): ?>
            <a href="<?= url('dashboard', ['workspace' => $workspace]) ?>" class="btn-outline-dark btn-sm">Clear</a>
            <?php endif; ?>
        </form>
        <div style="flex:1">
            <?php if (empty($recentCampaigns)): ?>
                <div class="empty-state" style="padding:40px 20px">
                    <i class="ph ph-megaphone"></i>
                    <p style="font-weight:600;color:var(--fg);margin-bottom:4px"><?= ($campaignQ !== '' || $campaignStatusFilter !== '') ? 'No campaigns match that filter' : 'No campaigns launched yet' ?></p>
                    <p style="font-size:13px;color:var(--fg3);margin-bottom:16px"><?= ($campaignQ !== '' || $campaignStatusFilter !== '') ? 'Try clearing the search or choosing a different status.' : 'Create your first ad to begin generating impressions and clicks.' ?></p>
                    <a href="<?= url('create-ad') ?>" class="btn-accent btn-sm">Create First Ad</a>
                </div>
            <?php else: ?>
                <div class="table-wrap" style="border:none;border-radius:0">
                    <table class="table-dark">
                        <thead>
                            <tr>
                                <th>Campaign</th>
                                <th>Platform</th>
                                <th>Status</th>
                                <th>Budget</th>
                                <th style="text-align:right">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentCampaigns as $c):
                                $sc = match($c['status'] ?? '') { 'active' => 'active', 'paused' => 'inactive', 'completed' => 'accent', default => 'pending' };
                            ?>
                                <tr>
                                    <td style="font-weight:600">
                                        <div style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:170px"><?= e($c['campaign_name']) ?></div>
                                        <?php if (!empty($c['zernio_campaign_id'])): ?>
                                            <span style="font-size:10px;color:var(--fg3);font-family:'IBM Plex Mono',monospace"><?= e(substr((string)$c['zernio_campaign_id'], 0, 16)) ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td><span class="badge-platform"><?= e(ucfirst($c['campaign_type'])) ?></span></td>
                                    <td><span class="badge-status badge-<?= $sc ?>"><?= e(ucfirst($c['status'] ?? 'draft')) ?></span></td>
                                    <td style="font-weight:700;font-family:'IBM Plex Mono',monospace"><?= e(price_ngn_fmt((float)$c['budget_amount'])) ?></td>
                                    <td style="text-align:right;white-space:nowrap">
                                        <!-- Instant Pause / Resume Toggle -->
                                        <form method="POST" style="display:inline-block;margin-right:4px;">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="action" value="toggle_campaign">
                                            <input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn-outline-dark btn-sm" title="<?= ($c['status'] ?? '') === 'active' ? 'Pause Campaign' : 'Resume Campaign' ?>" style="padding:4px 8px;font-size:11.5px">
                                                <i class="ph <?= ($c['status'] ?? '') === 'active' ? 'ph-pause' : 'ph-play' ?>"></i>
                                                <?= ($c['status'] ?? '') === 'active' ? 'Pause' : 'Resume' ?>
                                            </button>
                                        </form>
                                        <a href="<?= url('edit-campaign', ['id' => (int)$c['id']]) ?>" class="btn-outline-dark btn-sm" style="padding:4px 8px;font-size:11.5px">Edit</a>
                                        <form method="POST" style="display:inline-block;margin-right:4px;" onsubmit="return confirm('Duplicate this campaign? It launches a fresh copy and charges its full committed budget again.');">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="action" value="duplicate_campaign">
                                            <input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn-outline-dark btn-sm" title="Duplicate Campaign" style="padding:4px 8px;font-size:11.5px">
                                                <i class="ph ph-copy"></i> Duplicate
                                            </button>
                                        </form>
                                        <form method="POST" style="display:inline-block;" onsubmit="return confirm('Delete this campaign on the ad network? This cannot be undone from here.');">
                                            <?php csrf_field(); ?>
                                            <input type="hidden" name="action" value="delete_campaign">
                                            <input type="hidden" name="campaign_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn-outline-dark btn-sm" title="Delete Campaign" style="padding:4px 8px;font-size:11.5px;color:#ff8a8a">
                                                <i class="ph ph-trash"></i> Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Recent Transactions -->
    <div class="card-dark" style="padding:0;overflow:hidden;display:flex;flex-direction:column">
        <div style="padding:14px 20px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between">
            <h6 style="margin:0;font-size:12px;font-weight:600;font-family:'IBM Plex Mono',monospace;letter-spacing:.09em;text-transform:uppercase;color:var(--fg3)">Wallet Ledger</h6>
            <a href="<?= url('billing') ?>" class="btn-outline-dark btn-sm">View All</a>
        </div>
        <div style="flex:1">
            <?php if (empty($recentTransactions)): ?>
                <div class="empty-state" style="padding:40px 20px">
                    <i class="ph ph-credit-card"></i>
                    <p style="font-weight:600;color:var(--fg);margin-bottom:4px">No transactions recorded</p>
                    <p style="font-size:13px;color:var(--fg3);margin-bottom:16px">Top up your wallet to activate paid promotions and upgrades.</p>
                    <a href="<?= url('billing') ?>" class="btn-accent btn-sm">Fund Wallet</a>
                </div>
            <?php else: ?>
                <div class="table-wrap" style="border:none;border-radius:0">
                    <table class="table-dark">
                        <thead>
                            <tr>
                                <th>Description</th>
                                <th>Amount</th>
                                <th>Status</th>
                                <th style="text-align:right">Date</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($recentTransactions as $t):
                                $tsc = match($t['status'] ?? '') { 'completed','successful' => 'active', 'pending' => 'pending', 'failed' => 'danger', default => 'pending' };
                            ?>
                                <tr>
                                    <td style="text-transform:capitalize;font-weight:500">
                                        <?= e(str_replace('_', ' ', $t['type'])) ?>
                                    </td>
                                    <td style="font-weight:700;font-family:'IBM Plex Mono',monospace"><?= txn_money((float)$t['amount'], $t['currency'] ?? null) ?></td>
                                    <td><span class="badge-status badge-<?= $tsc ?>"><?= e(ucfirst($t['status'])) ?></span></td>
                                    <td style="text-align:right;color:var(--fg3);font-size:12.5px;white-space:nowrap"><?= dt($t['created_at'] ?? null) ?></td>
                                    <td style="text-align:right">
                                        <?php if (($t['status'] ?? '') === 'pending' && in_array($t['gateway'] ?? '', ['flutterwave', 'paystack'], true)):
                                            $verifyUrl = $t['gateway'] === 'paystack'
                                                ? url('payment-verify') . '?gateway=paystack&reference=' . urlencode((string)($t['gateway_reference'] ?? ''))
                                                : url('payment-verify') . '?gateway=flutterwave&tx_ref=' . urlencode((string)($t['gateway_reference'] ?? $t['id']));
                                        ?>
                                            <a href="<?= $verifyUrl ?>" class="btn-outline-dark btn-sm" style="white-space:nowrap" title="Re-check this payment with the gateway and credit your wallet if it succeeded">
                                                <i class="ph ph-arrows-clockwise"></i> Verify
                                            </a>
                                        <?php elseif (in_array((string)($t['status'] ?? ''), ['completed', 'successful', 'success'], true)): ?>
                                            <a href="<?= e(url('invoice', ['id' => (int)$t['id']])) ?>" target="_blank" rel="noopener" class="btn-outline-dark btn-sm" style="white-space:nowrap" title="Open the invoice for this transaction">
                                                <i class="ph ph-file-text"></i> Invoice
                                            </a>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Referral Partner Full-Width Banner -->
<div class="card-dark" style="padding:20px 24px">
    <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:20px">
        <div style="display:flex;align-items:center;gap:36px;flex-wrap:wrap">
            <div>
                <h6 style="margin:0;font-size:13px;font-weight:600;font-family:'IBM Plex Mono',monospace;letter-spacing:.09em;text-transform:uppercase;color:var(--fg3)">Referral Partner Program</h6>
                <p style="margin:4px 0 0;font-size:13px;color:var(--fg2)">Earn 10 ad credits for every client who signs up with your link.</p>
            </div>
            <div style="display:flex;align-items:center;gap:24px">
                <div>
                    <div style="font-size:22px;font-weight:700;color:var(--fg);line-height:1;font-family:'IBM Plex Mono',monospace"><?= number_format($referralCount) ?></div>
                    <div style="font-size:11px;color:var(--fg3);margin-top:4px;text-transform:uppercase;letter-spacing:.08em">Invited</div>
                </div>
                <div style="width:1px;height:32px;background:var(--border)"></div>
                <div>
                    <div style="font-size:22px;font-weight:700;color:var(--accent);line-height:1;font-family:'IBM Plex Mono',monospace"><?= number_format($referralCount * 10) ?></div>
                    <div style="font-size:11px;color:var(--fg3);margin-top:4px;text-transform:uppercase;letter-spacing:.08em">Ad Credits Earned</div>
                </div>
            </div>
        </div>

        <!-- 1-Click Referral Link -->
        <div style="flex:1;min-width:300px;max-width:540px">
            <div style="display:flex;gap:8px">
                <input type="text" readonly value="<?= e($referralUrl) ?>" class="form-control" style="font-family:'IBM Plex Mono',monospace;font-size:12.5px;color:var(--fg);background:var(--bg)!important" id="refLinkInput">
                <button type="button" class="btn-accent btn-sm" style="white-space:nowrap" onclick="copyRefLink(this)">
                    <i class="ph ph-copy"></i> <span id="copyRefBtnText">Copy</span>
                </button>
            </div>
        </div>
    </div>
</div>

<script>
function copyRefLink(btn) {
    var input = document.getElementById('refLinkInput');
    if (!input) return;
    navigator.clipboard.writeText(input.value).then(function() {
        var span = document.getElementById('copyRefBtnText');
        if (span) span.textContent = 'Copied!';
        btn.classList.add('btn-outline-dark');
        btn.classList.remove('btn-accent');
        setTimeout(function() {
            if (span) span.textContent = 'Copy';
            btn.classList.add('btn-accent');
            btn.classList.remove('btn-outline-dark');
        }, 2000);
    });
}
</script>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
