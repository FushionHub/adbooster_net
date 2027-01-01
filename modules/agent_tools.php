<?php declare(strict_types=1);

/**
 * AI Agent tool layer — the ONLY way the agent touches the platform.
 *
 * Architecture (spec §4 / writing-block.md):
 *  - The model proposes tool calls; THIS executor decides. Every call is
 *    validated (typed inputs), tenant-scoped (user_id), policy-checked,
 *    executed through the platform's own services, and logged to
 *    `agent_tool_runs` with structured output.
 *  - ASYNC BOUNDARY preserved: mutating tools only enqueue jobs
 *    (SocialPostEngine::createPost / AsyncQueue::push) — no gateway HTTP in
 *    the request loop. Read tools read local rows (the cron-synced truth).
 *  - Money rules (hard, executor-enforced — the model cannot bypass them):
 *      · NO campaign launch tool exists — autonomous spend is impossible.
 *      · Budget tool only accepts DECREASES; increases are refused.
 *      · Pause/resume (protective) are allowed by default; a user may
 *        disable anything through their agent_policy JSON.
 */

require_once __DIR__ . '/social_post_engine.php';
require_once __DIR__ . '/AsyncQueue.php';

final class AgentTools
{
    /**
     * When true (interactive chat runs), mutating tools do NOT execute:
     * they return a pending_confirmation proposal the user must accept
     * with one click (ai-agent.php confirm_pending). Reads always run.
     */
    public static bool $requireConfirmation = false;

    /** Pending proposals collected during the current run. */
    public static array $pendingActions = [];
    /** Tool registry: name => [risk, description, params]. */
    public const TOOLS = [
        'get_connected_accounts' => [
            'risk'        => 'read',
            'description' => 'List the social and ad accounts the user connected, with platform and connection status.',
            'params'      => [],
        ],
        'get_posts' => [
            'risk'        => 'read',
            'description' => 'List the user’s posts (optionally filtered by status: scheduled, published, failed, cancelled).',
            'params'      => [
                'status' => ['type' => 'string', 'required' => false, 'description' => 'scheduled|published|failed|cancelled'],
            ],
        ],
        'get_publishing_status' => [
            'risk'        => 'read',
            'description' => 'Status of one post by id, including its publishing error when it failed.',
            'params'      => [
                'post_id' => ['type' => 'integer', 'required' => true, 'description' => 'Adsbooster post id'],
            ],
        ],
        'create_post' => [
            'risk'        => 'write_safe',
            'description' => 'Create a post for one organic platform and queue it (publishes within about a minute when scheduled now). Media is optional. Returns the queued post id — never claims it is published.',
            'params'      => [
                'platform'      => ['type' => 'string', 'required' => true, 'description' => 'facebook|instagram|tiktok|twitter|linkedin|pinterest|youtube|meta'],
                'caption'       => ['type' => 'string', 'required' => true, 'description' => 'The post text'],
                'media_url'     => ['type' => 'string', 'required' => false, 'description' => 'Path or URL of an already-uploaded image/video'],
                'scheduled_time' => ['type' => 'string', 'required' => false, 'description' => 'YYYY-MM-DD HH:MM — omit to publish as soon as the worker runs'],
            ],
        ],
        'cancel_post' => [
            'risk'        => 'write_safe',
            'description' => 'Cancel a scheduled post (withdraws the queued publish and any gateway registration).',
            'params'      => [
                'post_id' => ['type' => 'integer', 'required' => true],
            ],
        ],
        'get_campaigns' => [
            'risk'        => 'read',
            'description' => 'List the user’s ad campaigns with status, budget, spend and network.',
            'params'      => [],
        ],
        'get_campaign_analytics' => [
            'risk'        => 'read',
            'description' => 'Metrics for one campaign (impressions, clicks, spend, conversions from the nightly sync).',
            'params'      => [
                'campaign_id' => ['type' => 'integer', 'required' => true],
            ],
        ],
        'pause_campaign' => [
            'risk'        => 'write_safe',
            'description' => 'Pause a live campaign (stops spend on the network; queued and applied by the worker).',
            'params'      => [
                'campaign_id' => ['type' => 'integer', 'required' => true],
            ],
        ],
        'resume_campaign' => [
            'risk'        => 'write_safe',
            'description' => 'Resume a paused campaign (spend restarts; queued and applied by the worker).',
            'params'      => [
                'campaign_id' => ['type' => 'integer', 'required' => true],
            ],
        ],
        'decrease_campaign_budget' => [
            'risk'        => 'write_safe',
            'description' => 'LOWER a campaign’s budget (naira). Increases are refused by design — the agent may never raise spend.',
            'params'      => [
                'campaign_id'   => ['type' => 'integer', 'required' => true],
                'new_budget_ngn' => ['type' => 'number', 'required' => true, 'description' => 'The new LOWER daily/lifetime budget in ₦'],
            ],
        ],
        'get_account_usage' => [
            'risk'        => 'read',
            'description' => 'The user’s wallet state: ad credits, AI credits, plan.',
            'params'      => [],
        ],
    ];

