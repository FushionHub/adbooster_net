<?php
declare(strict_types=1);

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';
require_once __DIR__ . '/modules/AsyncQueue.php';
require_once __DIR__ . '/modules/ThirdPartyGateway.php';

$userId = current_user_id();
$account = db()->fetchOne(
    "SELECT id, external_account_id, display_name
       FROM connected_accounts
      WHERE user_id = ? AND gateway_provider = 'zernio'
        AND account_type = 'organic_profile'
        AND platform_name = 'google_business' AND status = 'connected'
      ORDER BY id DESC LIMIT 1",
    [$userId]
);

// ─── POST actions (publish / reply) — enqueue only, zero gateway mutations ──
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // AI review-reply draft (AJAX): text generation only — the draft lands
    // in the textarea for the user to edit; sending still queues a reply.
    if (($_POST['action'] ?? '') === 'draft_review_reply') {
        header('Content-Type: application/json');
        if (!csrf_verify()) {
            http_response_code(403);
            echo json_encode(['success' => false, 'error' => 'Invalid security token.']);
            exit;
        }
        $reviewText = mb_substr(trim((string)($_POST['review_text'] ?? '')), 0, 1500);
        $rating = trim((string)($_POST['rating'] ?? ''));
        if ($reviewText === '') {
            http_response_code(422);
            echo json_encode(['success' => false, 'error' => 'No review text to draft from.']);
            exit;
        }
        require_once __DIR__ . '/modules/ai_engine.php';
        $prompt = "Draft a short, warm, professional public reply (under 120 words, no markdown) to this Google review"
            . ($rating !== '' ? " (rated {$rating} stars)" : '')
            . ". Thank the reviewer, address their specific point, and invite them back. Review: \"{$reviewText}\". Reply text only:";
        $gen = AIEngine::generateText($prompt, $userId);
        if (!($gen['success'] ?? false)) {
            http_response_code(502);
            echo json_encode(['success' => false, 'error' => (string)($gen['message'] ?? 'AI draft failed.')]);
            exit;
        }
        echo json_encode(['success' => true, 'draft' => trim((string)$gen['result']), 'provider' => (string)($gen['provider'] ?? '')]);
        exit;
    }

    if (!csrf_verify()) {
        set_flash('error', 'Invalid security token. Refresh the page and try again.');
        redirect(url('google-business'));
    }
    if (!$account) {
        set_flash('error', 'Connect a verified Google Business Profile before publishing.');
        redirect(url('google-business'));
    }

    $action = (string)($_POST['action'] ?? 'publish');

    if ($action === 'publish') {
        $content = trim((string)($_POST['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > 1500) {
            set_flash('error', 'Write an update of 1–1,500 characters.');
            redirect(url('google-business'));
        }

        // Build the documented platformOptions (topic type, event/offer
        // schedule, CTA button, target location) — invalid input is refused
        // HERE, before anything is queued.
        [$platformOptions, $optionsError] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions($_POST);
        if ($platformOptions === null) {
            set_flash('error', (string)$optionsError);
            redirect(url('google-business'));
        }

        $idempotencyKey = 'gbp_' . bin2hex(random_bytes(16));
        $jobId = AsyncQueue::push(
            $userId,
            'zernio_google_business_post',
            [
                'account_id'       => (string)$account['external_account_id'],
                'content'          => $content,
                'platform_options' => $platformOptions,
                'idempotency_key'  => $idempotencyKey,
            ],
            null,
            'google-business-post:' . $idempotencyKey
        );
        if ($jobId > 0) {
            set_flash('success', 'Google Business update queued. The worker will publish it and report any gateway refusal.');
        } else {
            set_flash('error', 'The update could not be queued. No post was sent.');
        }
        redirect(url('google-business'));
    }

    if ($action === 'reply_review') {
        $reviewId = trim((string)($_POST['review_id'] ?? ''));
        $replyText = trim((string)($_POST['reply_text'] ?? ''));
        if ($reviewId === '') {
            set_flash('error', 'No review was selected for the reply.');
        } elseif ($replyText === '' || mb_strlen($replyText) > 4000) {
            set_flash('error', 'Write a reply of 1–4,000 characters.');
        } else {
            $jobId = AsyncQueue::push(
                $userId,
                'zernio_review_reply',
                [
                    'account_id'  => (string)$account['external_account_id'],
                    'review_id'   => $reviewId,
                    'reply_text'  => $replyText,
                ],
                null,
                'review-reply:' . $reviewId
            );
            if ($jobId > 0) {
                set_flash('success', 'Reply queued. The worker will post it through Zernio and record the gateway answer.');
            } else {
                set_flash('error', 'The reply could not be queued. Nothing was sent.');
            }
        }
        redirect(url('google-business'));
    }

    redirect(url('google-business'));
}

// ─── Read-only gateway inspections (GET data only — no mutations here) ──────
$locations = null;
$locationsSimulated = false;
$locationsError = '';
$reviews = null;
$reviewsSimulated = false;
$reviewsError = '';
$insights = null;
$insightRows = [];
$insightsSimulated = false;
$insightsError = '';
$keywords = null;
$keywordsSimulated = false;
$keywordsError = '';

// Performance window: last 30 days unless the visitor picks a range
// (GET /v2/metrics/insights; Google delivers it 2–3 days late).
$insightsFrom = trim((string)($_GET['from'] ?? date('Y-m-d', strtotime('-30 days'))));
$insightsTo   = trim((string)($_GET['to'] ?? date('Y-m-d')));

if ($account) {
    $accountId = (string)$account['external_account_id'];

    $destRes = ThirdPartyGateway::listAccountDestinations($accountId, ['include' => 'rating']);
    if (!empty($destRes['data']['simulated'])) {
        $locationsSimulated = true;
    } elseif (!empty($destRes['success'])) {
        $locations = is_array($destRes['data']['data'] ?? null) ? $destRes['data']['data'] : [];
    } else {
        $locationsError = mb_substr(ThirdPartyGateway::describeFailure('zernio', is_array($destRes) ? $destRes : []), 0, 200);
    }

    $revRes = ThirdPartyGateway::listReviews(['account_id' => $accountId, 'limit' => 10, 'sort' => 'created-desc']);
    if (!empty($revRes['data']['simulated'])) {
        $reviewsSimulated = true;
    } elseif (!empty($revRes['success'])) {
        $reviews = is_array($revRes['data']['data'] ?? null) ? $revRes['data']['data'] : [];
    } else {
        $reviewsError = mb_substr(ThirdPartyGateway::describeFailure('zernio', is_array($revRes) ? $revRes : []), 0, 200);
    }

    $insRes = ThirdPartyGateway::getLocationInsights($accountId, $insightsFrom, $insightsTo);
    if (!empty($insRes['data']['simulated'])) {
        $insightsSimulated = true;
    } elseif (!empty($insRes['success'])) {
        // Keep EVERY row: the endpoint may answer one row per location.
        // Tiles below sum across rows; the per-location table renders rows
        // that carry a location identifier.
        $insightRows = is_array($insRes['data']['data'] ?? null) ? $insRes['data']['data'] : [];
        $insights = [];
        foreach ($insightRows as $row) {
            if (!is_array($row) || !is_array($row['metrics'] ?? null)) {
                continue;
            }
            foreach ($row['metrics'] as $mk => $mv) {
                if (is_numeric($mv)) {
                    $insights[$mk] = ($insights[$mk] ?? 0) + $mv;
                }
            }
        }
    } else {
        $insightsError = mb_substr(ThirdPartyGateway::describeFailure('zernio', is_array($insRes) ? $insRes : []), 0, 200);
    }

    $kwRes = ThirdPartyGateway::listLocationKeywords($accountId, $insightsFrom, $insightsTo);
    if (!empty($kwRes['data']['simulated'])) {
        $keywordsSimulated = true;
    } elseif (!empty($kwRes['success'])) {
        $keywords = is_array($kwRes['data']['data'] ?? null) ? $kwRes['data']['data'] : [];
    } else {
        $keywordsError = mb_substr(ThirdPartyGateway::describeFailure('zernio', is_array($kwRes) ? $kwRes : []), 0, 200);
    }
}

$recentJobs = db()->fetchAll(
    "SELECT id, status, error_log, created_at
       FROM async_job_queue
      WHERE user_id = ? AND job_type = 'zernio_google_business_post'
      ORDER BY id DESC LIMIT 10",
    [$userId]
);

$replyJobs = db()->fetchAll(
    "SELECT id, status, error_log, created_at
       FROM async_job_queue
      WHERE user_id = ? AND job_type = 'zernio_review_reply'
      ORDER BY id DESC LIMIT 10",
    [$userId]
);

$pageTitle = 'Google Business Profile — ' . get_setting('site_name', 'Adsbooster.net');
require_once __DIR__ . '/includes/app_header.php';
?>

<div class="w-100">
    <div class="page-header" style="margin-bottom:24px">
        <div>
            <h1 class="page-title">Google Business Profile</h1>
            <p class="page-subtitle">Publish updates, events and offers, manage locations and reply to genuine reviews — through Zernio V2. Posts and replies are queued; the worker talks to the gateway, never this page request.</p>
        </div>
        <a href="<?= e(url('social-connect')) ?>" class="btn-outline-dark btn-sm">Manage connections</a>
    </div>

    <div class="card-dark p-4 mb-4">
        <?php if ($account): ?>
            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                <div>
                    <div class="fw-bold text-white"><?= e((string)$account['display_name']) ?></div>
                    <div class="text-white-50 small">Verified Zernio account · <?= e((string)$account['external_account_id']) ?></div>
                </div>
                <span class="badge-status badge-active">Connected</span>
            </div>

            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="publish">
                <label for="gbp_content" class="form-label text-white">Business update</label>
                <textarea id="gbp_content" name="content" class="form-control mb-3" rows="4" maxlength="1500" required placeholder="Share an update with your customers."></textarea>

                <div class="row g-3">
                    <div class="col-md-4">
                        <label class="form-label text-white small">Post type</label>
                        <select name="topic_type" id="gbp_topic" class="form-select">
                            <option value="STANDARD" selected>Standard update</option>
                            <option value="EVENT">Event</option>
                            <option value="OFFER">Offer</option>
                        </select>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label text-white small">Target location</label>
                        <?php if (is_array($locations) && $locations !== []): ?>
                        <select name="location_id" class="form-select">
                            <option value="" selected>Account default</option>
                            <?php foreach ($locations as $loc): ?>
                            <option value="locations/<?= e((string)($loc['id'] ?? '')) ?>">
                                <?= e((string)($loc['name'] ?? 'Location')) ?><?= !empty($loc['isDefault']) ? ' (default)' : '' ?><?= isset($loc['isVerified']) && !$loc['isVerified'] ? ' — unverified' : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                        <?php else: ?>
                        <input type="text" class="form-control" value="Account default" disabled>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label text-white small">Language (optional, BCP-47)</label>
                        <input type="text" name="language_code" class="form-control" maxlength="15" placeholder="e.g. en or de">
                    </div>
                </div>

                <div id="gbp-event-fields" class="border rounded-3 p-3 my-3" style="display:none">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label text-white small"><?= e('Event / offer title') ?> *</label>
                            <input type="text" name="event_title" class="form-control" maxlength="200" placeholder="e.g. Grand Opening Weekend">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-white small">Starts *</label>
                            <input type="date" name="event_start" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-white small">Start time</label>
                            <input type="time" name="event_start_time" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-white small">Ends *</label>
                            <input type="date" name="event_end" class="form-control">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label text-white small">End time</label>
                            <input type="time" name="event_end_time" class="form-control">
                        </div>
                    </div>
                    <div class="row g-3 mt-1" id="gbp-offer-fields" style="display:none">
                        <div class="col-md-4">
                            <label class="form-label text-white small">Coupon code</label>
                            <input type="text" name="offer_coupon" class="form-control" maxlength="100" placeholder="e.g. HOLIDAY20">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-white small">Redeem link</label>
                            <input type="url" name="offer_url" class="form-control" placeholder="https://…">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label text-white small">Terms</label>
                            <input type="text" name="offer_terms" class="form-control" maxlength="1000" placeholder="Valid in store and online.">
                        </div>
                    </div>
                    <p class="text-white-50 small mt-2 mb-0">Event and offer posts need a title and date range; a same-day event also needs start and end times. Google shows the schedule as the post heading.</p>
                </div>

                <div class="row g-3 align-items-end">
                    <div class="col-md-4">
                        <label class="form-label text-white small">Call-to-action button</label>
                        <select name="cta_type" id="gbp_cta" class="form-select">
                            <option value="" selected>None</option>
                            <option value="LEARN_MORE">Learn more</option>
                            <option value="BOOK">Book</option>
                            <option value="ORDER">Order</option>
                            <option value="SHOP">Shop</option>
                            <option value="SIGN_UP">Sign up</option>
                            <option value="CALL">Call (dials the listing's number)</option>
                        </select>
                    </div>
                    <div class="col-md-8" id="gbp-cta-url-wrap">
                        <label class="form-label text-white small">Button link</label>
                        <input type="url" name="cta_url" class="form-control" placeholder="https://…">
                    </div>
                </div>

                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
                    <small class="text-white-50">Maximum 1,500 characters. A queued job may be held in sandbox mode and is reported honestly.</small>
                    <button type="submit" class="btn-accent">Queue update</button>
                </div>
            </form>
            <script>
            (function(){
                var topic = document.getElementById('gbp_topic');
                var eventFields = document.getElementById('gbp-event-fields');
                var offerFields = document.getElementById('gbp-offer-fields');
                var cta = document.getElementById('gbp_cta');
                var ctaUrl = document.getElementById('gbp-cta-url-wrap');
                function sync(){
                    var isEvent = topic.value === 'EVENT' || topic.value === 'OFFER';
                    eventFields.style.display = isEvent ? '' : 'none';
                    offerFields.style.display = topic.value === 'OFFER' ? '' : 'none';
                    ctaUrl.style.display = cta.value === 'CALL' ? 'none' : '';
                }
                topic.addEventListener('change', sync);
                cta.addEventListener('change', sync);
                sync();
            })();
            </script>
        <?php else: ?>
            <h2 class="h5 text-white">Connect your profile</h2>
            <p class="text-white-50">Authorize Google Business Profile through Zernio. Adsbooster records the connection only after the returned account is verified.</p>
            <a href="<?= e(url('social-connect')) ?>" class="btn-accent">Open channel connections</a>
        <?php endif; ?>
    </div>

    <?php if ($account): ?>
    <!-- Locations -->
    <div class="card-dark p-4 mb-4">
        <h2 class="h5 text-white mb-1">Locations</h2>
        <p class="text-white-50 small mb-3">The listings this Google login manages (GET /v2/accounts/{accountId}/destinations). The default location receives updates when no specific one is selected.</p>
        <?php if ($locationsSimulated): ?>
            <div class="alert alert-dark border border-warning text-warning small mb-0">
                <i class="ph ph-info me-1"></i> Sandbox answer (placeholder Zernio API key) — the real location list appears once live credentials are configured.
            </div>
        <?php elseif ($locationsError !== ''): ?>
            <div class="alert alert-dark border border-danger text-danger small mb-0"><?= e($locationsError) ?></div>
        <?php elseif (!is_array($locations) || $locations === []): ?>
            <p class="text-white-50 mb-0">No locations are reachable from this account yet. Connect the Google Business Profile and confirm the login manages at least one verified listing.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-dark table-hover align-middle mb-0">
                    <thead><tr><th>Location</th><th>Address</th><th>Category</th><th>Status</th><th>Rating</th></tr></thead>
                    <tbody>
                    <?php foreach ($locations as $loc): ?>
                        <tr>
                            <td>
                                <div class="fw-bold text-white"><?= e((string)($loc['name'] ?? 'Location')) ?></div>
                                <div class="text-white-50 small font-monospace"><?= e((string)($loc['id'] ?? '')) ?></div>
                            </td>
                            <td class="text-white-50 small"><?= e((string)($loc['address'] ?? '—')) ?></td>
                            <td class="text-white-50 small"><?= e((string)($loc['category'] ?? '—')) ?></td>
                            <td>
                                <?php if (!empty($loc['isVerified'])): ?>
                                    <span class="badge-status badge-active">Verified</span>
                                <?php else: ?>
                                    <span class="badge-status badge-pending">Unverified</span>
                                <?php endif; ?>
                                <?php if (!empty($loc['isDefault'])): ?><span class="badge bg-primary-subtle text-primary ms-1">Default</span><?php endif; ?>
                            </td>
                            <td class="text-white-50 small">
                                <?= isset($loc['averageRating']) && $loc['averageRating'] !== null
                                    ? e(number_format((float)$loc['averageRating'], 1)) . ' / 5 (' . e((string)($loc['totalReviewCount'] ?? '0')) . ')'
                                    : '—' ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <!-- Reviews -->
    <div class="card-dark p-4 mb-4">
        <h2 class="h5 text-white mb-1">Reviews</h2>
        <p class="text-white-50 small mb-3">Genuine reviews from Google (GET /v2/reviews). Replies are queued through the worker — a sandbox answer is never reported as posted.</p>
        <?php if ($reviewsSimulated): ?>
            <div class="alert alert-dark border border-warning text-warning small mb-0">
                <i class="ph ph-info me-1"></i> Sandbox answer (placeholder Zernio API key) — genuine reviews appear once live credentials are configured.
            </div>
        <?php elseif ($reviewsError !== ''): ?>
            <div class="alert alert-dark border border-danger text-danger small mb-0"><?= e($reviewsError) ?></div>
        <?php elseif (!is_array($reviews) || $reviews === []): ?>
            <p class="text-white-50 mb-0">No reviews synced yet. Google reviews appear here after the first sync.</p>
        <?php else: ?>
            <div class="d-flex flex-column gap-3">
                <?php foreach ($reviews as $review): ?>
                    <?php
                    $rid = (string)($review['id'] ?? '');
                    $rating = $review['rating'] ?? null;
                    $hasReply = !empty($review['hasReply']);
                    $replyText = is_array($review['reply'] ?? null) ? trim((string)($review['reply']['text'] ?? ($review['reply']['comment'] ?? ''))) : '';
                    ?>
                    <div class="border rounded-3 p-3">
                        <div class="d-flex justify-content-between align-items-start flex-wrap gap-2 mb-2">
                            <div>
                                <span class="fw-bold text-white"><?= e((string)($review['reviewer']['displayName'] ?? ($review['reviewer']['name'] ?? 'Google user'))) ?></span>
                                <span class="text-warning ms-2" title="<?= e((string)($rating ?? '')) ?>">
                                    <?php for ($i = 1; $i <= 5; $i++): ?><?= $rating !== null && $i <= (int)round((float)$rating) ? '★' : '☆' ?><?php endfor; ?>
                                </span>
                            </div>
                            <div class="text-white-50 small">
                                <?= e((string)($review['createdAt'] ?? '')) ?>
                                <?php if ($hasReply): ?><span class="badge bg-success-subtle text-success ms-2">Replied</span><?php endif; ?>
                            </div>
                        </div>
                        <p class="text-white-50 mb-2"><?= nl2br(e(mb_substr((string)($review['text'] ?? ''), 0, 800))) ?></p>
                        <?php if ($hasReply && $replyText !== ''): ?>
                            <div class="border-start border-2 ps-3 mb-2">
                                <div class="text-white small fw-semibold">Your reply</div>
                                <div class="text-white-50 small"><?= nl2br(e(mb_substr($replyText, 0, 500))) ?></div>
                            </div>
                        <?php endif; ?>
                        <form method="POST" class="d-flex gap-2 align-items-start">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reply_review">
                            <input type="hidden" name="review_id" value="<?= e($rid) ?>">
                            <textarea name="reply_text" class="form-control reply-text" rows="2" maxlength="4000" required placeholder="Write a public reply (max 4,000 characters)."></textarea>
                            <button type="submit" class="btn-outline-dark btn-sm text-nowrap">Queue reply</button>
                        </form>
                        <div class="mt-1">
                            <button type="button" class="btn btn-sm btn-outline-light draft-reply-btn" data-review-text="<?= e(mb_substr((string)($review['text'] ?? ''), 0, 1500)) ?>" data-rating="<?= e((string)($review['starRating'] ?? ($review['rating'] ?? ''))) ?>"><i class="ph ph-sparkle"></i> Draft with AI</button>
                            <span class="draft-status text-white-50 small ms-2"></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?php if ($replyJobs): ?>
            <div class="mt-3">
                <h3 class="h6 text-white mb-2">Recent reply jobs</h3>
                <div class="table-responsive">
                    <table class="table table-dark table-sm align-middle small mb-0">
                        <thead><tr><th>Job</th><th>Status</th><th>Details</th><th>Queued</th></tr></thead>
                        <tbody>
                        <?php foreach ($replyJobs as $job): ?>
                            <tr>
                                <td>#<?= (int)$job['id'] ?></td>
                                <td><?= e((string)$job['status']) ?></td>
                                <td class="text-truncate" style="max-width:420px"><?= e((string)($job['error_log'] ?? '')) ?></td>
                                <td class="text-white-50"><?= e((string)$job['created_at']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- Performance (location-level insights; Google has no per-post analytics) -->
    <div class="card-dark p-4 mb-4">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-1">
            <h2 class="h5 text-white mb-0">Performance</h2>
            <form method="GET" class="d-flex gap-2 align-items-center">
                <input type="date" name="from" class="form-control form-control-sm" value="<?= e($insightsFrom) ?>" style="background:#080c14;border:1px solid rgba(255,255,255,0.12);color:#fff;">
                <span class="text-white-50 small">to</span>
                <input type="date" name="to" class="form-control form-control-sm" value="<?= e($insightsTo) ?>" style="background:#080c14;border:1px solid rgba(255,255,255,0.12);color:#fff;">
                <button type="submit" class="btn-outline-dark btn-sm">Apply</button>
            </form>
        </div>
        <p class="text-white-50 small mb-3">Location-level daily metrics from Google (last 18 months; data arrives 2–3 days late). Google deprecated per-post insights — these totals are all that exists.</p>

        <?php if ($insightsSimulated || $keywordsSimulated): ?>
            <div class="alert alert-dark border border-warning text-warning small mb-3">
                <i class="ph ph-info me-1"></i> Sandbox answer (placeholder Zernio API key) — genuine performance data appears once live credentials are configured.
            </div>
        <?php elseif ($insightsError !== ''): ?>
            <div class="alert alert-dark border border-danger text-danger small mb-3"><?= e($insightsError) ?></div>
        <?php elseif (is_array($insights) && $insights !== []): ?>
            <?php
            $impressions = 0;
            foreach (['BUSINESS_IMPRESSIONS_MOBILE_SEARCH', 'BUSINESS_IMPRESSIONS_DESKTOP_SEARCH', 'BUSINESS_IMPRESSIONS_MOBILE_MAPS', 'BUSINESS_IMPRESSIONS_DESKTOP_MAPS'] as $ik) {
                $impressions += (int)($insights[$ik] ?? 0);
            }
            $tiles = [
                'Impressions'        => $impressions,
                'Website clicks'     => (int)($insights['WEBSITE_CLICKS'] ?? 0),
                'Call clicks'        => (int)($insights['CALL_CLICKS'] ?? 0),
                'Direction requests' => (int)($insights['BUSINESS_DIRECTION_REQUESTS'] ?? 0),
                'Conversations'      => (int)($insights['BUSINESS_CONVERSATIONS'] ?? 0),
                'Bookings'           => (int)($insights['BUSINESS_BOOKINGS'] ?? 0),
                'Food orders'        => (int)($insights['BUSINESS_FOOD_ORDERS'] ?? 0),
            ];
            ?>
            <div class="row g-3 mb-3">
                <?php foreach ($tiles as $label => $value): ?>
                <div class="col-6 col-md-3 col-xl">
                    <div class="border rounded-3 p-3 h-100">
                        <div class="fs-4 fw-bold text-white"><?= number_format($value) ?></div>
                        <div class="text-white-50 small"><?= e($label) ?></div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php if (count($insightRows) > 1): ?>
            <h3 class="h6 text-white mb-2">By location</h3>
            <div class="table-responsive mb-3">
                <table class="table table-dark table-sm align-middle small mb-0">
                    <thead><tr><th>Location</th><th>Impressions</th><th>Website clicks</th><th>Calls</th><th>Directions</th></tr></thead>
                    <tbody>
                    <?php foreach ($insightRows as $iRow): if (!is_array($iRow)) { continue; } $m = is_array($iRow['metrics'] ?? null) ? $iRow['metrics'] : []; $imp = 0; foreach (['BUSINESS_IMPRESSIONS_MOBILE_SEARCH','BUSINESS_IMPRESSIONS_DESKTOP_SEARCH','BUSINESS_IMPRESSIONS_MOBILE_MAPS','BUSINESS_IMPRESSIONS_DESKTOP_MAPS'] as $ik) { $imp += (int)($m[$ik] ?? 0); } $locLabel = (string)($iRow['locationId'] ?? ($iRow['location_id'] ?? ($iRow['name'] ?? 'Location'))); ?>
                        <tr>
                            <td class="text-white"><?= e(mb_substr($locLabel, 0, 80)) ?></td>
                            <td class="text-white-50"><?= number_format($imp) ?></td>
                            <td class="text-white-50"><?= number_format((int)($m['WEBSITE_CLICKS'] ?? 0)) ?></td>
                            <td class="text-white-50"><?= number_format((int)($m['CALL_CLICKS'] ?? 0)) ?></td>
                            <td class="text-white-50"><?= number_format((int)($m['BUSINESS_DIRECTION_REQUESTS'] ?? 0)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        <?php else: ?>
            <p class="text-white-50 mb-3">No insights returned for this range yet (Google reports metrics with a 2–3 day delay).</p>
        <?php endif; ?>

        <?php if (is_array($keywords) && $keywords !== []): ?>
            <h3 class="h6 text-white mb-2">Search keywords</h3>
            <div class="table-responsive">
                <table class="table table-dark table-sm align-middle small mb-0">
                    <thead><tr><th>Keyword</th><th>Month</th><th>Impressions</th></tr></thead>
                    <tbody>
                    <?php foreach ($keywords as $kw): ?>
                        <?php $kwMetrics = is_array($kw['metrics'] ?? null) ? $kw['metrics'] : []; ?>
                        <tr>
                            <td class="text-white"><?= e(mb_substr((string)($kw['dimension'] ?? '—'), 0, 80)) ?></td>
                            <td class="text-white-50"><?= e((string)($kw['date'] ?? '—')) ?></td>
                            <td class="text-white-50">
                                <?= isset($kwMetrics['impressions']) && $kwMetrics['impressions'] !== null
                                    ? number_format((int)$kwMetrics['impressions'])
                                    : (isset($kwMetrics['impressions_threshold']) ? '&lt; ' . e((string)$kwMetrics['impressions_threshold']) . ' (below Google\'s reporting threshold)' : '—') ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php elseif ($keywordsError !== '' && !$keywordsSimulated): ?>
            <p class="text-danger small mb-0"><?= e($keywordsError) ?></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="card-dark p-4">
        <h2 class="h5 text-white mb-3">Recent updates</h2>
        <?php if (!$recentJobs): ?>
            <p class="text-white-50 mb-0">No Google Business updates queued yet.</p>
        <?php else: ?>
            <div class="table-responsive">
                <table class="table table-dark table-hover align-middle mb-0">
                    <thead><tr><th>Job</th><th>Status</th><th>Details</th><th>Queued</th></tr></thead>
                    <tbody>
                    <?php foreach ($recentJobs as $job): ?>
                        <tr>
                            <td>#<?= (int)$job['id'] ?></td>
                            <td><?= e((string)$job['status']) ?></td>
                            <td class="text-truncate" style="max-width:520px"><?= e((string)($job['error_log'] ?? '')) ?></td>
                            <td class="text-white-50"><?= e((string)$job['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>
</div>

<script>
document.querySelectorAll('.draft-reply-btn').forEach(function (btn) {
    btn.addEventListener('click', function () {
        var wrap = btn.closest('div').parentElement;
        var textarea = wrap.querySelector('.reply-text');
        var status = btn.parentElement.querySelector('.draft-status');
        var token = wrap.querySelector('input[name="_token"], input[name="csrf_token"]');
        var fd = new FormData();
        fd.append('action', 'draft_review_reply');
        fd.append('review_text', btn.dataset.reviewText || '');
        fd.append('rating', btn.dataset.rating || '');
        if (token) fd.append(token.name, token.value);
        status.textContent = 'Drafting…';
        btn.disabled = true;
        fetch(window.location.pathname, {method: 'POST', body: fd, headers: {'X-Requested-With': 'XMLHttpRequest'}})
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (data.success && data.draft) {
                    textarea.value = data.draft;
                    status.textContent = 'Draft ready — edit before queuing.';
                } else {
                    status.textContent = data.error || 'Draft failed.';
                }
            })
            .catch(function () { status.textContent = 'Draft request failed.'; })
            .finally(function () { btn.disabled = false; });
    });
});
</script>

<?php require_once __DIR__ . '/includes/app_footer.php'; ?>
