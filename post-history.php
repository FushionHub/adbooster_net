<?php declare(strict_types=1);

/**
 * Post History — publishing record for the signed-in user.
 *
 * Local truth (scheduled_posts) is the primary table: every post created
 * through Adsbooster, its status, publish errors and actions (edit, retry,
 * duplicate, cancel). Engagement numbers come ONLY from the Zernio metrics
 * API for confirmed posts; simulated answers are never rendered as real.
 * A separate section lists posts DISCOVERED on the connected platforms
 * (external-posts sync), always labelled as externally discovered.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/modules/social_post_engine.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';

$pageTitle = 'Post History — ' . get_setting('site_name', 'Adsbooster.net');
$userId = current_user_id();

if (!$userId) {
    redirect(url('login'));
}

// ── Actions (state-changing) ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_verify()) {
        set_flash('error', 'Your session expired — please try again.');
        redirect(url('post-history'));
    }
    $action  = (string)($_POST['action'] ?? '');
    $postId  = (int)($_POST['post_id'] ?? 0);
    $backTo  = url('post-history') . ($postId ? '#post-' . $postId : '');

    if ($postId <= 0) {
        set_flash('error', 'Post not found.');
        redirect($backTo);
    }

    if ($action === 'retry') {
        if (SocialPostEngine::retryFailedPost($userId, $postId)) {
            set_flash('success', 'Post re-queued for publishing — the worker will retry it with backoff.');
        } else {
            set_flash('error', 'Only failed posts can be retried.');
        }
        redirect($backTo);
    }

    if ($action === 'cancel') {
        if (SocialPostEngine::cancelPost($postId)) {
            set_flash('success', 'Scheduled post cancelled.');
        } else {
            set_flash('error', 'Only scheduled posts can be cancelled.');
        }
        redirect($backTo);
    }

    if ($action === 'boost') {
        // Boost a published post (documented POST /v2/ad-accounts/{id}/boosts).
        // Spend is explicit: the user picks account, amount and goal here;
        // the worker creates it and only Zernio's confirmation counts.
        $adAccountId = trim((string)($_POST['ad_account_id'] ?? ''));
        $amount = (float)($_POST['budget_amount'] ?? 0);
        $budgetType = trim((string)($_POST['budget_type'] ?? 'daily'));
        $goal = trim((string)($_POST['goal'] ?? ''));
        $post = db()->fetchOne(
            "SELECT id, status, gateway_post_id FROM scheduled_posts WHERE id = ? AND user_id = ?",
            [$postId, $userId]
        );
        $acct = $adAccountId !== ''
            ? db()->fetchOne(
                "SELECT external_account_id FROM connected_accounts WHERE user_id = ? AND external_account_id = ? AND account_type = 'ad_account' AND status = 'connected'",
                [$userId, $adAccountId]
            )
            : null;
        if (!$post || (string)$post['status'] !== 'published' || trim((string)($post['gateway_post_id'] ?? '')) === '') {
            set_flash('error', 'Only own published posts with a confirmed gateway id can be boosted.');
            redirect($backTo);
        }
        if (!$acct) {
            set_flash('error', 'Pick one of your connected ad accounts to boost with.');
            redirect($backTo);
        }
        if ($amount <= 0 || !in_array($budgetType, ['daily', 'lifetime'], true) || !in_array($goal, ThirdPartyGateway::BOOST_GOALS, true)) {
            set_flash('error', 'Enter a positive budget and a valid goal.');
            redirect($backTo);
        }
        require_once __DIR__ . '/modules/AsyncQueue.php';
        $jobId = AsyncQueue::push($userId, 'zernio_boost_post', [
            'post_id'       => $postId,
            'ad_account_id' => $adAccountId,
            'budget_amount' => $amount,
            'budget_type'   => $budgetType,
            'goal'          => $goal,
            'link_url'      => trim((string)($_POST['link_url'] ?? '')) ?: null,
            'name'          => 'Boosted post #' . $postId,
        ]);
        if ($jobId > 0) {
            set_flash('success', 'Boost queued (job #' . $jobId . ') — the worker creates it on Zernio; check back for the result. Amounts are in the ad account currency.');
        } else {
            set_flash('error', 'Boost could NOT be queued — nothing was spent.');
        }
        redirect($backTo);
    }

    set_flash('error', 'Unknown action.');
    redirect($backTo);
}

// ── Local publishing record ──────────────────────────────────────────────
$statusFilter = in_array($_GET['status'] ?? '', ['published', 'scheduled', 'failed', 'cancelled'], true)
    ? (string)($_GET['status'] ?? '')
    : null;
$posts = SocialPostEngine::getPosts($userId, $statusFilter);
// Connected ad accounts the boost form may spend from (owner-scoped).
$adAccounts = [];
try {
    $adAccounts = db()->fetchAll(
        "SELECT external_account_id, display_name FROM connected_accounts
         WHERE user_id = ? AND account_type = 'ad_account' AND status = 'connected'
         ORDER BY id ASC",
        [$userId]
    );
} catch (\Throwable $e) {
    $adAccounts = [];
}
$allCount = (int)db()->fetchOne(
    "SELECT COUNT(*) AS c FROM scheduled_posts WHERE user_id = ?",
    [$userId]
)['c'] ?? 0;
$statusCount = static function (string $status) use ($userId): int {
    return (int)(db()->fetchOne(
        "SELECT COUNT(*) AS c FROM scheduled_posts WHERE user_id = ? AND status = ?",
        [$userId, $status]
    )['c'] ?? 0);
};

// ── Real engagement metrics for confirmed posts (live mode only) ─────────
$sandbox = ThirdPartyGateway::isSandboxMode('zernio');
$metricsByPostId = [];
$platformUrls = [];
$publishedIds = array_values(array_filter(array_map(
    static fn (array $p): string => trim((string)($p['gateway_post_id'] ?? '')),
    $posts
)));
if (!$sandbox && $publishedIds !== []) {
    $mres = ThirdPartyGateway::getOrganicPostsMetrics(array_slice($publishedIds, 0, 50));
    if (!empty($mres['success']) && empty($mres['data']['simulated']) && is_array($mres['data'] ?? null)) {
        foreach ((array)($mres['data']['data'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pid = (string)($row['postId'] ?? '');
            if ($pid === '') {
                continue;
            }
            $metricsByPostId[$pid] = is_array($row['metrics'] ?? null) ? $row['metrics'] : [];
            if (!empty($row['platformPostUrl'])) {
                $platformUrls[$pid] = (string)$row['platformPostUrl'];
            }
        }
    }
}

// ── Organic-winner detection (top decile of engagement) ─────────────────
$winnerGatewayIds = [];
$bestTimeByHour = [];
try {
    require_once __DIR__ . '/modules/ai_autopilot.php';
    $engagementByGateway = [];
    foreach ($metricsByPostId as $gid => $mm) {
        $eng = AiAutopilot::engagementOf(is_array($mm) ? $mm : []);
        if ($eng !== null) {
            $engagementByGateway[(string)$gid] = $eng;
        }
    }
    $winnerThreshold = AiAutopilot::topDecileThreshold(array_values($engagementByGateway));
    if ($winnerThreshold !== null && $winnerThreshold > 0) {
        foreach ($engagementByGateway as $gid => $eng) {
            if ($eng >= $winnerThreshold) {
                $winnerGatewayIds[$gid] = true;
            }
        }
    }
    // Best-time-to-post signal from real published-post engagement by hour
    // of the local scheduled/published timestamp (honest empty state when
    // fewer than 3 posts carry engagement data).
    if (count($engagementByGateway) >= 3) {
        foreach ($posts as $bp) {
            $bgid = trim((string)($bp['gateway_post_id'] ?? ''));
            if ($bgid === '' || !isset($engagementByGateway[$bgid])) {
                continue;
            }
            $ts = strtotime((string)($bp['scheduled_time'] ?? $bp['created_at'] ?? ''));
            if ($ts === false) {
                continue;
            }
            $hour = (int)date('G', $ts);
            $bestTimeByHour[$hour] = ($bestTimeByHour[$hour] ?? 0) + $engagementByGateway[$bgid];
        }
        arsort($bestTimeByHour);
        $bestTimeByHour = array_slice($bestTimeByHour, 0, 3, true);
    }
} catch (\Throwable $e) {
    $winnerGatewayIds = [];
    $bestTimeByHour = [];
}

// ── Posts discovered on the connected platforms (external sync) ──────────
$organicAccounts = db()->fetchAll(
    "SELECT external_account_id, platform_name, display_name FROM connected_accounts
      WHERE user_id = ? AND gateway_provider = 'zernio' AND account_type = 'organic_profile'
        AND status = 'connected'
      ORDER BY created_at DESC LIMIT 10",
    [$userId]
);
$externalPosts = [];
$externalNotice = '';
if ($organicAccounts !== []) {
    try {
        $profileId = ThirdPartyGateway::ensureZernioProfileId($userId, 'organic');
    } catch (\Throwable $e) {
        $profileId = '';
    }
    if ($profileId !== '') {
        $eres = ThirdPartyGateway::listExternalPosts(['profileId' => $profileId, 'limit' => 20]);
        if (!empty($eres['success']) && !empty($eres['data']['simulated'])) {
            $externalNotice = 'External post discovery is unavailable while the gateway runs in sandbox mode (placeholder API key).';
        } elseif (!empty($eres['success']) && is_array($eres['data'] ?? null)) {
            $items = (array)(($eres['data']['data']['items'] ?? null) ?? ($eres['data']['items'] ?? []));
            foreach ($items as $item) {
                if (is_array($item)) {
                    $externalPosts[] = $item;
                }
            }
        } else {
            $externalNotice = 'The gateway could not list posts discovered on your platforms: '
                . mb_substr((string)($eres['error'] ?? 'unknown gateway error'), 0, 200);
        }
    }
}

$platformLabel = static function (string $platform): string {
    return ucfirst(str_replace('_', ' ', trim($platform)));
};
$statusMeta = [
    'published' => ['badge-active', 'ph-check-circle', 'Published'],
    'scheduled' => ['badge-status', 'ph-clock', 'Scheduled'],
    'failed'    => ['badge-danger', 'ph-warning-circle', 'Failed'],
    'cancelled' => ['badge-muted', 'ph-x-circle', 'Cancelled'],
];

require_once __DIR__ . '/includes/app_header.php';
?>

<h1 class="page-title">Post history</h1>
<?php if (!empty($bestTimeByHour)): ?>
<div class="card-dark" style="padding:12px 18px;margin-bottom:18px;font-size:13px;color:var(--fg2)">
    <i class="ph ph-clock-user" style="color:var(--accent)"></i>
    <strong style="color:var(--fg)">Best posting windows (from your real engagement):</strong>
    <?php foreach ($bestTimeByHour as $hour => $total): ?>
    <span class="badge-status" style="margin-left:6px"><?= e(sprintf('%02d:00', $hour)) ?></span>
    <?php endforeach; ?>
    <span style="color:var(--fg3)">— hours with the strongest engagement on your published posts so far.</span>
</div>
<?php endif; ?>
<p class="page-subtitle">Everything you have created through Adsbooster — what went out, what is queued, and what failed and why.</p>

<?php if ($flash = get_flash('success')): ?>
<div class="alert alert-success" role="status"><?= e($flash) ?></div>
<?php endif; ?>
<?php if ($flash = get_flash('error')): ?>
<div class="alert alert-danger" role="alert"><?= e($flash) ?></div>
<?php endif; ?>

<div style="display:flex;gap:8px;flex-wrap:wrap;margin:18px 0 22px">
    <a href="<?= url('post-history') ?>" class="btn btn-sm <?= $statusFilter === null ? 'btn-main-600' : 'btn-outline-light' ?>">All (<?= $allCount ?>)</a>
    <?php foreach (['published', 'scheduled', 'failed', 'cancelled'] as $st): ?>
    <a href="<?= url('post-history') . '?status=' . $st ?>" class="btn btn-sm <?= $statusFilter === $st ? 'btn-main-600' : 'btn-outline-light' ?>">
        <?= $statusMeta[$st][2] ?> (<?= $statusCount($st) ?>)
    </a>
    <?php endforeach; ?>
</div>

<?php if ($posts === []): ?>
<div class="card-dark" style="text-align:center;padding:48px 24px">
    <i class="ph ph-tray" style="font-size:44px;opacity:.5"></i>
    <h5 style="margin:14px 0 6px">No posts here yet</h5>
    <p class="text-white-50" style="margin-bottom:18px">
        <?= $statusFilter === null
            ? 'Write your first post and it will show up here with its publishing record.'
            : 'Nothing with the “' . e($statusMeta[$statusFilter][2] ?? $statusFilter) . '” status yet.' ?>
    </p>
    <a href="<?= url('post-creator') ?>" class="btn btn-main-600"><i class="ph ph-note-pencil"></i> Write a post</a>
</div>
<?php else: ?>

<?php if ($sandbox && $publishedIds !== []): ?>
<div class="alert alert-warning" role="note">
    Engagement metrics are unavailable while the gateway runs in sandbox mode (placeholder API key) — showing the publishing record only, never simulated numbers.
</div>
<?php endif; ?>

<div style="display:flex;flex-direction:column;gap:14px">
    <?php foreach ($posts as $p): ?>
    <?php
        $st = (string)($p['status'] ?? 'scheduled');
        [$badgeClass, $badgeIcon, $badgeLabel] = $statusMeta[$st] ?? ['badge-muted', 'ph-question', ucfirst($st)];
        $gid = trim((string)($p['gateway_post_id'] ?? ''));
        $m = $metricsByPostId[$gid] ?? [];
        $platformUrl = $platformUrls[$gid] ?? '';
        $mediaUrl = trim((string)($p['media_url'] ?? ''));
        $mediaExt = strtolower(pathinfo($mediaUrl, PATHINFO_EXTENSION));
        $isImage = in_array($mediaExt, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        $isVideo = in_array($mediaExt, ['mp4', 'mov', 'webm'], true);
        $when = (string)($p['scheduled_time'] ?? '');
        $whenLabel = $when !== '' ? date('D, j M Y H:i', strtotime($when)) : '—';
    ?>
    <div class="card-dark" id="post-<?= (int)$p['id'] ?>" style="display:grid;grid-template-columns:72px 1fr auto;gap:18px;align-items:start">
        <div style="width:72px;height:72px;border-radius:10px;overflow:hidden;background:rgba(255,255,255,.06);display:flex;align-items:center;justify-content:center">
            <?php if ($isImage): ?>
                <img src="<?= e($mediaUrl) ?>" alt="" style="width:100%;height:100%;object-fit:cover" loading="lazy">
            <?php elseif ($isVideo): ?>
                <i class="ph ph-video" style="font-size:26px;opacity:.7"></i>
            <?php elseif ($mediaUrl !== ''): ?>
                <i class="ph ph-file" style="font-size:26px;opacity:.7"></i>
            <?php else: ?>
                <i class="ph ph-text-aa" style="font-size:26px;opacity:.7"></i>
            <?php endif; ?>
        </div>
        <div style="min-width:0">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:6px">
                <span class="badge-status <?= $badgeClass ?>"><i class="ph <?= $badgeIcon ?>" style="margin-right:4px"></i><?= e($badgeLabel) ?></span>
                <span class="text-white-50 tw-text-xs"><?= e($platformLabel((string)$p['platform'])) ?></span>
                <span class="text-white-50 tw-text-xs">&middot; <?= e($whenLabel) ?></span>
                <?php if (!empty($winnerGatewayIds[$gid])): ?>
                <span class="badge-status badge-active"><i class="ph ph-trophy" style="margin-right:4px"></i>Organic Winner — top 10% · boost below</span>
                <?php endif; ?>
            </div>
            <p style="margin:0 0 6px;white-space:pre-wrap;word-break:break-word"><?= e(mb_substr((string)($p['caption'] ?? ''), 0, 280)) . (mb_strlen((string)($p['caption'] ?? '')) > 280 ? '…' : '') ?></p>
            <?php if ($st === 'failed' && !empty($p['publish_error'])): ?>
            <p class="tw-text-xs" style="color:#f87171;margin:4px 0"><i class="ph ph-warning"></i> <?= e(mb_substr((string)$p['publish_error'], 0, 300)) ?></p>
            <?php endif; ?>
            <?php if ($m !== []): ?>
            <div style="display:flex;gap:16px;flex-wrap:wrap;margin-top:8px" class="text-white-50 tw-text-xs">
                <?php foreach (['impressions' => 'Impressions', 'reach' => 'Reach', 'likes' => 'Likes', 'comments' => 'Comments', 'shares' => 'Shares', 'clicks' => 'Clicks'] as $mk => $ml): ?>
                    <?php if (isset($m[$mk]) && is_numeric($m[$mk])): ?>
                    <span><strong style="color:var(--ui-fg)"><?= number_format((float)$m[$mk]) ?></strong> <?= e($ml) ?></span>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if ($platformUrl !== ''): ?>
                <a href="<?= e($platformUrl) ?>" target="_blank" rel="noopener nofollow" class="text-main-600">View on platform <i class="ph ph-arrow-up-right"></i></a>
                <?php endif; ?>
            </div>
            <?php elseif ($st === 'published' && !$sandbox): ?>
            <p class="text-white-50 tw-text-xs" style="margin:6px 0 0">Engagement numbers have not synced for this post yet.</p>
            <?php endif; ?>
        </div>
        <div style="display:flex;flex-direction:column;gap:6px;min-width:130px">
            <?php if ($st === 'scheduled'): ?>
                <a href="<?= url('edit-post') ?>?id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-outline-light"><i class="ph ph-note-pencil"></i> Edit</a>
                <form method="POST" action="<?= url('post-history') ?>" onsubmit="return confirm('Cancel this scheduled post?')">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel">
                    <input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-outline-light" style="width:100%"><i class="ph ph-x"></i> Cancel</button>
                </form>
            <?php elseif ($st === 'failed'): ?>
                <form method="POST" action="<?= url('post-history') ?>">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="retry">
                    <input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>">
                    <button type="submit" class="btn btn-sm btn-main-600" style="width:100%"><i class="ph ph-arrow-counter-clockwise"></i> Retry</button>
                </form>
                <a href="<?= url('edit-post') ?>?id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-outline-light"><i class="ph ph-note-pencil"></i> Edit &amp; reschedule</a>
            <?php elseif ($st === 'published'): ?>
                <a href="<?= url('post-creator') ?>?duplicate=<?= (int)$p['id'] ?>" class="btn btn-sm btn-outline-light"><i class="ph ph-copy"></i> Duplicate</a>
                <a href="<?= url('create-ad') ?>?post_id=<?= (int)$p['id'] ?>" class="btn btn-sm btn-outline-light"><i class="ph ph-megaphone"></i> Turn into ad</a>
                <?php if (trim((string)($p['gateway_post_id'] ?? '')) !== '' && !empty($adAccounts)): ?>
                <form method="POST" action="<?= url('post-history') ?>" style="display:flex;gap:6px;flex-wrap:wrap;align-items:center;width:100%">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="boost">
                    <input type="hidden" name="post_id" value="<?= (int)$p['id'] ?>">
                    <select name="ad_account_id" required class="form-control" style="width:auto">
                        <?php foreach ($adAccounts as $aa): ?>
                            <option value="<?= e((string)$aa['external_account_id']) ?>"><?= e((string)($aa['display_name'] ?: $aa['external_account_id'])) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <input type="number" step="any" min="1" name="budget_amount" required placeholder="Amount (ad acct currency)" class="form-control" style="width:170px">
                    <select name="budget_type" class="form-control" style="width:auto"><option value="daily">Daily</option><option value="lifetime">Lifetime</option></select>
                    <select name="goal" required class="form-control" style="width:auto">
                        <?php foreach (ThirdPartyGateway::BOOST_GOALS as $g): ?><option value="<?= e($g) ?>"><?= e($g) ?></option><?php endforeach; ?>
                    </select>
                    <input type="url" name="link_url" placeholder="Link URL (optional)" class="form-control" style="width:190px">
                    <button type="submit" class="btn btn-sm btn-main-600" onclick="return confirm('Queue this boost? The amount is spent in the ad account currency once Zernio confirms.')">Boost post</button>
                </form>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<!-- ── Posts discovered on the connected platforms ────────────────────── -->
<div style="margin-top:36px">
    <h2 style="font-size:1.05rem;font-weight:600;display:flex;align-items:center;gap:8px">
        <i class="ph ph-magnifying-glass-left"></i> Discovered on your connected platforms
    </h2>
    <p class="text-white-50 tw-text-sm" style="margin-bottom:14px">
        Posts the gateway found on your connected accounts — including anything published outside Adsbooster. These are <strong>not</strong> Adsbooster-created posts.
    </p>

    <?php if ($externalNotice !== ''): ?>
    <div class="alert alert-warning" role="note"><?= e($externalNotice) ?></div>
    <?php elseif ($externalPosts === [] && $organicAccounts === []): ?>
    <div class="card-dark" style="padding:26px;text-align:center">
        <p class="text-white-50" style="margin:0">Connect a social account first — discovered posts will appear here.
            <a href="<?= url('social-connect') ?>" class="text-main-600">Connect accounts</a></p>
    </div>
    <?php elseif ($externalPosts === []): ?>
    <div class="card-dark" style="padding:26px;text-align:center">
        <p class="text-white-50" style="margin:0">No externally discovered posts on your connected accounts yet.</p>
    </div>
    <?php else: ?>
    <div style="display:flex;flex-direction:column;gap:10px">
        <?php foreach (array_slice($externalPosts, 0, 20) as $ext): ?>
        <div class="card-dark" style="display:grid;grid-template-columns:56px 1fr auto;gap:14px;align-items:center;padding:14px 18px">
            <div style="width:56px;height:56px;border-radius:8px;overflow:hidden;background:rgba(255,255,255,.06);display:flex;align-items:center;justify-content:center">
                <?php if (!empty($ext['thumbnailUrl'])): ?>
                <img src="<?= e((string)$ext['thumbnailUrl']) ?>" alt="" style="width:100%;height:100%;object-fit:cover" loading="lazy" referrerpolicy="no-referrer">
                <?php else: ?>
                <i class="ph ph-article" style="font-size:22px;opacity:.7"></i>
                <?php endif; ?>
            </div>
            <div style="min-width:0">
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:4px">
                    <span class="badge-status badge-muted tw-text-xs"><?= e($platformLabel((string)($ext['platform'] ?? ''))) ?></span>
                    <?php if (!empty($ext['publishedAt'])): ?>
                    <span class="text-white-50 tw-text-xs"><?= e(date('D, j M Y H:i', strtotime((string)$ext['publishedAt']))) ?></span>
                    <?php endif; ?>
                </div>
                <p style="margin:0;word-break:break-word" class="tw-text-sm"><?= e(mb_substr((string)($ext['content'] ?? ''), 0, 220)) . (mb_strlen((string)($ext['content'] ?? '')) > 220 ? '…' : '') ?></p>
            </div>
            <?php if (!empty($ext['platformPostUrl'])): ?>
            <a href="<?= e((string)$ext['platformPostUrl']) ?>" target="_blank" rel="noopener nofollow" class="btn btn-sm btn-outline-light">Open <i class="ph ph-arrow-up-right"></i></a>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
