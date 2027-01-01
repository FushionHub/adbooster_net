<?php declare(strict_types=1);
require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';
require_once __DIR__ . '/modules/AsyncQueue.php';
require_once __DIR__ . '/modules/rate_sheet.php';

$pageTitle = 'Edit Campaign — ' . get_setting('site_name', 'Adsbooster.net');

$userId = current_user_id();
$campaignId = (int)($_GET['id'] ?? 0);
if ($campaignId <= 0) {
    set_flash('error', 'Campaign not found.');
    redirect(url('dashboard'));
}

$campaign = db()->fetch("SELECT * FROM ad_campaigns WHERE id = ? AND user_id = ?", [$campaignId, $userId]);
if (!$campaign) {
    set_flash('error', 'Campaign not found.');
    redirect(url('dashboard'));
}

$spec = [];
if (!empty($campaign['targeting_spec'])) {
    $decoded = is_string($campaign['targeting_spec']) ? json_decode($campaign['targeting_spec'], true) : $campaign['targeting_spec'];
    if (is_array($decoded)) {
        $spec = $decoded;
    }
}

$errors = [];

// The status a campaign currently holds is always selectable — a campaign
// that is still 'pending' must not be forced to 'active' just to edit its
// copy. Only 'active'/'paused' are real toggle requests.
$allowedStatuses = ['active', 'paused'];
$currentStatus = (string)($campaign['status'] ?? '');
if ($currentStatus !== '' && !in_array($currentStatus, $allowedStatuses, true)) {
    $allowedStatuses[] = $currentStatus;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        $errors[] = 'Invalid security token. Please try again.';
    } elseif (($_POST['action'] ?? '') === 'undo_autopilot') {
        // 1-click Undo/Rollback of an autopilot decision (master prompt
        // §6.2): reverses via the queue only — local state still follows
        // the gateway confirmation, never the click. The audit row is
        // append-only; a decision row references it.
        $auditId = (int)($_POST['audit_id'] ?? 0);
        $row = $auditId > 0 ? db()->fetchOne(
            "SELECT * FROM audit_logs WHERE id = ? AND user_id = ? AND entity_type = 'ad_campaign' AND entity_id = ?",
            [$auditId, $userId, (string)$campaignId]
        ) : null;
        if (!$row || ($row['actor_type'] ?? '') !== 'ai_autopilot') {
            set_flash('error', 'That audit entry cannot be undone (not found, not yours, or not an autopilot action).');
            redirect(url('edit-campaign', ['id' => $campaignId]));
        }
        $diff = json_decode((string)($row['diff_json'] ?? ''), true) ?: [];
        require_once __DIR__ . '/modules/audit_log.php';
        $jobId = 0;
        if (($row['action'] ?? '') === 'autopilot_kill_queued' && ($campaign['status'] ?? '') === 'paused') {
            $jobId = AsyncQueue::push($userId, 'zernio_toggle_status', [
                'internal_campaign_id' => $campaignId,
                'zernio_campaign_id' => (string)($campaign['zernio_campaign_id'] ?? ''),
                'target_status' => 'active',
            ], null, 'campaign-toggle:' . $campaignId);
        } elseif (($row['action'] ?? '') === 'autopilot_scale_queued' && (float)($diff['from_ngn'] ?? 0) > 0) {
            $jobId = AsyncQueue::push($userId, 'zernio_set_budget', [
                'internal_campaign_id' => $campaignId,
                'zernio_campaign_id' => (string)($campaign['zernio_campaign_id'] ?? ''),
                'new_budget_ngn' => (float)$diff['from_ngn'],
                'new_budget_type' => (string)($campaign['budget_type'] ?? 'daily'),
                'change_token' => bin2hex(random_bytes(8)),
            ], null, 'campaign-budget:' . $campaignId);
        }
        if ($jobId > 0) {
            audit_write('user', $userId, $userId, 'autopilot_action_undone', 'ad_campaign', $campaignId, [
                'undoes_audit_id' => $auditId, 'job_id' => $jobId,
                'reason' => 'Owner undid the autopilot decision from Change History; reversal queued.',
            ]);
            set_flash('success', 'Undo queued (job #' . $jobId . ') — the campaign reverts when the gateway confirms.');
        } else {
            set_flash('error', 'This action cannot be undone right now (campaign state no longer matches it). Nothing was queued.');
        }
        redirect(url('edit-campaign', ['id' => $campaignId]));
    } else {
        $campaignName = trim($_POST['campaign_name'] ?? '');
        $objective = trim($_POST['objective'] ?? '');
        $budgetType = trim($_POST['budget_type'] ?? '');
        $budgetAmount = trim($_POST['budget_amount'] ?? '');
        $status = trim($_POST['status'] ?? '');
        $headline = trim($_POST['headline'] ?? '');
        $primaryText = trim($_POST['primary_text'] ?? '');
        $destinationUrl = trim($_POST['destination_url'] ?? '');
        $ageMin = trim($_POST['age_min'] ?? '');
        $ageMax = trim($_POST['age_max'] ?? '');
        $geo = trim($_POST['geo'] ?? '');
        $interests = trim($_POST['interests'] ?? '');
        $bidStrategy = strtoupper(trim((string)($_POST['bid_strategy'] ?? '')));
        $bidAmount = is_scalar($_POST['bid_amount'] ?? null) ? (float)$_POST['bid_amount'] : 0.0;
        $roasFloor = is_scalar($_POST['roas_average_floor'] ?? null) ? (float)$_POST['roas_average_floor'] : 0.0;
        if ($bidStrategy !== '' && !in_array($bidStrategy, ThirdPartyGateway::BID_STRATEGIES, true)) {
            $errors[] = 'Please select a valid bid strategy.';
        }
        if ($bidAmount < 0 || $roasFloor < 0) {
            $errors[] = 'Bid amount and ROAS floor cannot be negative.';
        }

        $validObjectives = ['brand_awareness', 'reach', 'traffic', 'engagement', 'leads', 'conversions', 'sales', 'app_installs'];

        if ($campaignName === '') {
            $errors[] = 'Campaign name is required.';
        }
        if (!in_array($objective, $validObjectives, true)) {
            $errors[] = 'Please select a valid objective.';
        }
        if (!in_array($budgetType, ['daily', 'lifetime'], true)) {
            $errors[] = 'Please select a valid budget type.';
        }
        if (!is_numeric($budgetAmount) || (float)$budgetAmount <= 0) {
            $errors[] = 'Please enter a valid budget amount.';
        } elseif ((float)$budgetAmount < RateSheet::minimumDailyBudgetNgn()) {
            $errors[] = 'The budget must be at least ' . price_ngn_fmt(RateSheet::minimumDailyBudgetNgn())
                . ' — the ad network does not accept campaigns below that.';
        }
        if (!in_array($status, $allowedStatuses, true)) {
            $errors[] = 'Please select a valid status.';
        }
        if ($destinationUrl !== '' && !filter_var($destinationUrl, FILTER_VALIDATE_URL)) {
            $errors[] = 'Please enter a valid destination URL.';
        }
        if ($ageMin !== '' && (!is_numeric($ageMin) || (int)$ageMin < 13 || (int)$ageMin > 100)) {
            $errors[] = 'Min age must be between 13 and 100.';
        }
        if ($ageMax !== '' && (!is_numeric($ageMax) || (int)$ageMax < 13 || (int)$ageMax > 100)) {
            $errors[] = 'Max age must be between 13 and 100.';
        }
        if ($ageMin !== '' && $ageMax !== '' && (int)$ageMin > (int)$ageMax) {
            $errors[] = 'Min age cannot be greater than max age.';
        }

        if (empty($errors)) {
            try {

                $persistStatus = $status;
                // Asynchronize status Synchronization With The Zernio Ad Engine.
                // When mapped and the requested status differs from the confirmed
                // one, we enqueue the toggle; the local status stays at the last
                // gateway-confirmed value until cron/queue_worker.php reports
                // Zernio's confirmation — the table never diverges from Zernio.
                if (!empty($campaign['zernio_campaign_id']) && $status !== ($campaign['status'] ?? '')) {
                    if (!class_exists('AsyncQueue')) {
                        require_once __DIR__ . '/modules/AsyncQueue.php';
                    }
                    $jobId = AsyncQueue::push((int)$userId, 'zernio_toggle_status', [
                        'internal_campaign_id' => (int)$campaignId,
                        'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
                        'target_status'        => $status,
                    ], null, 'campaign-toggle:' . (int)$campaignId);

                    if ($jobId > 0) {
                        $persistStatus = (string)($campaign['status'] ?? $status);
                        set_flash('info', 'Status change queued for Zernio (job #' . $jobId . ') — the confirmed status below is kept until the gateway confirms the change. All other fields were saved.');
                    } else {
                        $persistStatus = (string)($campaign['status'] ?? $status);
                        $errors[] = 'Background queue temporarily unavailable — the previously confirmed status was kept. All other fields were saved.';
                    }
                }

                // ── Budget + wallet ─────────────────────────────────────
                // The budget is ₦ and the wallet is the spend ceiling. What a
                // campaign commits is daily × timeline days (a lifetime budget
                // commits its full amount) — the same number the launcher
                // debited and the worker refunds if the launch is rejected.

                $campaignDays    = (int)($_POST['campaign_days'] ?? ($spec['campaign_days'] ?? 30));
                if (!in_array($campaignDays, RateSheet::durationOptions(), true)) {
                    $campaignDays = max(1, (int)($spec['campaign_days'] ?? 30));
                }
                $oldBudgetType   = RateSheet::normalizeBudgetType((string)($campaign['budget_type'] ?? 'daily'));
                $oldBudgetAmount = (float)($campaign['budget_amount'] ?? 0);

                // The wallet delta is computed from the REMAINING commitment
                // (the same rule the worker applies): a campaign that has run
                // for a few days may only be re-priced for the days left.
                $isLive       = !empty($campaign['zernio_campaign_id']);
                $change       = RateSheet::budgetChangeDelta(
                    $campaign,
                    $spec,
                    (float)$budgetAmount,
                    $budgetType,
                    $campaignDays,
                    $isLive ? AsyncQueue::campaignSpendNgn((int)$campaignId) : null
                );
                if (!empty($change['expired'])) {
                    $errors[] = 'The prepaid commitment for this campaign has ended, so its budget can no longer be changed. Start a new campaign to spend more.';
                }
                $walletDelta     = (float)$change['delta_ngn'];
                $newCommitted    = (float)$change['new_remaining_ngn'];

                // A budget change is more than a wallet movement: the amount,
                // the budget STRUCTURE and the timeline can all change while
                // the committed amount stays the same (daily ₦15,000 × 30
                // days == lifetime ₦450,000). The wallet delta decides
                // whether money moves; this decides whether the campaign
                // changes at all.
                $currentDays     = (int)($spec['campaign_days'] ?? 30);
                $structureChanged = ($budgetType !== $oldBudgetType)
                    || (round((float)$budgetAmount, 2) !== round($oldBudgetAmount, 2))
                    || ($campaignDays !== $currentDays);
                $budgetChanged   = $structureChanged || abs($walletDelta) >= 0.01;

                // Preserve every key already in the spec (launch fee, refund
                // marker, gateway routing, timeline). The editable targeting
                // fields are merged INTO it — replacing the whole JSON used
                // to erase the refund marker and the launch fee.
                $newSpec = $spec;
                $newSpec['age_min']   = $ageMin !== '' ? (int)$ageMin : null;
                $newSpec['age_max']   = $ageMax !== '' ? (int)$ageMax : null;
                $newSpec['geo']       = $geo;
                $newSpec['interests'] = $interests;

                $budgetJobId  = 0;

                if ($budgetChanged && $isLive && empty($errors)) {
                    // A live campaign is changed on the ad network FIRST: the
                    // gateway confirms the new budget, and only then do the
                    // local row and the wallet follow (worker-side).
                    $wallet  = db()->fetchOne("SELECT ad_credits FROM users WHERE id = ?", [$userId]);
                    $balance = (float)($wallet['ad_credits'] ?? 0);
                    if ($walletDelta > 0 && $balance < $walletDelta) {
                        $errors[] = 'Not enough ad credits: this change needs ' . price_ngn_fmt($walletDelta)
                            . ' more and your wallet holds ' . price_ngn_fmt($balance) . '. The live budget was left unchanged.';
                    } else {
                        if (!class_exists('AsyncQueue')) {
                            require_once __DIR__ . '/modules/AsyncQueue.php';
                        }
                        // A newer budget request SUPERSEDES an older pending
                        // one (same queue key) instead of being dropped.
                        $budgetJob = AsyncQueue::pushSuperseding((int)$userId, 'zernio_set_budget', [
                            'internal_campaign_id' => (int)$campaignId,
                            'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
                            'new_budget_ngn'       => (float)$budgetAmount,
                            'new_budget_type'      => $budgetType,
                            'campaign_days'        => $campaignDays,
                            'change_token'         => bin2hex(random_bytes(8)),
                        ], null, 'campaign-budget:' . (int)$campaignId);
                        $budgetJobId = (int)($budgetJob['job_id'] ?? 0);

                        if ($budgetJobId <= 0) {
                            $errors[] = 'The background queue is unavailable, so the budget change was not applied.';
                        } elseif (($budgetJob['status'] ?? '') === 'busy') {
                            $errors[] = 'A budget change for this campaign is already being processed. Wait for it to finish, then try again.';
                            $budgetJobId = 0;
                        }
                    }
                }

                // ── Live name/bidding patch ─────────────────────────────
                // Name and bidding live on Zernio (PATCH /v2/campaigns/{id}):
                // for a mapped campaign they are queued and applied locally
                // by the worker only on gateway confirmation (same rule as
                // budget/status). Copy fields have no campaign-level patch
                // in V2, so they remain Adsbooster-record edits (noted in UI).
                $patchJobId = 0;
                $nameOrBidChanged = trim((string)($campaign['campaign_name'] ?? '')) !== $campaignName
                    || $bidStrategy !== (string)($spec['bid_strategy'] ?? '')
                    || abs($bidAmount - (float)($spec['bid_amount'] ?? 0)) > 0.001
                    || abs($roasFloor - (float)($spec['roas_average_floor'] ?? 0)) > 0.001;
                if ($nameOrBidChanged && $isLive && empty($errors)) {
                    $patchJob = AsyncQueue::pushSuperseding((int)$userId, 'zernio_update_campaign', [
                        'internal_campaign_id' => (int)$campaignId,
                        'fields' => array_filter([
                            'name' => $campaignName,
                            'bid_strategy' => $bidStrategy,
                            'bid_amount' => $bidAmount > 0 ? $bidAmount : null,
                            'roas_average_floor' => $roasFloor > 0 ? $roasFloor : null,
                        ], static fn ($v): bool => $v !== null && $v !== ''),
                    ], null, 'campaign-update:' . (int)$campaignId);
                    $patchJobId = (int)($patchJob['job_id'] ?? 0);
                    if ($patchJobId <= 0) {
                        $errors[] = 'The background queue is unavailable, so the name/bidding change was not sent to Zernio.';
                    } elseif (($patchJob['status'] ?? '') === 'busy') {
                        $errors[] = 'A name/bidding change for this campaign is already being processed. Wait for it to finish, then try again.';
                        $patchJobId = 0;
                    }
                } elseif ($nameOrBidChanged && !$isLive) {
                    // Not launched yet: name applies locally now; bidding
                    // rides the spec the launch worker reads at dispatch.
                    $newSpec['bid_strategy'] = $bidStrategy;
                    $newSpec['bid_amount'] = $bidAmount;
                    $newSpec['roas_average_floor'] = $roasFloor;
                }

                if (empty($errors)) {
                    $campaignUpdate = [
                        'campaign_name' => ($nameOrBidChanged && $isLive && $patchJobId > 0)
                            ? (string)($campaign['campaign_name'] ?? $campaignName)
                            : $campaignName,
                        'objective' => $objective,
                        'status' => $persistStatus,
                        'headline' => $headline !== '' ? $headline : null,
                        'primary_text' => $primaryText !== '' ? $primaryText : null,
                        'destination_url' => $destinationUrl !== '' ? $destinationUrl : null,
                        'targeting_spec' => json_encode($newSpec),
                    ];

                    if ($budgetChanged && !$isLive) {
                        // Not launched yet → the change is applied locally and
                        // the wallet follows immediately (the launch worker
                        // reads the row when it runs).
                        $campaignUpdate['budget_type']      = $budgetType;
                        $campaignUpdate['budget_amount']    = (float)$budgetAmount;
                        // One definition of the commitment + pacing record
                        // (shared with the launcher, the API and the worker).
                        $newSpec = array_merge($newSpec, RateSheet::commitmentSpec(
                            (float)$budgetAmount,
                            $budgetType,
                            $campaignDays,
                            $newSpec['commitment_started_at'] ?? null,
                            $newCommitted
                        ));
                        $newSpec['launch_fee_ngn']       = $newCommitted;
                        $campaignUpdate['targeting_spec'] = json_encode($newSpec);

                        db()->query("BEGIN");
                        try {
                            if ($walletDelta > 0) {
                                $affected = db()->query(
                                    "UPDATE users SET ad_credits = ad_credits - ? WHERE id = ? AND ad_credits >= ?",
                                    [$walletDelta, $userId, $walletDelta]
                                )->rowCount();
                                if ($affected < 1) {
                                    throw new \RuntimeException('insufficient ad credits');
                                }
                            } elseif ($walletDelta < 0) {
                                db()->query(
                                    "UPDATE users SET ad_credits = ad_credits + ? WHERE id = ?",
                                    [abs($walletDelta), $userId]
                                );
                            }
                            db()->update('ad_campaigns', $campaignUpdate, 'id = ? AND user_id = ?', [$campaignId, $userId]);
                            db()->query("COMMIT");
                        } catch (\Throwable $walletErr) {
                            db()->query("ROLLBACK");
                            throw $walletErr;
                        }
                    } else {
                        db()->update('ad_campaigns', $campaignUpdate, 'id = ? AND user_id = ?', [$campaignId, $userId]);
                    }

                    try {
                        require_once __DIR__ . '/modules/notification_service.php';
                        NotificationService::create((int)$userId, 'campaign', 'Campaign Updated', 'Campaign "' . $campaignName . '" was updated.');
                    } catch (\Throwable $e) {
                        error_log('Campaign notification failed: ' . $e->getMessage());
                    }

                    if ($budgetJobId > 0 || $patchJobId > 0) {
                        $parts = [];
                        if ($budgetJobId > 0) {
                            $parts[] = 'the new budget was sent to Zernio (job #' . $budgetJobId . ')';
                        }
                        if ($patchJobId > 0) {
                            $parts[] = 'the name/bidding change was sent to Zernio (job #' . $patchJobId . ')';
                        }
                        set_flash('success', 'Campaign updated — ' . implode(' and ', $parts) . '. The local record follows when the gateway confirms.');
                    } elseif ($budgetChanged) {
                        set_flash('success', 'Campaign updated. Your ad credits were adjusted for the new budget.');
                    } else {
                        set_flash('success', 'Campaign updated successfully.');
                    }
                    redirect(url('dashboard'));
                }
            } catch (\Throwable $e) {
                error_log('Edit campaign failed: ' . $e->getMessage());
                if ($e->getMessage() === 'insufficient ad credits') {
                    $errors[] = 'Not enough ad credits for the new budget. Please top up your wallet first.';
                } else {
                    $errors[] = 'Failed to update campaign. Please try again.';
                }
            }
        }

        // Re-render with submitted values on error
        $campaign['campaign_name'] = $campaignName;
        $campaign['objective'] = $objective;
        $campaign['budget_type'] = $budgetType;
        $campaign['budget_amount'] = $budgetAmount;
        $campaign['status'] = $status;
        $campaign['headline'] = $headline;
        $campaign['primary_text'] = $primaryText;
        $campaign['destination_url'] = $destinationUrl;
        $spec = ['age_min' => $ageMin, 'age_max' => $ageMax, 'geo' => $geo, 'interests' => $interests];
    }
}