    /**
     * The user's autonomy policy with safe defaults. Stored as JSON in
     * users.agent_policy; anything the user disabled is refused here —
     * executor-enforced, not UI-hidden.
     */
    public static function policyFor(int $userId): array
    {
        $defaults = [
            'allow_posting'         => true,  // queued, visible, cancellable
            'allow_campaign_pause'  => true,  // protective (stops spend)
            'allow_budget_decrease' => true,  // protective (lowers spend)
            'allow_resume'          => false, // restarts spend — opt-in
        ];
        try {
            $row = db()->fetchOne("SELECT agent_policy FROM users WHERE id = ?", [$userId]);
            $stored = json_decode((string)($row['agent_policy'] ?? ''), true);
            if (is_array($stored)) {
                return array_merge($defaults, array_intersect_key($stored, $defaults));
            }
        } catch (\Throwable $e) {
            // DB hiccup → defaults (conservative).
        }
        return $defaults;
    }

    /** Structured tool descriptions for the model (OpenAI-style schema). */
    public static function toolSchema(): array
    {
        $schema = [];
        foreach (self::TOOLS as $name => $meta) {
            $properties = [];
            $required = [];
            foreach ($meta['params'] as $pname => $p) {
                $properties[$pname] = ['type' => $p['type'], 'description' => $p['description']];
                if (!empty($p['required'])) {
                    $required[] = $pname;
                }
            }
            $schema[] = [
                'type'     => 'function',
                'function' => [
                    'name'        => $name,
                    'description' => $meta['description'],
                    'parameters'  => [
                        'type'       => 'object',
                        'properties' => $properties,
                        'required'   => $required,
                    ],
                ],
            ];
        }
        return $schema;
    }

