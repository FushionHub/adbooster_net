<?php declare(strict_types=1);

/**
 * REST API v1: Campaigns Endpoint
 * Adsbooster.net
 *
 * GET    /api/v1/campaigns.php           - List user's campaigns
 * GET    /api/v1/campaigns.php?id={id}   - Retrieve single campaign
 * POST   /api/v1/campaigns.php           - Create new ad campaign
 * PUT    /api/v1/campaigns.php?id={id}   - Update / Pause / Resume campaign
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

$userId = (int)$auth['user']['id'];
$campaignId = isset($_GET['id']) ? (int)$_GET['id'] : null;

switch ($method) {
    case 'GET':
        handleListCampaigns($userId, $campaignId);
        break;
    case 'POST':
        handleCreateCampaign($userId);
        break;
    case 'PUT':
    case 'PATCH':
        if ($campaignId === null) {
            jsonResponse(400, ['success' => false, 'error' => 'Campaign ID is required (e.g. ?id=123).']);
        }
        handleUpdateCampaign($userId, $campaignId);
        break;
    default:
        jsonResponse(405, ['success' => false, 'error' => 'Method not allowed.']);
}

function handleListCampaigns(int $userId, ?int $campaignId): void
{
    if ($campaignId !== null) {
        $campaign = db()->fetchOne(
            "SELECT id, campaign_name, campaign_type, objective, budget_type,
                    budget_amount, status, autopilot_enabled, execution_mode, zernio_campaign_id, zernio_ad_account_id,
                    created_at, updated_at
             FROM ad_campaigns
             WHERE id = ? AND user_id = ?",
            [$campaignId, $userId]
        );

        if ($campaign === null) {
            jsonResponse(404, ['success' => false, 'error' => 'Campaign not found.']);
        }

        jsonResponse(200, ['success' => true, 'campaign' => $campaign]);
    }

    $page = max(1, (int)($_GET['page'] ?? 1));
    $limit = min(100, max(1, (int)($_GET['limit'] ?? 20)));
    $offset = ($page - 1) * $limit;
    $status = $_GET['status'] ?? null;

    $sql = "SELECT id, campaign_name, campaign_type, objective, budget_type,
                   budget_amount, status, autopilot_enabled, execution_mode, zernio_campaign_id, zernio_ad_account_id,
                   created_at, updated_at
            FROM ad_campaigns
            WHERE user_id = ?";
    $params = [$userId];

    if ($status !== null && in_array($status, ['pending', 'active', 'paused', 'completed', 'rejected'], true)) {
        $sql .= " AND status = ?";
        $params[] = $status;
    }

    // Parameterized even though $status is allowlisted — the count must stay
    // safe under the same rules as the list query, forever.
    $countWhere  = 'user_id = ?';
    $countParams = [$userId];
    if ($status !== null) {
        $countWhere .= ' AND status = ?';
        $countParams[] = $status;
    }
    $total = db()->count('ad_campaigns', $countWhere, $countParams);

    $sql .= " ORDER BY created_at DESC LIMIT {$limit} OFFSET {$offset}";
    $campaigns = db()->fetchAll($sql, $params);

    jsonResponse(200, [
        'success'    => true,
        'campaigns'  => $campaigns,
        'pagination' => [
            'page'        => $page,
            'limit'       => $limit,
            'total'       => $total,
            'total_pages' => (int)ceil($total / $limit),
        ],
    ]);
}

function handleCreateCampaign(int $userId): void
{
    $body = getRequestBody();

    $required = ['campaign_name', 'campaign_type'];
    foreach ($required as $field) {
        if (empty($body[$field])) {
            jsonResponse(400, ['success' => false, 'error' => "Missing required field: {$field}"]);
        }
    }

    $validTypes = ['meta', 'instagram', 'tiktok', 'google_ads', 'linkedin', 'pinterest', 'x', 'reddit', 'openai', 'snapchat', 'microsoft_ads', 'amazon', 'apple', 'trade_desk', 'whatsapp', 'combo_pack'];
    if (!in_array($body['campaign_type'], $validTypes, true)) {
        jsonResponse(400, ['success' => false, 'error' => 'Invalid campaign type. Valid: ' . implode(', ', $validTypes)]);
    }
    if ($body['campaign_type'] === 'combo_pack') {
        jsonResponse(400, ['success' => false, 'error' => 'Multi-network campaigns are not supported by this endpoint yet. Create one campaign per connected ad account.']);
    }
    if ($body['campaign_type'] === 'whatsapp' && trim((string)($body['creative_media_url'] ?? '')) === '') {
        jsonResponse(400, ['success' => false, 'error' => 'Click-to-WhatsApp campaigns require an image or video creative.']);
    }
    $templateValue = $body['wa_message_template_id'] ?? (
        is_array($body['targeting_spec'] ?? null)
            ? ($body['targeting_spec']['wa_message_template_id'] ?? '')
            : ''
    );
    if (!is_scalar($templateValue)) {
        jsonResponse(400, ['success' => false, 'error' => 'wa_message_template_id must be text.']);
    }
    $waMessageTemplateId = trim((string)$templateValue);
    if ($waMessageTemplateId !== '' && strlen($waMessageTemplateId) > 255) {
        jsonResponse(400, ['success' => false, 'error' => 'wa_message_template_id must be 255 characters or fewer.']);
    }

    $budgetType = (string)($body['budget_type'] ?? 'daily');
    $budgetAmount = (float)($body['budget_amount'] ?? $body['budget'] ?? 15000.00);
    if ($budgetAmount <= 0) {
        jsonResponse(400, ['success' => false, 'error' => 'Budget amount must be greater than zero.']);
    }

    require_once __DIR__ . '/../../modules/rate_sheet.php';

    // The budget STRUCTURE must be one the platform understands — an
    // unknown value would silently be treated as "daily" and turn a
    // lifetime commitment into a daily one.
    if (!RateSheet::isValidBudgetType($budgetType)) {
        jsonResponse(400, ['success' => false, 'error' => 'budget_type must be daily or lifetime.']);
    }
    $budgetType = RateSheet::normalizeBudgetType($budgetType);

    // The timeline is one of the published pacing options — the money is
    // paced over exactly that many days.
    $campaignDays = (int)($body['campaign_days'] ?? 30);
    if (!in_array($campaignDays, RateSheet::durationOptions(), true)) {
        jsonResponse(400, ['success' => false, 'error' => 'campaign_days must be one of: '
            . implode(', ', RateSheet::durationOptions()) . '.']);
    }

    // The ad network does not accept campaigns below its own minimum, so the
    // floor is enforced HERE instead of being silently rounded up later.
    $minimumBudget = RateSheet::minimumDailyBudgetNgn();
    if ($budgetAmount < $minimumBudget) {
        jsonResponse(400, ['success' => false, 'error' => 'The budget must be at least '
            . price_ngn_fmt($minimumBudget) . ' — the ad network does not accept campaigns below that.',
            'minimum_ngn' => $minimumBudget]);
    }

    // The budget is NAIRA (the platform currency) and the wallet is the ad
    // budget: a daily budget commits daily × timeline days, a lifetime budget
    // commits its full amount. The same number is debited here and refunded
    // by the worker if the gateway permanently rejects the launch.
    $committedNgn = RateSheet::committedCampaignCost($budgetAmount, $budgetType, $campaignDays);

    $wallet = db()->fetchOne("SELECT ad_credits FROM users WHERE id = ?", [$userId]);
    $balance = (float)($wallet['ad_credits'] ?? 0);
    if ($balance < $committedNgn) {
        jsonResponse(402, ['success' => false, 'error' => 'Insufficient ad credits. This campaign commits '
            . price_ngn_fmt($committedNgn) . ' but the wallet holds ' . price_ngn_fmt($balance)
            . '. Top up the wallet before creating it.', 'required_ngn' => $committedNgn, 'balance_ngn' => $balance]);
    }

    $accountPlatforms = match ($body['campaign_type']) {
        'meta', 'instagram', 'whatsapp' => ['meta', 'facebook', 'instagram', 'metaads'],
        'tiktok' => ['tiktok', 'tiktokads'],
        'google_ads' => ['google', 'google_ads', 'googleads'],
        'linkedin' => ['linkedin', 'linkedinads'],
        'pinterest' => ['pinterest', 'pinterestads'],
        'x' => ['x', 'twitter', 'xads'],
        'reddit' => ['reddit', 'redditads'],
        'openai' => ['openai', 'openaiads', 'chatgpt'],
        'snapchat' => ['snapchat', 'snapchatads'],
        'microsoft_ads' => ['microsoft_ads', 'microsoftads', 'microsoft'],
        'amazon' => ['amazon', 'amazonads'],
        'apple' => ['apple', 'appleads'],
        'trade_desk' => ['trade_desk', 'tradedesk', 'tradedeskads'],
        default => [],
    };
    $accountPlaceholders = implode(', ', array_fill(0, count($accountPlatforms), '?'));
    $adAccount = db()->fetchOne(
        "SELECT external_account_id FROM connected_accounts
          WHERE user_id = ? AND gateway_provider = 'zernio'
            AND account_type = 'ad_account' AND status = 'connected'
            AND platform_name IN ({$accountPlaceholders})
          ORDER BY id DESC LIMIT 1",
        array_merge([$userId], $accountPlatforms)
    );
    $adAccountId = trim((string)($adAccount['external_account_id'] ?? ''));
    if ($adAccountId === '') {
        jsonResponse(409, ['success' => false, 'error' => 'Connect a verified ad account for this campaign type before launching. No campaign or wallet debit was created.']);
    }

    $campaignId = 0;
    $jobId = 0;
    $zPlatforms = [];
    $adAccountId = '';
    try {
        db()->query("BEGIN");

        // Debit the committed budget first — inside the same transaction as
        // the campaign row, so a failure can never leave a free campaign.
        // The debit is CONDITIONAL (balance must still cover it), so two
        // concurrent creations can never overdraw the wallet.
        $debited = db()->query(
            "UPDATE users SET ad_credits = ad_credits - ? WHERE id = ? AND ad_credits >= ?",
            [$committedNgn, $userId, $committedNgn]
        )->rowCount();
        if ($debited < 1) {
            throw new \RuntimeException('insufficient ad credits');
        }

        $campaignId = db()->insert('ad_campaigns', [
            'user_id'            => $userId,
            'campaign_name'      => trim($body['campaign_name']),
            'campaign_type'      => $body['campaign_type'],
            'objective'          => trim($body['objective'] ?? 'traffic'),
            'budget_type'        => $budgetType,
            'budget_amount'      => $budgetAmount,
            'targeting_spec'     => !empty($body['targeting_spec']) ? json_encode($body['targeting_spec']) : null,
            'headline'           => trim($body['headline'] ?? ''),
            'primary_text'       => trim($body['primary_text'] ?? ''),
            'destination_url'    => trim($body['destination_url'] ?? ''),
            'creative_media_url' => trim($body['creative_media_url'] ?? '') ?: null,
            'status'             => 'pending',
            'autopilot_enabled'  => (int)($body['autopilot_enabled'] ?? 1),
            'execution_mode'     => in_array(trim((string)($body['execution_mode'] ?? 'autopilot')), ['copilot', 'autopilot'], true) ? trim((string)$body['execution_mode']) : 'autopilot',
            'created_at'         => date('Y-m-d H:i:s'),
            'updated_at'         => date('Y-m-d H:i:s'),
        ]);

        db()->insert('transactions', [
            'user_id'     => $userId,
            'gateway'     => 'wallet',
            'type'        => 'ad_campaign_fee',
            'amount'      => $committedNgn,
            'currency'    => 'NGN',
            'status'      => 'successful',
        ]);

        // ── Launch ASYNCHRONOUSLY via the Zernio queue ──
        // This endpoint never performs a synchronous external call: it enqueues
        // a zernio_launch_ad job and replies instantly; the worker performs the
        // gateway launch and only then records the real Zernio mapping.
        $platformRoutes = [
            'meta'       => ['meta'],
            'instagram'  => ['meta'],
            'tiktok'     => ['tiktok'],
            'google_ads' => ['google'],
            'linkedin'   => ['linkedin'],
            'pinterest'  => ['pinterest'],
            'x'          => ['x'],
            'reddit'     => ['reddit'],
            'openai'     => ['openai'],
            'snapchat'   => ['snapchat'],
            'microsoft_ads' => ['microsoft_ads'],
            'amazon'     => ['amazon'],
            'apple'      => ['apple'],
            'trade_desk' => ['trade_desk'],
            'whatsapp'   => ['whatsapp'],
        ];
        $zPlatforms = $platformRoutes[$body['campaign_type']] ?? ['meta'];

        // Persist routing telemetry now; Zernio's campaign id is recorded by
        // the worker exclusively from the confirmed gateway answer. The launch
        // fee is the exact wallet debit, so a rejected launch refunds precisely
        // what was taken.
        $spec = is_array($body['targeting_spec'] ?? null) ? $body['targeting_spec'] : [];
        $spec['gateway']              = 'zernio';
        $spec['zernio_ad_account_id'] = $adAccountId;
        $spec['platforms']            = $zPlatforms;
        $spec['created_via']          = 'api_v1';
        if ($body['campaign_type'] === 'whatsapp' && $waMessageTemplateId !== '') {
            $spec['wa_message_template_id'] = $waMessageTemplateId;
        }
        // One definition of the commitment + pacing record (shared with the
        // launcher, the edit page and the worker).
        $spec = array_merge($spec, RateSheet::commitmentSpec(
            $budgetAmount,
            $budgetType,
            $campaignDays,
            null,
            $committedNgn
        ));
        $spec['launch_fee_ngn']       = $committedNgn;
        db()->update('ad_campaigns', [
            'zernio_ad_account_id' => $adAccountId,
            'targeting_spec'       => json_encode($spec),
        ], 'id = ?', [$campaignId]);

        // The queue row is inserted INSIDE the same transaction as the wallet
        // debit: when the queue is unavailable the whole thing rolls back, so
        // no money is taken for a campaign that could not be queued (and no
        // job exists that would launch it later).
        require_once __DIR__ . '/../../modules/AsyncQueue.php';
        $jobId = AsyncQueue::push($userId, 'zernio_launch_ad', [
            'internal_campaign_id' => $campaignId,
            'ad_account_id'        => $adAccountId,
            'platforms'            => $zPlatforms,
        ], null, 'campaign:' . $campaignId);

        if ($jobId <= 0) {
            throw new \RuntimeException('queue-unavailable');
        }

        db()->query("COMMIT");
    } catch (\Throwable $e) {
        try {
            db()->query("ROLLBACK");
        } catch (\Throwable $ignoreRollback) {
            // No open transaction — nothing to undo.
        }
        error_log('API campaign create failed: ' . $e->getMessage());
        if ($e->getMessage() === 'queue-unavailable') {
            jsonResponse(503, ['success' => false, 'error' => 'The background queue is unavailable, so the campaign was not created. No ad credits were taken.']);
        }
        if ($e->getMessage() === 'insufficient ad credits') {
            jsonResponse(402, ['success' => false, 'error' => 'Insufficient ad credits. This campaign commits '
                . price_ngn_fmt($committedNgn) . ' but the wallet no longer covers it. No ad credits were taken.',
                'required_ngn' => $committedNgn]);
        }
        jsonResponse(500, ['success' => false, 'error' => 'Could not create the campaign. No ad credits were taken.']);
    }

    jsonResponse(202, [
        'success'     => true,
        'message'     => 'Campaign queued. Background workers are provisioning the launch via the Zernio Ads Gateway; the campaign becomes active when Zernio confirms it.',
        'job_id'      => $jobId,
        'campaign_id' => $campaignId,
        'campaign'    => [
            'id'            => $campaignId,
            'name'          => trim($body['campaign_name']),
            'type'          => $body['campaign_type'],
            'budget_amount' => $budgetAmount,
            'committed_ngn' => $committedNgn,
            'status'        => 'pending',
            'zernio_ad_account_id' => $adAccountId,
        ]
    ]);
}

function handleUpdateCampaign(int $userId, int $campaignId): void
{
    $campaign = db()->fetchOne(
        "SELECT * FROM ad_campaigns WHERE id = ? AND user_id = ?",
        [$campaignId, $userId]
    );

    if ($campaign === null) {
        jsonResponse(404, ['success' => false, 'error' => 'Campaign not found.']);
    }

    require_once __DIR__ . '/../../modules/rate_sheet.php';
    require_once __DIR__ . '/../../modules/AsyncQueue.php';

    $body = getRequestBody();

    $allowedFields = [
        'campaign_name', 'objective',
        'headline', 'primary_text', 'destination_url', 'creative_media_url',
        'autopilot_enabled', 'execution_mode',
    ];
    if (isset($body['execution_mode']) && !in_array(trim((string)$body['execution_mode']), ['copilot', 'autopilot'], true)) {
        jsonResponse(400, ['success' => false, 'error' => 'execution_mode must be copilot or autopilot.']);
    }

    $updates = [];
    foreach ($allowedFields as $field) {
        if (array_key_exists($field, $body)) {
            $updates[$field] = $body[$field];
        }
    }

    // ── Budget (₦) + wallet ───────────────────────────────────────
    // The budget is naira and the wallet is the spend ceiling. What the
    // campaign commits is daily × timeline days (a lifetime budget commits
    // its full amount) — the same number the launcher debited.
    $budgetType   = (string)($body['budget_type'] ?? ($campaign['budget_type'] ?? 'daily'));
    $budgetAmount = array_key_exists('budget_amount', $body)
        ? (float)$body['budget_amount']
        : (float)($campaign['budget_amount'] ?? 0);

    if (!RateSheet::isValidBudgetType($budgetType)) {
        jsonResponse(400, ['success' => false, 'error' => 'budget_type must be daily or lifetime.']);
    }
    $budgetType = RateSheet::normalizeBudgetType($budgetType);
    if ($budgetAmount <= 0) {
        jsonResponse(400, ['success' => false, 'error' => 'Budget amount must be greater than zero.']);
    }

    $minimumBudget = RateSheet::minimumDailyBudgetNgn();
    if ($budgetAmount < $minimumBudget) {
        jsonResponse(400, ['success' => false, 'error' => 'The budget must be at least '
            . price_ngn_fmt($minimumBudget) . ' — the ad network does not accept campaigns below that.',
            'minimum_ngn' => $minimumBudget]);
    }

    $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
    $campaignDays = (int)($body['campaign_days'] ?? ($spec['campaign_days'] ?? 30));
    if (!in_array($campaignDays, RateSheet::durationOptions(), true)) {
        jsonResponse(400, ['success' => false, 'error' => 'campaign_days must be one of: '
            . implode(', ', RateSheet::durationOptions()) . '.']);
    }

    $isLive = !empty($campaign['zernio_campaign_id']);

    // The wallet delta is computed from the REMAINING commitment, exactly as
    // the worker computes it: a campaign that has been running for a few days
    // may only be re-priced for the days that are left. The API check and the
    // worker check therefore agree on the number.
    $change = RateSheet::budgetChangeDelta(
        $campaign,
        $spec,
        $budgetAmount,
        $budgetType,
        $campaignDays,
        $isLive ? AsyncQueue::campaignSpendNgn($campaignId) : null
    );
    if (!empty($change['expired'])) {
        jsonResponse(409, ['success' => false, 'error' => 'The prepaid commitment for this campaign has ended, so its budget can no longer be changed. Start a new campaign to spend more.']);
    }
    $walletDelta  = (float)$change['delta_ngn'];
    $newCommitted = (float)$change['new_remaining_ngn'];

    // A budget change is more than a wallet movement: the amount, the budget
    // STRUCTURE and the timeline can all change while the committed amount
    // stays the same (daily ₦15,000 × 30 days == lifetime ₦450,000). The
    // wallet delta decides whether money moves; this decides whether the
    // campaign changes at all.
    $currentType   = RateSheet::normalizeBudgetType((string)($campaign['budget_type'] ?? 'daily'));
    $currentAmount = round((float)($campaign['budget_amount'] ?? 0), 2);
    $currentDays   = (int)($spec['campaign_days'] ?? 30);
    $structureChanged = ($budgetType !== $currentType)
        || (round($budgetAmount, 2) !== $currentAmount)
        || ($campaignDays !== $currentDays);
    $budgetChanged = $structureChanged || abs($walletDelta) >= 0.01;

    $statusJobId  = 0;
    $budgetJobId  = 0;
    $statusQueued = null;

    // Pause / Resume MUST happen on Zernio's side; ASYNCHRONOUSLY. The
    // request enqueues a zernio_toggle_status job (202) and the local
    // status is persisted only when the worker records Zernio's
    // confirmation — the table never diverges from gateway truth.
    if (isset($body['status'])) {
        $newStatus = $body['status'];
        if (!in_array($newStatus, ['active', 'paused'], true)) {
            jsonResponse(400, ['success' => false, 'error' => 'Can only pause or resume a campaign (status: active/paused).']);
        }

        if (empty($campaign['zernio_campaign_id'])) {
            jsonResponse(409, ['success' => false, 'error' => "Campaign not yet mapped to the Zernio Ads Engine — the launch job is queued. Fetch the campaign again once the worker confirms the launch."]);
        }

        require_once __DIR__ . '/../../modules/AsyncQueue.php';
        $statusJobId = AsyncQueue::push($userId, 'zernio_toggle_status', [
            'internal_campaign_id' => $campaignId,
            'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
            'target_status'        => $newStatus,
        ], null, 'campaign-toggle:' . $campaignId);

        if ($statusJobId <= 0) {
            jsonResponse(503, ['success' => false, 'error' => 'The background queue is temporarily unavailable. Status left unchanged — retry shortly.']);
        }

        $statusQueued = $newStatus;
    }

    if ($budgetChanged && $isLive) {
        // A live campaign is changed on the ad network FIRST: the gateway
        // confirms the new budget, and only then do the local row and the
        // wallet follow (worker-side).
        $wallet  = db()->fetchOne("SELECT ad_credits FROM users WHERE id = ?", [$userId]);
        $balance = (float)($wallet['ad_credits'] ?? 0);
        if ($walletDelta > 0 && $balance < $walletDelta) {
            jsonResponse(402, ['success' => false, 'error' => 'Insufficient ad credits. This change needs '
                . price_ngn_fmt($walletDelta) . ' more and the wallet holds ' . price_ngn_fmt($balance)
                . '. The live budget was left unchanged.', 'required_ngn' => $walletDelta, 'balance_ngn' => $balance]);
        }

        require_once __DIR__ . '/../../modules/AsyncQueue.php';
        // A newer budget request SUPERSEDES an older pending one: the queue
        // key is the same, so the newest request replaces the waiting job
        // instead of being silently dropped by the dedup.
        $budgetJob = AsyncQueue::pushSuperseding($userId, 'zernio_set_budget', [
            'internal_campaign_id' => $campaignId,
            'zernio_campaign_id'   => (string)$campaign['zernio_campaign_id'],
            'new_budget_ngn'       => $budgetAmount,
            'new_budget_type'      => $budgetType,
            'campaign_days'        => $campaignDays,
            'change_token'         => bin2hex(random_bytes(8)),
        ], null, 'campaign-budget:' . $campaignId);
        $budgetJobId = (int)($budgetJob['job_id'] ?? 0);

        if ($budgetJobId <= 0) {
            jsonResponse(503, ['success' => false, 'error' => 'The background queue is temporarily unavailable. The budget was left unchanged — retry shortly.']);
        }
        if (($budgetJob['status'] ?? '') === 'busy') {
            jsonResponse(409, ['success' => false, 'error' => 'A budget change for this campaign is already being processed. Wait for it to finish, then retry.', 'job_id' => $budgetJobId]);
        }
    }

    if (empty($updates) && !$budgetChanged) {
        jsonResponse(400, ['success' => false, 'error' => 'No valid fields provided to update.']);
    }

    if (!empty($updates)) {
        $updates['updated_at'] = date('Y-m-d H:i:s');
        db()->update('ad_campaigns', $updates, 'id = ? AND user_id = ?', [$campaignId, $userId]);
    }

    if ($budgetChanged && !$isLive) {
        // Not launched yet → the change is applied locally and the wallet
        // follows immediately (the launch worker reads the row when it runs).
        $spec = array_merge($spec, RateSheet::commitmentSpec(
            $budgetAmount,
            $budgetType,
            $campaignDays,
            $spec['commitment_started_at'] ?? null,
            $newCommitted
        ));
        $spec['launch_fee_ngn']       = $newCommitted;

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
            db()->update('ad_campaigns', [
                'budget_type'    => $budgetType,
                'budget_amount'  => $budgetAmount,
                'targeting_spec' => json_encode($spec),
            ], 'id = ? AND user_id = ?', [$campaignId, $userId]);
            db()->query("COMMIT");
        } catch (\Throwable $e) {
            try {
                db()->query("ROLLBACK");
            } catch (\Throwable $ignoreRollback) {
                // No open transaction — nothing to undo.
            }
            if ($e->getMessage() === 'insufficient ad credits') {
                jsonResponse(402, ['success' => false, 'error' => 'Insufficient ad credits for the new budget. The campaign was left unchanged.']);
            }
            error_log('API campaign budget update failed: ' . $e->getMessage());
            jsonResponse(500, ['success' => false, 'error' => 'Could not update the campaign. The budget was left unchanged.']);
        }
    }

    $response = ['success' => true, 'message' => 'Campaign updated successfully.'];
    if ($statusJobId > 0) {
        $response['status_job_id'] = $statusJobId;
        $response['status_requested'] = $statusQueued;
        $response['current_confirmed_status'] = (string)$campaign['status'];
        $response['message'] = "{$statusQueued} request queued for Zernio (job #{$statusJobId}). The status is applied and locally persisted when the gateway confirms it.";
        $response['http_status'] = 202;
    }
    if ($budgetJobId > 0) {
        $response['budget_job_id'] = $budgetJobId;
        $response['budget_ngn'] = $budgetAmount;
        $response['message'] .= ' The new budget was sent to Zernio (job #' . $budgetJobId . ') — the campaign and your wallet follow when the gateway confirms it.';
        $response['http_status'] = 202;
    }
    if ($budgetChanged && !$isLive) {
        $response['budget_ngn'] = $budgetAmount;
        $response['wallet_delta_ngn'] = $walletDelta;
    }

    $httpStatus = (int)($response['http_status'] ?? 200);
    unset($response['http_status']);
    jsonResponse($httpStatus, $response);
}
