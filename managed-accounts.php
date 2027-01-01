<?php declare(strict_types=1);
/**
 * Ad Accounts by Zernio (managed accounts) — documented V2 surface
 * (/v2/ads/managed-*). Zernio opens the ad account on the network and
 * pays it from your Zernio balance (0% fee on ad spend, per
 * zernio.com/ad-accounts-by-zernio); you approve once and run ads.
 * Availability per network is labelled honestly (Meta managed is
 * coming soon — run Meta from your own account meanwhile).
 *
 * Reads are live-only (sandbox explains itself); opening an account is
 * a queued worker job — this page never calls the gateway to mutate.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';
require_once __DIR__ . '/modules/AsyncQueue.php';
require_once __DIR__ . '/modules/capability_matrix.php';

$pageTitle = 'Ad Accounts by Zernio — ' . get_setting('site_name', 'Adsbooster.net');
$userId = (int)current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token.');
        redirect(url('managed-accounts'));
    }
    $onboarding = [
        'entity_type' => trim((string)($_POST['entity_type'] ?? '')),
        'legal_name' => trim((string)($_POST['legal_name'] ?? '')),
        'website' => trim((string)($_POST['website'] ?? '')),
        'industry' => trim((string)($_POST['industry'] ?? '')),
        'country' => trim((string)($_POST['country'] ?? '')),
        'currency' => trim((string)($_POST['currency'] ?? 'USD')),
        'contact_name' => trim((string)($_POST['contact_name'] ?? '')),
        'contact_email' => trim((string)($_POST['contact_email'] ?? '')),
        'platform' => trim((string)($_POST['platform'] ?? '')),
        'time_zone' => trim((string)($_POST['time_zone'] ?? 'Africa/Lagos')) ?: 'Africa/Lagos',
        'accept_fee' => isset($_POST['accept_fee']),
    ];
    $jobId = AsyncQueue::push($userId, 'zernio_create_managed_onboarding', ['onboarding' => $onboarding]);
    if ($jobId > 0) {
        set_flash('success', 'Application queued (job #' . $jobId . ') — the worker submits it to Zernio; accounts open in order and Zernio emails you when yours is ready.');
    } else {
        set_flash('error', 'Application could NOT be queued.');
    }
    redirect(url('managed-accounts'));
}

$sandbox = ThirdPartyGateway::isSandboxMode('zernio');
$accounts = [];
$budget = null;
if (!$sandbox) {
    try {
        $profileId = ThirdPartyGateway::userZernioProfileId($userId, 'ads');
        if ($profileId !== '' && $profileId !== 'sim_profile') {
            $res = ThirdPartyGateway::listManagedAdAccounts(['profile_id' => $profileId, 'limit' => 50]);
            if (!empty($res['success']) && empty($res['data']['simulated']) && is_array($res['data']['data'] ?? null)) {
                $accounts = $res['data']['data'];
            }
            $bres = ThirdPartyGateway::getManagedBudget(['profile_id' => $profileId]);
            if (!empty($bres['success']) && empty($bres['data']['simulated']) && is_array($bres['data'] ?? null)) {
                $budget = $bres['data'];
            }
        }
    } catch (\Throwable $e) {
        error_log('[managed-accounts] list failed: ' . $e->getMessage());
    }
}

require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:28px">
        <div>
            <h1 class="page-title">Ad Accounts by Zernio</h1>
            <p class="page-subtitle">Run ads without opening an ad account on each network: Zernio opens the account, pays the network from one balance (0% fee on ad spend, per Zernio), and you run campaigns from Adsbooster.</p>
        </div>
    </div>

    <?php if ($sandbox): ?>
        <div class="alert alert-warning">Sandbox mode (no live Zernio key): managed account lists are unavailable here rather than simulated. Applications still queue for the worker once a live key is configured.</div>
    <?php elseif ($budget !== null): ?>
        <div class="card-dark" style="padding:18px 22px;margin-bottom:20px">
            <div style="font-size:12px;color:var(--fg3);text-transform:uppercase;letter-spacing:.06em">Zernio managed balance</div>
            <div style="font-size:13.5px;margin-top:6px">
                State: <strong><?= e((string)($budget['state'] ?? 'unknown')) ?></strong>
                <?php if (isset($budget['totalBalanceCents'])): ?>· Balance: <?= e(number_format(((int)$budget['totalBalanceCents']) / 100, 2)) ?> <?= e((string)($budget['currency'] ?? '')) ?><?php endif; ?>
                <?php if (isset($budget['spendTodayCents'])): ?>· Spent today: <?= e(number_format(((int)$budget['spendTodayCents']) / 100, 2)) ?><?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <div class="card-dark" style="padding:24px;margin-bottom:24px">
        <h5 style="font-weight:700;margin-bottom:16px;color:var(--fg)">Your managed accounts</h5>
        <?php if ($accounts === []): ?>
            <p style="color:var(--fg3)">None yet<?= $sandbox ? ' (sandbox).' : '.' ?> Accounts open in order after approval — Zernio emails you when yours is ready.</p>
        <?php else: foreach ($accounts as $a): if (!is_array($a)) continue; ?>
            <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;border-bottom:1px solid var(--border);padding:10px 0">
                <span><strong><?= e((string)($a['name'] ?? $a['id'] ?? 'Managed account')) ?></strong></span>
                <span style="font-size:12px;color:var(--fg3)"><?= e((string)($a['platform'] ?? '')) ?> · <?= e((string)($a['status'] ?? '—')) ?></span>
            </div>
        <?php endforeach; endif; ?>
    </div>

    <div class="card-dark" style="padding:24px;margin-bottom:24px">
        <h5 style="font-weight:700;margin-bottom:16px;color:var(--fg)">Availability by network</h5>
        <div style="overflow-x:auto">
        <table class="table" style="font-size:13px">
            <thead><tr><th>Network</th><th>Managed account by Zernio</th><th>Note</th></tr></thead>
            <tbody>
            <?php foreach (CapabilityMatrix::networks() as $row): ?>
                <tr>
                    <td><?= e($row['network']) ?></td>
                    <td><?= e(CapabilityMatrix::label((string)$row['managed_ads'])) ?></td>
                    <td style="color:var(--fg3)"><?= e((string)$row['note']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </div>

    <div class="card-dark" style="padding:24px">
        <h5 style="font-weight:700;margin-bottom:8px;color:var(--fg)">Apply for a managed account</h5>
        <p style="font-size:12px;color:var(--fg3);margin-bottom:16px">One application per network. Some networks need extra steps after approval (business address for Microsoft, a connected LinkedIn Page, TikTok QR approval, an approved Pinterest business) — Zernio emails you what is needed.</p>
        <form method="POST">
            <?= csrf_field() ?>
            <div class="row g-3">
                <div class="col-md-4"><label class="form-label">Platform *</label>
                    <select name="platform" class="form-control" required>
                        <option value="googleads">Google Ads</option>
                        <option value="microsoftads">Microsoft Advertising</option>
                        <option value="linkedinads">LinkedIn Ads</option>
                        <option value="tiktokads">TikTok Ads</option>
                        <option value="pinterestads">Pinterest Ads</option>
                    </select>
                </div>
                <div class="col-md-4"><label class="form-label">Legal name *</label><input type="text" name="legal_name" class="form-control" required></div>
                <div class="col-md-4"><label class="form-label">Website *</label><input type="url" name="website" class="form-control" placeholder="https://…" required></div>
                <div class="col-md-3"><label class="form-label">Entity type</label><select name="entity_type" class="form-control"><option value="business">Business</option><option value="individual">Individual</option></select></div>
                <div class="col-md-3"><label class="form-label">Industry</label><input type="text" name="industry" class="form-control" placeholder="ecommerce, software, agency…"></div>
                <div class="col-md-3"><label class="form-label">Country</label><input type="text" name="country" class="form-control" maxlength="2" placeholder="NG"></div>
                <div class="col-md-3"><label class="form-label">Currency</label><select name="currency" class="form-control"><option>USD</option><option>EUR</option><option>GBP</option></select></div>
                <div class="col-md-4"><label class="form-label">Contact name</label><input type="text" name="contact_name" class="form-control"></div>
                <div class="col-md-4"><label class="form-label">Contact email</label><input type="email" name="contact_email" class="form-control"></div>
                <div class="col-md-4"><label class="form-label">Timezone</label><input type="text" name="time_zone" class="form-control" value="Africa/Lagos"></div>
            </div>
            <div class="form-check" style="margin-top:12px">
                <input type="checkbox" class="form-check-input" id="mg-fee" name="accept_fee" value="1">
                <label class="form-check-label" for="mg-fee">I accept Zernio's managed-account terms/fees as presented at approval</label>
            </div>
            <button type="submit" class="btn-accent btn-sm" style="margin-top:14px">Queue application</button>
        </form>
    </div>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