    /**
     * Execute one tool call. NEVER throws for refusal/validation problems —
     * those return structured errors the model can see and explain.
     *
     * @return array{success:bool, data:mixed, error?:string, refused?:bool}
     */
    public static function execute(int $userId, string $tool, array $input, string $runId = ''): array
    {
        $startedAt = microtime(true);
        $tool = strtolower(trim($tool));
        $input = self::sanitizeInput($input);

        $log = static function (array $result) use ($userId, $tool, $input, $runId, $startedAt): array {
            try {
                db()->insert('agent_tool_runs', [
                    'user_id'      => $userId,
                    'run_id'       => $runId !== '' ? substr($runId, 0, 64) : null,
                    'tool'         => substr($tool, 0, 64),
                    'input_json'   => json_encode($input, JSON_UNESCAPED_UNICODE),
                    'output_json'  => json_encode($result, JSON_UNESCAPED_UNICODE),
                    'status'       => !empty($result['pending_confirmation']) ? 'pending_confirmation' : (($result['refused'] ?? false) ? 'refused' : (($result['success'] ?? false) ? 'ok' : 'error')),
                    'error'        => isset($result['error']) ? mb_substr((string)$result['error'], 0, 255) : null,
                    'duration_ms'  => (int)round((microtime(true) - $startedAt) * 1000),
                ]);
            } catch (\Throwable $e) {
                error_log('agent tool log failed: ' . $e->getMessage());
            }
            return $result;
        };

        if (!isset(self::TOOLS[$tool])) {
            return $log(['success' => false, 'refused' => true, 'error' => "Unknown tool '{$tool}'.", 'data' => null]);
        }

        // Typed input validation.
        foreach (self::TOOLS[$tool]['params'] as $pname => $p) {
            $present = array_key_exists($pname, $input) && $input[$pname] !== '' && $input[$pname] !== null;
            if (!empty($p['required']) && !$present) {
                return $log(['success' => false, 'refused' => true, 'error' => "Missing required parameter '{$pname}'.", 'data' => null]);
            }
            if ($present && $p['type'] === 'integer' && !is_numeric($input[$pname])) {
                return $log(['success' => false, 'refused' => true, 'error' => "Parameter '{$pname}' must be a number.", 'data' => null]);
            }
            if ($present && $p['type'] === 'number' && !is_numeric($input[$pname])) {
                return $log(['success' => false, 'refused' => true, 'error' => "Parameter '{$pname}' must be a number.", 'data' => null]);
            }
        }

        // Confirmation gate: mutating proposals are recorded and returned
        // for the user's 1-click confirmation; nothing executes yet.
        if (self::$requireConfirmation && (self::TOOLS[$tool]['risk'] ?? 'read') !== 'read') {
            $proposal = ['tool' => $tool, 'input' => $input];
            self::$pendingActions[] = $proposal;
            if (function_exists('audit_write')) {
                require_once __DIR__ . '/audit_log.php';
                audit_write('user', $userId, $userId, 'agent_action_proposed', 'agent_tool', $tool, ['input' => $input]);
            }
            return $log([
                'success' => false, 'pending_confirmation' => true,
                'error' => 'This action needs the user\'s 1-click confirmation before it runs.',
                'data' => $proposal + ['note' => 'Present this exact action to the user and ask them to confirm. Do NOT claim it was done.'],
            ]);
        }

        try {
            $result = match ($tool) {
                'get_connected_accounts'  => self::tConnectedAccounts($userId),
                'get_posts'               => self::tPosts($userId, (string)($input['status'] ?? '')),
                'get_publishing_status'   => self::tPublishingStatus($userId, (int)($input['post_id'] ?? 0)),
                'create_post'             => self::tCreatePost($userId, $input),
                'cancel_post'             => self::tCancelPost($userId, (int)($input['post_id'] ?? 0)),
                'get_campaigns'           => self::tCampaigns($userId),
                'get_campaign_analytics'  => self::tCampaignAnalytics($userId, (int)($input['campaign_id'] ?? 0)),
                'pause_campaign'          => self::tToggleCampaign($userId, (int)($input['campaign_id'] ?? 0), 'paused'),
                'resume_campaign'         => self::tToggleCampaign($userId, (int)($input['campaign_id'] ?? 0), 'active'),
                'decrease_campaign_budget' => self::tDecreaseBudget($userId, (int)($input['campaign_id'] ?? 0), (float)($input['new_budget_ngn'] ?? 0)),
                'get_account_usage'       => self::tAccountUsage($userId),
                default                   => ['success' => false, 'refused' => true, 'error' => 'Unhandled tool.', 'data' => null],
            };
        } catch (\Throwable $e) {
            return $log(['success' => false, 'error' => 'Tool execution failed: ' . $e->getMessage(), 'data' => null]);
        }

        // Unified audit trail for executed mutations (spec §5).
        if (($result['success'] ?? false) === true && (self::TOOLS[$tool]['risk'] ?? 'read') !== 'read' && function_exists('audit_write')) {
            require_once __DIR__ . '/audit_log.php';
            $entityType = str_contains($tool, 'campaign') ? 'ad_campaign' : 'scheduled_post';
            $entityId = (string)($input['campaign_id'] ?? ($input['post_id'] ?? ($result['data']['campaign_id'] ?? ($result['data']['post_id'] ?? ''))));
            audit_write('user', $userId, $userId, 'agent_tool_' . $tool, $entityType, $entityId !== '' ? $entityId : null, [
                'input' => $input,
                'reason' => 'Executed by AI Growth Copilot after executor policy checks' . (!empty($result['data']['queued']) ? ' (queued; gateway confirmation pending)' : '') . '.',
            ]);
        }

        return $log($result);
    }

