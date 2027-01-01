<?php declare(strict_types=1);
/**
 * Creator Campaigns (§7F) — documented Zernio creator-campaign surface.
 *
 * Listing reads live Zernio state (GET /v2/creator-campaigns) and is
 * only rendered in live mode; in sandbox it explains itself instead of
 * showing invented campaigns. Creation is queued to the worker
 * (POST /v2/creator-campaigns) with economics built from the documented
 * per-type fields only. Payout settlement via Zernio treasury is not
 * offered (needs a saved payout card) — campaigns here settle `none`
 * (you pay creators outside Zernio and record it) or `external`.
 * Escrow bounties (Bounties section) remain the on-platform payout rail.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';
require_once __DIR__ . '/modules/AsyncQueue.php';
require_once __DIR__ . '/modules/step_up.php';

$pageTitle = 'Creator Campaigns — ' . get_setting('site_name', 'Adsbooster.net');
$userId = (int)current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token.');
        redirect(url('creator-campaigns'));
    }

    // Lifecycle / moderation actions (§7F slice 2): queued worker jobs,
    // ownership re-verified by the worker against the live campaign.
    if (trim((string)($_POST['moderation_action'] ?? '')) !== '') {
        $modAction = trim((string)$_POST['moderation_action']);
        $campaignId = trim((string)($_POST['campaign_id'] ?? ''));
        $subjectId = trim((string)($_POST['subject_id'] ?? ''));
        $allowed = ['activate', 'pause', 'close', 'invite_link', 'participant_approve', 'participant_deny',
            'participant_remove', 'submission_approve', 'submission_reject', 'submission_reopen',
            'sample_approve', 'sample_decline', 'sample_ship'];
        if (!in_array($modAction, $allowed, true) || $campaignId === '') {
            set_flash('error', 'Unknown creator action.');
            redirect(url('creator-campaigns') . '?campaign=' . urlencode($campaignId));
        }
        if (in_array($modAction, ['close'], true)) {
            require_step_up('creator_campaign_close');
        }
        $body = [];
        if ($modAction === 'submission_reject') {
            $body['reason'] = trim((string)($_POST['reason'] ?? ''));
            if ($body['reason'] === '') {
                set_flash('error', 'A rejection reason is required.');
                redirect(url('creator-campaigns') . '?campaign=' . urlencode($campaignId));
            }
        }
        if ($modAction === 'sample_ship') {
            $body['trackingUrl'] = trim((string)($_POST['tracking_url'] ?? '')) ?: null;
        }
        $jobId = AsyncQueue::push($userId, 'zernio_creator_action', [
            'action'      => $modAction,
            'campaign_id' => $campaignId,
            'subject_id'  => $subjectId,
            'body'        => $body,
        ]);
        if ($jobId > 0) {
            set_flash('success', 'Action queued (job #' . $jobId . ') — the worker verifies campaign ownership, then Zernio applies it.');
        } else {
            set_flash('error', 'Action could NOT be queued.');
        }
        redirect(url('creator-campaigns') . '?campaign=' . urlencode($campaignId));
    }
    $econ = ['type' => trim((string)($_POST['econ_type'] ?? ''))];
    foreach ([
        'budget_cents', 'rate_per_1k_cents', 'min_views_to_earn', 'per_approved_post_cents',
        'max_posts_per_participant', 'amount_cents', 'required_approved_posts',
        'percent_of_sales_bps', 'per_order_cents', 'min_views_to_qualify',
        'rate_bps', 'cents_per_unit', 'max_payout_per_post_cents', 'code_discount_percent',
    ] as $k) {
        $v = trim((string)($_POST[$k] ?? ''));
        if ($v !== '') {
            $econ[$k] = (int)$v;
        }
    }
    foreach (['metric', 'period', 'mode', 'attribution', 'max_posts_period'] as $k) {
        $v = trim((string)($_POST[$k] ?? ''));
        if ($v !== '') {
            $econ[$k] = $v;
        }
    }
    $platforms = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['platforms'] ?? '')))));
    $jobId = AsyncQueue::push($userId, 'zernio_create_creator_campaign', [
        'name'                  => trim((string)($_POST['campaign_name'] ?? '')),
        'brand_name'            => trim((string)($_POST['brand_name'] ?? '')),
        'economics'             => $econ,
        'settlement'            => trim((string)($_POST['settlement'] ?? 'none')) ?: 'none',
        'platforms'             => $platforms !== [] ? $platforms : null,
        'store_account_id'      => trim((string)($_POST['store_account_id'] ?? '')) ?: null,
        'landing_url'           => trim((string)($_POST['landing_url'] ?? '')) ?: null,
        'code_discount_percent' => isset($_POST['code_discount_percent']) && trim((string)$_POST['code_discount_percent']) !== '' ? (int)$_POST['code_discount_percent'] : null,
    ]);
    if ($jobId > 0) {
        set_flash('success', 'Campaign creation queued (job #' . $jobId . ') — the worker creates it on Zernio; it appears below only after confirmation.');
    } else {
        set_flash('error', 'Campaign could NOT be queued — nothing was created.');
    }
    redirect(url('creator-campaigns'));
}

$sandbox = ThirdPartyGateway::isSandboxMode('zernio');
$campaigns = [];
$listNote = '';
if ($sandbox) {
    $listNote = 'Sandbox mode (no live Zernio key): campaign lists are unavailable here rather than simulated. The creation form still queues jobs for the worker once a live key is configured.';
} else {
    try {
        $profileId = ThirdPartyGateway::userZernioProfileId($userId, 'ads');
        if ($profileId !== '' && $profileId !== 'sim_profile') {
            $res = ThirdPartyGateway::listCreatorCampaigns(['profile_id' => $profileId, 'limit' => 50]);
            if (!empty($res['success']) && empty($res['data']['simulated']) && is_array($res['data']['data'] ?? null)) {
                $campaigns = $res['data']['data'];
            } else {
                $listNote = 'Could not read campaigns from Zernio right now (' . e(ThirdPartyGateway::describeFailure('zernio', is_array($res) ? $res : [])) . ').';
            }
        }
    } catch (\Throwable $e) {
        error_log('[creator-campaigns] list failed: ' . $e->getMessage());
        $listNote = 'Could not read campaigns right now. Please retry later.';
    }
}

require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:28px">
        <div>
            <h1 class="page-title">Creator Campaigns</h1>
            <p class="page-subtitle">Pay creators per post, per view, retainer, pool, commission or ad performance — run through Zernio. Escrow <a href="<?= url('bounties') ?>">Bounties</a> remain available for on-platform payouts.</p>
        </div>
    </div>

    <?php if ($listNote !== ''): ?>
        <div class="alert alert-warning"><?= e($listNote) ?></div>
    <?php endif; ?>

    <div class="card-dark" style="padding:24px;margin-bottom:24px">
        <h5 style="font-weight:700;margin-bottom:16px;color:var(--fg)">Your campaigns</h5>
        <?php if ($campaigns === []): ?>
            <p style="color:var(--fg3)">No campaigns returned by Zernio yet.</p>
        <?php else: ?>
            <?php foreach ($campaigns as $c): if (!is_array($c)) continue; ?>
                <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;border-bottom:1px solid var(--border);padding:10px 0">
                    <span><strong><?= e((string)($c['name'] ?? 'Untitled')) ?></strong> · <?= e((string)($c['brandName'] ?? '')) ?></span>
                    <span style="font-size:12px;color:var(--fg3)"><?= e((string)($c['status'] ?? '')) ?> · <?= e((string)($c['type'] ?? '')) ?></span>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <div class="card-dark" style="padding:24px">
        <h5 style="font-weight:700;margin-bottom:8px;color:var(--fg)">Create a campaign (draft)</h5>
        <p style="font-size:12px;color:var(--fg3);margin-bottom:16px">Created as a draft via the worker; activation and payout setup happen on Zernio. Budgets are in cents. Commission campaigns additionally need a store account plus a landing URL or discount code.</p>
        <form method="POST">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-md-4"><label class="form-label">Campaign name</label><input type="text" name="campaign_name" class="form-control" maxlength="200" required></div>
                <div class="col-md-4"><label class="form-label">Brand name</label><input type="text" name="brand_name" class="form-control" maxlength="200" required></div>
                <div class="col-md-4"><label class="form-label">Economics type</label>
                    <select name="econ_type" class="form-control" required>
                        <option value="per_post">Per approved post</option>
                        <option value="cpm">CPM (per 1k views)</option>
                        <option value="retainer">Retainer</option>
                        <option value="commission">Commission (store)</option>
                        <option value="pool">Pool</option>
                        <option value="ad_performance">Ad performance</option>
                    </select>
                </div>
                <div class="col-md-3"><label class="form-label">Budget (cents) *</label><input type="number" min="0" step="1" name="budget_cents" class="form-control" required></div>
                <div class="col-md-3"><label class="form-label">Per approved post (cents)</label><input type="number" min="0" step="1" name="per_approved_post_cents" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Min views to qualify</label><input type="number" min="0" step="1" name="min_views_to_qualify" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">CPM rate per 1k (cents)</label><input type="number" min="1" step="1" name="rate_per_1k_cents" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Min views to earn (CPM)</label><input type="number" min="0" step="1" name="min_views_to_earn" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Retainer amount (cents)</label><input type="number" min="1" step="1" name="amount_cents" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Retainer period</label><select name="period" class="form-control"><option value="">—</option><option value="week">week</option><option value="month">month</option><option value="once">once</option></select></div>
                <div class="col-md-3"><label class="form-label">Required approved posts</label><input type="number" min="0" step="1" name="required_approved_posts" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Commission bps / per order cents</label><span style="display:flex;gap:6px"><input type="number" min="0" step="1" name="percent_of_sales_bps" class="form-control" placeholder="bps"><input type="number" min="0" step="1" name="per_order_cents" class="form-control" placeholder="cents"></span></div>
                <div class="col-md-3"><label class="form-label">Metric (CPM / ad perf)</label><select name="metric" class="form-control"><option value="">—</option><option value="views">views</option><option value="engagements">engagements</option><option value="spend">spend</option><option value="purchases">purchases</option><option value="purchase_value">purchase_value</option><option value="clicks">clicks</option><option value="impressions">impressions</option></select></div>
                <div class="col-md-3"><label class="form-label">Ad perf rate bps / cents per unit</label><span style="display:flex;gap:6px"><input type="number" min="0" step="1" name="rate_bps" class="form-control" placeholder="bps"><input type="number" min="0" step="1" name="cents_per_unit" class="form-control" placeholder="cents"></span></div>
                <div class="col-md-3"><label class="form-label">Settlement</label><select name="settlement" class="form-control"><option value="none">none (pay outside Zernio)</option><option value="external">external (record payments)</option></select></div>
                <div class="col-md-3"><label class="form-label">Platforms (comma separated)</label><input type="text" name="platforms" class="form-control" placeholder="instagram,facebook,tiktok"></div>
                <div class="col-md-3"><label class="form-label">Store account id (commission)</label><input type="text" name="store_account_id" class="form-control"></div>
                <div class="col-md-3"><label class="form-label">Landing URL (commission)</label><input type="url" name="landing_url" class="form-control" placeholder="https://…"></div>
                <div class="col-md-3"><label class="form-label">Discount % (commission)</label><input type="number" min="0" max="100" step="1" name="code_discount_percent" class="form-control"></div>
            </div>
            <button type="submit" class="btn-accent btn-sm" style="margin-top:16px">Queue campaign creation</button>
        </form>
    </div>

    <!-- Campaign console (§7F slice 2): pick a campaign to moderate it -->
    <div class="card-dark" style="padding:24px;margin-top:24px">
        <h5 style="font-weight:700;margin-bottom:8px;color:var(--fg)">Campaign console</h5>
        <p style="font-size:12px;color:var(--fg3);margin-bottom:14px">Live lists come from Zernio. Every button queues a worker job that re-verifies the campaign belongs to your Zernio profile before acting. Closing a campaign requires a fresh 2FA step-up.</p>
        <form method="GET" style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px">
            <input type="text" name="campaign" class="form-control" style="max-width:360px" placeholder="Campaign ID" value="<?= e((string)($_GET['campaign'] ?? '')) ?>" required>
            <button type="submit" class="btn-outline-dark btn-sm">Load</button>
        </form>
        <?php if (!empty($_GET['campaign'])): $cid = trim((string)$_GET['campaign']); ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:18px">
            <?php foreach (['activate' => 'Activate', 'pause' => 'Pause', 'invite_link' => 'Create invite link'] as $act => $label): ?>
                <form method="POST"><?= csrf_field() ?><input type="hidden" name="moderation_action" value="<?= e($act) ?>"><input type="hidden" name="campaign_id" value="<?= e($cid) ?>"><button class="btn-outline-dark btn-sm" type="submit"><?= e($label) ?></button></form>
            <?php endforeach; ?>
            <form method="POST" onsubmit="return confirm('Close this campaign? This cannot be undone here.')"><?= csrf_field() ?><input type="hidden" name="moderation_action" value="close"><input type="hidden" name="campaign_id" value="<?= e($cid) ?>"><button class="btn-outline-dark btn-sm" type="submit">Close campaign</button></form>
        </div>
        <?php
        $consoleSections = [
            'participants' => 'Participants', 'submissions' => 'Submissions', 'samples' => 'Samples',
        ];
        foreach ($consoleSections as $kind => $label):
            $rows = [];
            if (!$sandbox) {
                try {
                    $r = match ($kind) {
                        'participants' => ThirdPartyGateway::listCreatorParticipants($cid, ['limit' => 20]),
                        'submissions' => ThirdPartyGateway::listCreatorSubmissions($cid, ['limit' => 20]),
                        default => ThirdPartyGateway::listCreatorSamples($cid, ['limit' => 20]),
                    };
                    if (!empty($r['success']) && empty($r['data']['simulated']) && is_array($r['data']['data'] ?? null)) {
                        $rows = $r['data']['data'];
                    }
                } catch (\Throwable $e) {
                    error_log('[creator-campaigns] console list failed: ' . $e->getMessage());
                }
            }
        ?>
            <h6 style="font-weight:700;color:var(--fg);margin:16px 0 8px"><?= e($label) ?></h6>
            <?php if ($sandbox): ?>
                <p style="font-size:12px;color:var(--fg3)">Sandbox mode — live lists unavailable.</p>
            <?php elseif ($rows === []): ?>
                <p style="font-size:12px;color:var(--fg3)">None returned by Zernio.</p>
            <?php else: foreach ($rows as $row): if (!is_array($row)) continue; $sid = (string)($row['id'] ?? ''); ?>
                <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;border-bottom:1px solid var(--border);padding:8px 0;align-items:center">
                    <span style="font-size:13px"><code><?= e($sid) ?></code> · <?= e((string)($row['status'] ?? ($row['name'] ?? ''))) ?></span>
                    <span style="display:flex;gap:6px;flex-wrap:wrap">
                        <?php if ($kind === 'participants'): ?>
                            <?php foreach (['participant_approve' => 'Approve', 'participant_deny' => 'Deny', 'participant_remove' => 'Remove'] as $act => $lab): ?>
                                <form method="POST"><?= csrf_field() ?><input type="hidden" name="moderation_action" value="<?= e($act) ?>"><input type="hidden" name="campaign_id" value="<?= e($cid) ?>"><input type="hidden" name="subject_id" value="<?= e($sid) ?>"><button class="btn-outline-dark btn-sm" type="submit"><?= e($lab) ?></button></form>
                            <?php endforeach; ?>
                        <?php elseif ($kind === 'submissions'): ?>
                            <form method="POST"><?= csrf_field() ?><input type="hidden" name="moderation_action" value="submission_approve"><input type="hidden" name="campaign_id" value="<?= e($cid) ?>"><input type="hidden" name="subject_id" value="<?= e($sid) ?>"><button class="btn-outline-dark btn-sm" type="submit">Approve</button></form>
                            <form method="POST" style="display:flex;gap:6px"><?= csrf_field() ?><input type="hidden" name="moderation_action" value="submission_reject"><input type="hidden" name="campaign_id" value="<?= e($cid) ?>"><input type="hidden" name="subject_id" value="<?= e($sid) ?>"><input type="text" name="reason" class="form-control" style="width:170px" placeholder="Reason (required)" required><button class="btn-outline-dark btn-sm" type="submit">Reject</button></form>
                            <form method="POST"><?= csrf_field() ?><input type="hidden" name="moderation_action" value="submission_reopen"><input type="hidden" name="campaign_id" value="<?= e($cid) ?>"><input type="hidden" name="subject_id" value="<?= e($sid) ?>"><button class="btn-outline-dark btn-sm" type="submit">Reopen</button></form>
                        <?php else: ?>
                            <?php foreach (['sample_approve' => 'Approve', 'sample_decline' => 'Decline', 'sample_ship' => 'Mark shipped'] as $act => $lab): ?>
                                <form method="POST"><?= csrf_field() ?><input type="hidden" name="moderation_action" value="<?= e($act) ?>"><input type="hidden" name="campaign_id" value="<?= e($cid) ?>"><input type="hidden" name="subject_id" value="<?= e($sid) ?>"><button class="btn-outline-dark btn-sm" type="submit"><?= e($lab) ?></button></form>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </span>
                </div>
            <?php endforeach; endif; ?>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