require_once __DIR__ . '/includes/app_header.php';

$creativeUrl = trim((string)($campaign['creative_media_url'] ?? ''));
$creativeExt = strtolower(pathinfo($creativeUrl, PATHINFO_EXTENSION));
$isVideo = in_array($creativeExt, ['mp4', 'mov', 'webm'], true);
$objectiveLabels = [
    'brand_awareness' => 'Brand Awareness', 'reach' => 'Reach', 'traffic' => 'Traffic',
    'engagement' => 'Engagement', 'leads' => 'Lead Generation', 'conversions' => 'Conversions',
    'sales' => 'Sales', 'app_installs' => 'App Installs',
];
$statusBadge = ($campaign['status'] ?? '') === 'active' ? 'badge-active' : 'badge-inactive';
?>

<h1 class="page-title">Edit Campaign</h1>
<p class="page-subtitle">Update <strong><?= e($campaign['campaign_name'] ?? 'campaign') ?></strong> <span class="badge-status <?= $statusBadge ?>" style="margin-left:8px"><?= e(ucfirst($campaign['status'] ?? '')) ?></span></p>

<?php if (!empty($errors)): ?>
<div class="alert alert-danger" role="alert">
    <ul style="margin:0;padding-left:18px">
        <?php foreach ($errors as $err): ?>
        <li><?= e($err) ?></li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div style="display:grid;grid-template-columns:2fr 1fr;gap:24px;align-items:start">
    <div class="card-dark">
        <h5 style="margin-bottom:20px"><i class="ph ph-megaphone" style="margin-right:8px"></i>Campaign Details</h5>
        <form method="POST" action="<?= url('edit-campaign') . '?id=' . (int)$campaignId ?>">
            <?= csrf_field() ?>
            <div style="margin-bottom:16px">
                <label for="campaign_name" class="form-label">Campaign Name</label>
                <input type="text" id="campaign_name" name="campaign_name" class="form-control" value="<?= e((string)($campaign['campaign_name'] ?? '')) ?>" required placeholder="e.g. Summer Sale 2026">
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px">
                <div>
                    <label for="objective" class="form-label">Objective</label>
                    <select id="objective" name="objective" class="form-select" required>
                        <option value="">Choose objective...</option>
                        <?php foreach ($objectiveLabels as $val => $label): ?>
                        <option value="<?= e($val) ?>" <?= ($campaign['objective'] ?? '') === $val ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="status" class="form-label">Status</label>
                    <select id="status" name="status" class="form-select" required>
                        <?php if (!in_array($currentStatus, ['active', 'paused'], true)): ?>
                            <option value="<?= e($currentStatus) ?>" selected><?= e(ucfirst($currentStatus)) ?> (current)</option>
                        <?php endif; ?>
                        <option value="active" <?= ($campaign['status'] ?? '') === 'active' ? 'selected' : '' ?>>Active</option>
                        <option value="paused" <?= ($campaign['status'] ?? '') === 'paused' ? 'selected' : '' ?>>Paused</option>
                    </select>
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px">
                <div>
                    <label for="budget_type" class="form-label">Budget Type</label>
                    <select id="budget_type" name="budget_type" class="form-select" required>
                        <option value="daily" <?= ($campaign['budget_type'] ?? '') === 'daily' ? 'selected' : '' ?>>Daily</option>
                        <option value="lifetime" <?= ($campaign['budget_type'] ?? '') === 'lifetime' ? 'selected' : '' ?>>Lifetime</option>
                    </select>
                </div>
                <div>
                    <label for="budget_amount" class="form-label">Budget Amount (₦ NGN)</label>
                    <input type="number" id="budget_amount" name="budget_amount" class="form-control" step="0.01" min="1" value="<?= e((string)($campaign['budget_amount'] ?? '')) ?>" required placeholder="0.00">
                </div>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:16px">
                <div>
                    <label for="bid_strategy" class="form-label">Bid Strategy</label>
                    <select id="bid_strategy" name="bid_strategy" class="form-select">
                        <option value="">Automatic (network default)</option>
                        <?php foreach (ThirdPartyGateway::BID_STRATEGIES as $bs): ?>
                        <option value="<?= e($bs) ?>" <?= ((string)($spec['bid_strategy'] ?? '')) === $bs ? 'selected' : '' ?>><?= e(ucwords(strtolower(str_replace('_', ' ', $bs)))) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label for="bid_amount" class="form-label">Bid / Cost Cap</label>
                    <input type="number" id="bid_amount" name="bid_amount" class="form-control" step="0.01" min="0" value="<?= e((string)($spec['bid_amount'] ?? '')) ?>" placeholder="Ad-account currency">
                </div>
                <div>
                    <label for="roas_average_floor" class="form-label">Min ROAS Floor</label>
                    <input type="number" id="roas_average_floor" name="roas_average_floor" class="form-control" step="0.1" min="0" value="<?= e((string)($spec['roas_average_floor'] ?? '')) ?>" placeholder="e.g. 2.0">
                </div>
            </div>
            <?php if (!empty($campaign['zernio_campaign_id'])): ?>
            <div class="alert alert-info" style="font-size:13px">
                This campaign is live on the ad network. Name, budget, bidding and status changes are sent to Zernio and applied here only after the gateway confirms. Headline, primary text, destination, objective and free-text audience fields are saved to your Adsbooster record — Zernio V2 has no campaign-level patch for ad creative copy, so change the live creative itself in Ads Manager.
            </div>
            <?php endif; ?>
            <div style="margin-bottom:16px">
                <label for="headline" class="form-label">Headline</label>
                <input type="text" id="headline" name="headline" class="form-control" value="<?= e((string)($campaign['headline'] ?? '')) ?>" maxlength="150" placeholder="Compelling headline...">
            </div>
            <div style="margin-bottom:16px">
                <label for="primary_text" class="form-label">Primary Text</label>
                <textarea id="primary_text" name="primary_text" rows="4" class="form-control" placeholder="Write your ad copy here..."><?= e((string)($campaign['primary_text'] ?? '')) ?></textarea>
            </div>
            <div style="margin-bottom:16px">
                <label for="destination_url" class="form-label">Destination URL</label>
                <input type="url" id="destination_url" name="destination_url" class="form-control" value="<?= e((string)($campaign['destination_url'] ?? '')) ?>" placeholder="https://example.com">
            </div>
            <hr class="divider">
            <h6 style="margin-bottom:16px">Targeting</h6>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:16px;margin-bottom:16px">
                <div>
                    <label for="age_min" class="form-label">Min Age</label>
                    <input type="number" id="age_min" name="age_min" class="form-control" min="13" max="100" value="<?= e((string)($spec['age_min'] ?? '')) ?>" placeholder="18">
                </div>
                <div>
                    <label for="age_max" class="form-label">Max Age</label>
                    <input type="number" id="age_max" name="age_max" class="form-control" min="13" max="100" value="<?= e((string)($spec['age_max'] ?? '')) ?>" placeholder="65">
                </div>
            </div>
            <div style="margin-bottom:16px">
                <label for="geo" class="form-label">Geographic Targeting</label>
                <input type="text" id="geo" name="geo" class="form-control" value="<?= e((string)($spec['geo'] ?? '')) ?>" placeholder="e.g. United States, Nigeria">
            </div>
            <div style="margin-bottom:24px">
                <label for="interests" class="form-label">Interests</label>
                <input type="text" id="interests" name="interests" class="form-control" value="<?= e((string)($spec['interests'] ?? '')) ?>" placeholder="e.g. Fitness, Technology, Fashion">
            </div>
            <div style="display:flex;gap:12px">
                <button type="submit" class="btn-accent"><i class="ph ph-check"></i>Save Changes</button>
                <a href="<?= url('dashboard') ?>" class="btn-outline-dark">Cancel</a>
            </div>
        </form>
    </div>

    <div class="card-dark">
        <h6 style="margin-bottom:16px"><i class="ph ph-eye" style="margin-right:6px"></i>Creative Preview</h6>
        <?php if ($creativeUrl !== ''): ?>
            <?php if ($isVideo): ?>
            <video src="<?= BASE_URL ?>/<?= e(ltrim($creativeUrl, '/')) ?>" controls style="width:100%;border-radius:var(--radius-sm);border:1px solid var(--border)"></video>
            <?php else: ?>
            <img src="<?= BASE_URL ?>/<?= e(ltrim($creativeUrl, '/')) ?>" alt="Creative preview" style="width:100%;border-radius:var(--radius-sm);border:1px solid var(--border);object-fit:cover">
            <?php endif; ?>
            <p style="font-size:12px;color:var(--fg3);margin:12px 0 0;word-break:break-all"><?= e($creativeUrl) ?></p>
        <?php else: ?>
            <div class="empty-state" style="padding:24px">
                <i class="ph ph-image"></i>
                <p>No creative attached to this campaign.</p>
            </div>
        <?php endif; ?>
        <hr class="divider">
        <div style="font-size:13px;color:var(--fg2);display:flex;flex-direction:column;gap:8px">
            <div style="display:flex;justify-content:space-between"><span>Platform</span><span class="badge-status badge-info"><?= e(ucfirst((string)($campaign['campaign_type'] ?? ''))) ?></span></div>
            <div style="display:flex;justify-content:space-between"><span>Created</span><span style="color:var(--fg)"><?= e(date('M d, Y', strtotime((string)($campaign['created_at'] ?? 'now')))) ?></span></div>
        </div>
        <hr class="divider">
        <h6 style="margin-bottom:12px"><i class="ph ph-clock-counter-clockwise" style="margin-right:6px"></i>Change History</h6>
        <?php
        $history = [];
        try {
            $history = db()->fetchAll(
                "SELECT id, actor_type, action, diff_json, created_at FROM audit_logs
                  WHERE entity_type = 'ad_campaign' AND entity_id = ? AND user_id = ?
                  ORDER BY created_at DESC LIMIT 15",
                [(string)$campaignId, $userId]
            );
        } catch (\Throwable $e) { $history = []; }
        ?>
        <?php if ($history === []): ?>
            <p style="font-size:13px;color:var(--fg3);margin:0">No recorded autonomous or confirmed changes yet. Pauses, budget moves and edits confirmed by the gateway will appear here.</p>
        <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:10px">
                <?php foreach ($history as $h): $hDiff = json_decode((string)($h['diff_json'] ?? ''), true) ?: []; ?>
                <div style="font-size:13px">
                    <div style="color:var(--fg);font-weight:600"><?= e((string)($h['action'] ?? '')) ?> <span style="color:var(--fg3);font-weight:400">· <?= e((string)($h['actor_type'] ?? '')) ?></span></div>
                    <?php if (!empty($hDiff['reason'])): ?><div style="color:var(--fg2)"><?= e((string)$hDiff['reason']) ?></div><?php endif; ?>
                    <div style="color:var(--fg3);font-size:12px"><?= e(date('M d, Y H:i', strtotime((string)($h['created_at'] ?? 'now')))) ?></div>
                    <?php if (($h['actor_type'] ?? '') === 'ai_autopilot' && in_array((string)($h['action'] ?? ''), ['autopilot_kill_queued', 'autopilot_scale_queued'], true)): ?>
                    <form method="POST" action="<?= url('edit-campaign', ['id' => $campaignId]) ?>" style="margin-top:4px" onsubmit="return confirm('Undo this autopilot action? The reversal is queued and applies only on gateway confirmation.')">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="undo_autopilot">
                        <input type="hidden" name="audit_id" value="<?= (int)($h['id'] ?? 0) ?>">
                        <button type="submit" class="btn-outline-dark btn-sm"><i class="ph ph-arrow-counter-clockwise"></i> Undo</button>
                    </form>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<style>
@media(max-width:767.98px){div[style*="grid-template-columns:2fr 1fr"]{grid-template-columns:1fr !important}div[style*="grid-template-columns:1fr 1fr"]{grid-template-columns:1fr !important}}
</style>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