    // ── Input hygiene ────────────────────────────────────────────────────

    private static function sanitizeInput(array $input): array
    {
        $clean = [];
        foreach ($input as $k => $v) {
            if (!is_string($k)) {
                continue;
            }
            if (is_string($v)) {
                $clean[$k] = trim($v);
            } elseif (is_scalar($v)) {
                $clean[$k] = $v;
            }
        }
        return $clean;
    }

    // ── Read tools ───────────────────────────────────────────────────────

    private static function tConnectedAccounts(int $userId): array
    {
        $rows = db()->fetchAll(
            "SELECT platform_name, account_type, display_name, status, created_at
               FROM connected_accounts WHERE user_id = ? ORDER BY created_at DESC",
            [$userId]
        );
        return ['success' => true, 'data' => $rows];
    }

    private static function tPosts(int $userId, string $status): array
    {
        $allowed = ['scheduled', 'published', 'failed', 'cancelled'];
        if ($status !== '' && !in_array($status, $allowed, true)) {
            return ['success' => false, 'refused' => true, 'error' => "status must be one of: " . implode('|', $allowed), 'data' => null];
        }
        $sql = "SELECT id, platform, caption, status, scheduled_time, gateway_post_id, publish_error
                  FROM scheduled_posts WHERE user_id = ?";
        $params = [$userId];
        if ($status !== '') {
            $sql .= " AND status = ?";
            $params[] = $status;
        }
        $sql .= " ORDER BY scheduled_time DESC LIMIT 25";
        return ['success' => true, 'data' => db()->fetchAll($sql, $params)];
    }

    private static function tPublishingStatus(int $userId, int $postId): array
    {
        if ($postId <= 0) {
            return ['success' => false, 'refused' => true, 'error' => 'post_id must be positive.', 'data' => null];
        }
        $row = db()->fetchOne(
            "SELECT id, platform, caption, status, scheduled_time, gateway_post_id, publish_error
               FROM scheduled_posts WHERE id = ? AND user_id = ?",
            [$postId, $userId]
        );
        if (!$row) {
            return ['success' => false, 'error' => "Post #{$postId} not found (or it is not yours).", 'data' => null];
        }
        return ['success' => true, 'data' => $row];
    }

    private static function tCampaigns(int $userId): array
    {
        $rows = db()->fetchAll(
            "SELECT id, campaign_name, campaign_type, objective, status, budget_type, budget_amount,
                    zernio_campaign_id, created_at
               FROM ad_campaigns WHERE user_id = ? ORDER BY created_at DESC LIMIT 25",
            [$userId]
        );
        return ['success' => true, 'data' => $rows];
    }

    private static function tCampaignAnalytics(int $userId, int $campaignId): array
    {
        if ($campaignId <= 0) {
            return ['success' => false, 'refused' => true, 'error' => 'campaign_id must be positive.', 'data' => null];
        }
        $campaign = db()->fetchOne(
            "SELECT id, campaign_name, status, budget_amount, budget_type, zernio_campaign_id
               FROM ad_campaigns WHERE id = ? AND user_id = ?",
            [$campaignId, $userId]
        );
        if (!$campaign) {
            return ['success' => false, 'error' => "Campaign #{$campaignId} not found (or it is not yours).", 'data' => null];
        }
        // Local, cron-synced metrics only — the request loop never calls the
        // gateway (async boundary). Absent rows mean "not synced yet", NOT zero.
        $metrics = db()->fetchAll(
            "SELECT date, impressions, clicks, spend, conversions
               FROM campaign_metrics_daily WHERE campaign_id = ? ORDER BY date DESC LIMIT 14",
            [$campaignId]
        );
        return ['success' => true, 'data' => ['campaign' => $campaign, 'recent_metrics' => $metrics]];
    }

    private static function tAccountUsage(int $userId): array
    {
        $row = db()->fetchOne(
            "SELECT ad_credits, ai_credits, plan_id FROM users WHERE id = ?",
            [$userId]
        );
        return ['success' => true, 'data' => $row ?: []];
    }

    // ── Write tools (queue producers only) ───────────────────────────────

    private static function tCreatePost(int $userId, array $input): array
    {
        $policy = self::policyFor($userId);
        if (empty($policy['allow_posting'])) {
            return ['success' => false, 'refused' => true, 'error' => 'Your automation policy does not allow the agent to create posts. Enable "allow_posting" in your agent settings.', 'data' => null];
        }
        $platform = strtolower((string)($input['platform'] ?? ''));
        $caption  = (string)($input['caption'] ?? '');
        $mediaUrl = trim((string)($input['media_url'] ?? ''));
        $when     = trim((string)($input['scheduled_time'] ?? ''));

        if (!in_array($platform, SocialPostEngine::SUPPORTED_PLATFORMS, true)) {
            return ['success' => false, 'refused' => true, 'error' => 'Platform must be one of: ' . implode('|', SocialPostEngine::SUPPORTED_PLATFORMS) . '.', 'data' => null];
        }
        if ($caption === '') {
            return ['success' => false, 'refused' => true, 'error' => 'caption is required.', 'data' => null];
        }
        if (mb_strlen($caption) > 5000) {
            return ['success' => false, 'refused' => true, 'error' => 'caption must be 5,000 characters or fewer.', 'data' => null];
        }
        $mediaType = $mediaUrl !== '' ? 'image' : 'text_only';
        $scheduledAt = null;
        if ($when !== '') {
            $ts = strtotime($when);
            if ($ts === false) {
                return ['success' => false, 'refused' => true, 'error' => 'scheduled_time must be YYYY-MM-DD HH:MM.', 'data' => null];
            }
            $scheduledAt = date('Y-m-d H:i:s', $ts);
        }

        try {
            $result = SocialPostEngine::createPost(
                $userId,
                $platform,
                $caption,
                $mediaUrl !== '' ? $mediaUrl : null,
                $mediaType,
                $scheduledAt
            );
        } catch (\Throwable $e) {
            return ['success' => false, 'error' => 'The platform refused the post: ' . $e->getMessage(), 'data' => null];
        }

        // createPost returns the queued row state — the post is QUEUED, not
        // published; the model must describe it that way.
        return ['success' => true, 'data' => [
            'post_id' => (int)($result['post_id'] ?? 0),
            'status'  => (string)($result['status'] ?? 'scheduled'),
            'note'    => 'The post is queued. The worker publishes it out-of-band; check get_publishing_status to confirm.',
        ]];
    }

    private static function tCancelPost(int $userId, int $postId): array
    {
        if ($postId <= 0) {
            return ['success' => false, 'refused' => true, 'error' => 'post_id must be positive.', 'data' => null];
        }
        // cancelPost is status-checked internally; scope to the owner first.
        $owns = db()->fetchOne("SELECT id FROM scheduled_posts WHERE id = ? AND user_id = ?", [$postId, $userId]);
        if (!$owns) {
            return ['success' => false, 'error' => "Post #{$postId} not found (or it is not yours).", 'data' => null];
        }
        $ok = SocialPostEngine::cancelPost($postId);
        return $ok
            ? ['success' => true, 'data' => ['post_id' => $postId, 'status' => 'cancelled']]
            : ['success' => false, 'error' => 'Only scheduled posts can be cancelled.', 'data' => null];
    }

    private static function tToggleCampaign(int $userId, int $campaignId, string $target): array
    {
        $policy = self::policyFor($userId);
        if ($target === 'active' && empty($policy['allow_resume'])) {
            return ['success' => false, 'refused' => true, 'error' => 'Your automation policy does not allow the agent to resume campaigns (spend restarts). Enable "allow_resume" in your agent settings.', 'data' => null];
        }
        if ($campaignId <= 0) {
            return ['success' => false, 'refused' => true, 'error' => 'campaign_id must be positive.', 'data' => null];
        }
        $campaign = db()->fetchOne(
            "SELECT id, status, campaign_name, zernio_campaign_id FROM ad_campaigns WHERE id = ? AND user_id = ?",
            [$campaignId, $userId]
        );
        if (!$campaign) {
            return ['success' => false, 'error' => "Campaign #{$campaignId} not found (or it is not yours).", 'data' => null];
        }
        if (trim((string)($campaign['zernio_campaign_id'] ?? '')) === '') {
            return ['success' => false, 'error' => "Campaign #{$campaignId} is not live on the network yet (status: {$campaign['status']}) — there is nothing to " . ($target === 'paused' ? 'pause' : 'resume') . '.', 'data' => null];
        }
        $current = (string)$campaign['status'];
        if ($current === $target) {
            return ['success' => true, 'data' => ['campaign_id' => $campaignId, 'status' => $current, 'note' => "Already {$target} — nothing changed."]];
        }
        if ($target === 'paused' && !in_array($current, ['active', 'pending'], true)) {
            return ['success' => false, 'error' => "Campaign is '{$current}' — pausing applies to active campaigns.", 'data' => null];
        }
        if ($target === 'active' && $current !== 'paused') {
            return ['success' => false, 'error' => "Campaign is '{$current}' — resuming applies to paused campaigns.", 'data' => null];
        }

        // Async boundary: enqueue; the worker applies the gateway-confirmed
        // status and updates the row (and notifies the user).
        AsyncQueue::push(
            $userId,
            'zernio_toggle_status',
            ['internal_campaign_id' => $campaignId, 'zernio_campaign_id' => (string)$campaign['zernio_campaign_id'], 'target_status' => $target],
            null,
            'campaign-toggle:' . $campaignId
        );
        return ['success' => true, 'data' => [
            'campaign_id' => $campaignId,
            'queued'      => true,
            'note'        => "Pause/resume queued — the worker applies it on the network and the local status flips only on the gateway's confirmation.",
        ]];
    }

    private static function tDecreaseBudget(int $userId, int $campaignId, float $newBudgetNgn): array
    {
        $policy = self::policyFor($userId);
        if (empty($policy['allow_budget_decrease'])) {
            return ['success' => false, 'refused' => true, 'error' => 'Your automation policy does not allow the agent to change budgets.', 'data' => null];
        }
        if ($campaignId <= 0 || $newBudgetNgn <= 0) {
            return ['success' => false, 'refused' => true, 'error' => 'campaign_id and a positive new_budget_ngn are required.', 'data' => null];
        }
        $campaign = db()->fetchOne(
            "SELECT id, budget_amount, budget_type, zernio_campaign_id FROM ad_campaigns WHERE id = ? AND user_id = ?",
            [$campaignId, $userId]
        );
        if (!$campaign) {
            return ['success' => false, 'error' => "Campaign #{$campaignId} not found (or it is not yours).", 'data' => null];
        }
        if (trim((string)($campaign['zernio_campaign_id'] ?? '')) === '') {
            return ['success' => false, 'error' => 'The campaign is not live on the network yet — edit the campaign instead.', 'data' => null];
        }
        $current = (float)$campaign['budget_amount'];
        if ($newBudgetNgn >= $current) {
            // THE money rule: the agent may never raise spend.
            return ['success' => false, 'refused' => true, 'error' => sprintf('Refused: the agent can only LOWER budgets (current ₦%s; requested ₦%s). Increase budgets yourself in the campaign editor.', number_format($current, 2), number_format($newBudgetNgn, 2)), 'data' => null];
        }

        AsyncQueue::push(
            $userId,
            'zernio_set_budget',
            [
                'internal_campaign_id' => $campaignId,
                'zernio_campaign_id' => (string)$campaign['zernio_campaign_id'],
                'new_budget_ngn' => $newBudgetNgn,
                'new_budget_type' => (string)$campaign['budget_type'],
                'change_token' => bin2hex(random_bytes(8)),
            ],
            null,
            'campaign-budget:' . $campaignId
        );
        return ['success' => true, 'data' => [
            'campaign_id' => $campaignId,
            'old_budget'  => $current,
            'new_budget'  => $newBudgetNgn,
            'queued'      => true,
            'note'        => 'Budget decrease queued — the worker applies it through the gateway.',
        ]];
    }
}
