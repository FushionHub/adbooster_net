<?php
declare(strict_types=1);

/**
 * Asynchronous Job Queue — Adsbooster.net (Zernio Gateway Architecture)
 *
 * Zero synchronous external API calls in request/response loops: producers
 * (page controllers, REST handlers, crons) only INSERT into the queue and
 * return instantly; `cron/queue_worker.php` (and any test harness) runs
 * `processBatch()` out-of-band against the Zernio gateway with exponential
 * backoff retries.
 *
 * Persistence honesty rule (mirrors the gateway no-fabrication policy):
 * when a gateway call is answered by sandbox simulation (placeholder API
 * key, payload flagged `simulated: true`), the worker must NOT persist the
 * simulated external ids as real outcomes. Jobs then fail immediately with
 * an honest note and can be re-queued later with `retryFailed()` once a
 * live key is configured.
 */

require_once __DIR__ . '/ThirdPartyGateway.php';
// Money helpers — the naira → gateway-currency conversion uses the
// admin-tunable rate even when the full application bootstrap is absent.
require_once __DIR__ . '/money.php';
// Rate sheet — the committed-budget maths (daily × timeline days).
require_once __DIR__ . '/rate_sheet.php';
// Meta destination contract (lead_form / messaging / call validation).
require_once __DIR__ . '/ad_destination.php';

class AsyncQueue
{
    /** @var array<string> Supported job types */
    public const JOB_TYPES = [
        'organic_publish_post',   // organic scheduled/realtime post dispatch
        'organic_cancel_post',    // withdraw an already-dispatched scheduled post
        'zernio_launch_ad',      // paid campaign launch via Zernio
        'organic_promote_ad',    // confirmed launch → organic cross-post (handler existed; type was missing so push() silently refused it)
        'zernio_toggle_status',  // paid campaign pause/resume via Zernio
        'zernio_set_budget',     // paid campaign budget change via Zernio
        'zernio_delete_campaign', // paid campaign delete via Zernio (DELETE /v2/campaigns/{id})
        'zernio_update_campaign', // live campaign name/bidding/targeting patch via Zernio
        'zernio_wa_template',     // WhatsApp message template creation via Zernio channel API
        'zernio_send_conversion', // server-side conversion-event delivery via Zernio
        'zernio_google_business_post', // Google Business publishing via Zernio V2
        'zernio_review_reply',   // Google Business review reply via Zernio V2
        'zernio_poll_leads',     // lead-form submissions pull via Zernio V2
        'zernio_webhook_event',  // inbound Zernio webhook event application (state truth sync)
        'zernio_comment_private_reply', // comment-to-DM via POST /v2/comments/{id}/private-replies
        'zernio_inbox_reply',     // DM send via POST /v2/messages (inbox UI replies)
        'zernio_boost_post',      // boost an existing post via POST /v2/ad-accounts/{id}/boosts
        'zernio_create_creator_campaign', // POST /v2/creator-campaigns
        'zernio_creator_action',  // creator-campaign lifecycle/moderation actions
        'organic_edit_post',      // edit a published post's content via Zernio
        'zernio_webhook_subscription', // admin create/delete/test of inbound webhook subscription
        'tracking_routing_enable', // server-tracking ad-account routing setup
        'zernio_provision_profile', // dedicated Zernio profile provisioning (owner or per-client agency brand)
        'zernio_create_managed_onboarding', // open managed ad account (Ads by Zernio)
    ];

    /** Seconds between attempts (2^attempts * base, capped) */
    private const BACKOFF_BASE_SECONDS = 30;
    private const BACKOFF_MAX_SECONDS = 3600;

    /** A stuck 'processing' job older than this is reclaimed automatically. */
    private const STALE_PROCESSING_SECONDS = 900;

    /**
     * Enqueue a job for non-blocking asynchronous background execution.
     *
     * @param int         $userId      Owning user (kept even for system jobs).
     * @param string      $jobType     One of JOB_TYPES.
     * @param array       $payload     JSON-serialisable handler payload.
     * @param string|null $scheduledAt 'Y-m-d H:i:s' when the job becomes due.
     * @param string|null $subjectKey  Dedupe key, e.g. 'post:12' / 'campaign:9'.
     * @param bool        $dedupeActive When true, an already pending/processing
     *                                 job with the same subject+type suppresses
     *                                 the insert (no duplicate dispatches).
     * @return int The new queue row id, or 0 when the job was deduped/failed.
     */
    public static function push(
        int $userId,
        string $jobType,
        array $payload,
        ?string $scheduledAt = null,
        ?string $subjectKey = null,
        bool $dedupeActive = true
    ): int {
        if (!in_array($jobType, self::JOB_TYPES, true)) {
            error_log("AsyncQueue: refused unknown job type '{$jobType}'.");
            return 0;
        }
        $scheduledAt = ($scheduledAt && strtotime($scheduledAt) !== false)
            ? date('Y-m-d H:i:s', strtotime($scheduledAt))
            : date('Y-m-d H:i:s');

        try {
            if ($dedupeActive && $subjectKey !== null && self::hasActive($jobType, $subjectKey)) {
                $existing = db()->fetchOne(
                    "SELECT id FROM async_job_queue
                     WHERE job_type = ? AND subject_key = ? AND status IN ('pending','processing')
                     ORDER BY id ASC LIMIT 1",
                    [$jobType, $subjectKey]
                );
                return (int)($existing['id'] ?? 0);
            }

            return db()->insert('async_job_queue', [
                'user_id'        => $userId,
                'job_type'       => $jobType,
                'subject_key'    => $subjectKey,
                'payload'        => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'status'         => 'pending',
                'attempts'       => 0,
                'max_attempts'   => 5,
                'scheduled_at'   => $scheduledAt,
                'created_at'     => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            error_log('AsyncQueue::push failed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Whether a pending/processing job already exists for subject+type.
     */
    public static function hasActive(string $jobType, string $subjectKey): bool
    {
        try {
            return (bool)db()->fetchOne(
                "SELECT id FROM async_job_queue
                 WHERE job_type = ? AND subject_key = ? AND status IN ('pending','processing')
                 LIMIT 1",
                [$jobType, $subjectKey]
            );
        } catch (\Throwable $e) {
            error_log('AsyncQueue::hasActive failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Enqueue a job that SUPERSEDES an older pending job for the same
     * subject (e.g. a newer budget request).
     *
     * Plain push() silently returns the existing job id when a job for the
     * same subject is already pending — the new payload (and its idempotency
     * token) would never be applied, so the user's newest budget request
     * would be dropped without a word. This variant replaces the payload of
     * a still-pending job so the newest request wins, and reports when the
     * older job is already being processed.
     *
     * @return array{status:'created'|'updated'|'busy'|'failed', job_id:int}
     */
    public static function pushSuperseding(
        int $userId,
        string $jobType,
        array $payload,
        ?string $scheduledAt = null,
        ?string $subjectKey = null
    ): array {
        if (!in_array($jobType, self::JOB_TYPES, true)) {
            error_log("AsyncQueue: refused unknown job type '{$jobType}'.");
            return ['status' => 'failed', 'job_id' => 0];
        }
        if ($subjectKey === null) {
            return ['status' => 'failed', 'job_id' => 0];
        }

        $scheduledAt = ($scheduledAt && strtotime($scheduledAt) !== false)
            ? date('Y-m-d H:i:s', strtotime($scheduledAt))
            : date('Y-m-d H:i:s');
        $encodedPayload = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        try {
            db()->beginTransaction();
            try {
                $existing = db()->fetchOne(
                    "SELECT id, status FROM async_job_queue
                      WHERE job_type = ? AND subject_key = ? AND status IN ('pending','processing')
                      ORDER BY id ASC LIMIT 1 FOR UPDATE",
                    [$jobType, $subjectKey]
                );

                if ($existing !== null) {
                    if ((string)$existing['status'] === 'processing') {
                        // The older job is mid-flight — the caller must tell the
                        // user to retry instead of pretending the new request was
                        // accepted.
                        db()->commit();
                        return ['status' => 'busy', 'job_id' => (int)$existing['id']];
                    }
                    // The update is CONDITIONAL: if the worker claimed the job
                    // between the SELECT and the UPDATE, nothing was changed
                    // and the request must be reported as busy.
                    $affected = db()->query(
                        "UPDATE async_job_queue
                            SET payload = ?, scheduled_at = ?, attempts = 0
                          WHERE id = ? AND status = 'pending'",
                        [$encodedPayload, $scheduledAt, (int)$existing['id']]
                    )->rowCount();
                    if ($affected < 1) {
                        db()->commit();
                        return ['status' => 'busy', 'job_id' => (int)$existing['id']];
                    }
                    db()->commit();
                    return ['status' => 'updated', 'job_id' => (int)$existing['id']];
                }

                $jobId = (int)db()->insert('async_job_queue', [
                    'user_id'      => $userId,
                    'job_type'     => $jobType,
                    'subject_key'  => $subjectKey,
                    'payload'      => $encodedPayload,
                    'status'       => 'pending',
                    'attempts'     => 0,
                    'max_attempts' => 5,
                    'scheduled_at' => $scheduledAt,
                    'created_at'   => date('Y-m-d H:i:s'),
                ]);

                // A concurrent producer may have inserted the same key a
                // moment ago. Auto-increment order = request order, so the
                // HIGHEST id is the newest request and the only one that may
                // survive: older duplicates are superseded, and if our own row
                // is the older one we drop it and defer to the newer job.
                $siblings = db()->fetchAll(
                    "SELECT id FROM async_job_queue
                      WHERE job_type = ? AND subject_key = ? AND status = 'pending'
                      ORDER BY id ASC",
                    [$jobType, $subjectKey]
                );
                $newestId = $jobId;
                foreach ($siblings as $sibling) {
                    $siblingId = (int)$sibling['id'];
                    if ($siblingId > $newestId) {
                        $newestId = $siblingId;
                    }
                }

                if ($newestId === $jobId) {
                    // We are the newest request — every older pending duplicate
                    // is superseded and must not run.
                    foreach ($siblings as $sibling) {
                        $siblingId = (int)$sibling['id'];
                        if ($siblingId < $jobId) {
                            db()->delete('async_job_queue', 'id = ? AND status = ?', [$siblingId, 'pending']);
                        }
                    }
                    db()->commit();
                    return ['status' => 'created', 'job_id' => $jobId];
                }

                // Someone else's request is newer — ours is stale.
                db()->delete('async_job_queue', 'id = ? AND status = ?', [$jobId, 'pending']);
                db()->commit();
                return ['status' => 'updated', 'job_id' => $newestId];
            } catch (\Throwable $inner) {
                if (db()->inTransaction()) {
                    db()->rollBack();
                }
                throw $inner;
            }
        } catch (\Throwable $e) {
            error_log('AsyncQueue::pushSuperseding failed: ' . $e->getMessage());
            return ['status' => 'failed', 'job_id' => 0];
        }
    }

    /**
     * Spend-to-date for a campaign, converted to naira.
     *
     * The gateway reports spend in its own currency; the wallet is naira.
     * Returns null when no spend has been reported (never a fake zero).
     */
    public static function campaignSpendNgn(int $campaignId): ?float
    {
        if ($campaignId <= 0) {
            return null;
        }
        try {
            $row = db()->fetchOne(
                "SELECT SUM(spend) AS total FROM campaign_metrics_daily WHERE campaign_id = ?",
                [$campaignId]
            );
            if ($row === null || $row['total'] === null) {
                return null;
            }
            return round((float)$row['total'] * money_ngn_per_usd_rate(), 2);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Re-queue failed jobs (e.g. from sandbox-simulation holds) so a
     * configured live API key picks them up on the next worker pass.
     *
     * @return int Number of re-queued jobs.
     */
    public static function retryFailed(?string $jobType = null): int
    {
        try {
            // Organic companion records: re-open scheduled_posts rows that
            // failed in sandbox mode so the re-queued worker pass can retry
            // them (the row and the job share the 'post:{id}' subject key).
            try {
                db()->query(
                    "UPDATE scheduled_posts sp
                     JOIN async_job_queue q ON q.subject_key = CONCAT('post:', sp.id) AND q.job_type = 'organic_publish_post'
                     SET sp.status = 'scheduled', sp.updated_at = NOW()
                     WHERE q.status = 'failed' AND sp.status = 'failed'"
                    . ($jobType === 'organic_publish_post' || $jobType === null ? '' : ' AND FALSE'),
                    []
                );
            } catch (\Throwable $ignore) {}

            // Post publish jobs must go back to their OWNER's publish time, not
            // "now": a failed post the user rescheduled to tomorrow must not
            // publish today just because an operator re-queued the job.
            $requeued = 0;
            try {
                $requeued += db()->query(
                    "UPDATE async_job_queue q
                     JOIN scheduled_posts sp
                       ON q.subject_key = CONCAT('post:', sp.id)
                      AND q.job_type = 'organic_publish_post'
                     SET q.status = 'pending',
                         q.attempts = 0,
                         q.scheduled_at = sp.scheduled_time,
                         q.error_log = 'Re-queued for live-key retry at the post''s scheduled time'
                     WHERE q.status = 'failed'"
                )->rowCount();
            } catch (\Throwable $joinErr) {
                error_log('AsyncQueue::retryFailed publish-time join: ' . $joinErr->getMessage());
            }

            // Every other failed job type re-queues for "now".
            $requeued += db()->update(
                'async_job_queue',
                [
                    'status'       => 'pending',
                    'attempts'     => 0,
                    'scheduled_at' => date('Y-m-d H:i:s'),
                    'error_log'    => 'Re-queued for live-key retry',
                ],
                ($jobType !== null ? "job_type = ? AND " : "")
                . "status = 'failed'"
                . ($jobType === null ? " AND job_type <> 'organic_publish_post'" : ""),
                $jobType !== null ? [$jobType] : []
            );
            return $requeued;
        } catch (\Throwable $e) {
            error_log('AsyncQueue::retryFailed: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Move the due time of queued jobs for a subject — used when the owning
     * record is rescheduled by the user. Only 'pending' jobs are moved: a
     * 'processing' job is already executing, and 'failed' jobs are re-pushed
     * by the publish cron safety net once the row comes due again. Without
     * this, a rescheduled post still publishes at its ORIGINAL time because
     * the queue job kept the old due timestamp.
     *
     * @return int Number of jobs moved.
     */
    public static function rescheduleSubject(string $jobType, string $subjectKey, string $newScheduledAt): int
    {
        $ts = strtotime($newScheduledAt);
        if ($ts === false) {
            return 0;
        }
        // No try/catch here on purpose: callers wrap the owning row's update
        // AND this move in one transaction, so a failure here must propagate
        // and roll the row update back — otherwise the row says "tomorrow"
        // while the job still fires at the original hour.
        return db()->update(
            'async_job_queue',
            ['scheduled_at' => date('Y-m-d H:i:s', $ts)],
            "job_type = ? AND subject_key = ? AND status = 'pending'",
            [$jobType, $subjectKey]
        );
    }

    /**
     * Cancel queued/processing jobs for a subject (used when a local record
     * is deleted/cancelled before the worker executes it).
     *
     * @return int Number of jobs cancelled.
     */
    public static function cancelSubject(string $jobType, string $subjectKey): int
    {
        try {
            return db()->update(
                'async_job_queue',
                ['status' => 'cancelled', 'error_log' => 'Cancelled by user action', 'processed_at' => date('Y-m-d H:i:s')],
                "job_type = ? AND subject_key = ? AND status IN ('pending','processing')",
                [$jobType, $subjectKey]
            );
        } catch (\Throwable $e) {
            error_log('AsyncQueue::cancelSubject: ' . $e->getMessage());
            return 0;
        }
    }

    /**
     * Claim and process one batch of due jobs. Called repeatedly by the CLI
     * worker daemon, or directly by verification harnesses.
     *
     * Uses SELECT ... FOR UPDATE SKIP LOCKED so any number of parallel
     * workers can claim disjoint batches safely.
     *
     * @return array{claimed:int, completed:int, failed:int}
     */
    public static function processBatch(int $limit = 10, ?callable $logger = null): array
    {
        $log = static function (string $line) use ($logger): void {
            if ($logger !== null) {
                $logger($line);
            }
        };

        $stats = ['claimed' => 0, 'completed' => 0, 'failed' => 0];

        self::reclaimStaleProcessing($log);

        $pdo = DB::getConnection();
        $limit = max(1, min(50, $limit));

        try {
            $pdo->beginTransaction();
            $stmt = $pdo->prepare(
                "SELECT id, user_id, job_type, payload, attempts, max_attempts
                 FROM async_job_queue
                 WHERE status = 'pending' AND scheduled_at <= NOW()
                 ORDER BY id ASC LIMIT {$limit}
                 FOR UPDATE SKIP LOCKED"
            );
            $stmt->execute();
            $jobs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            if (!$jobs) {
                $pdo->commit();
                return $stats;
            }

            $ids = array_map(static fn($j) => (int)$j['id'], $jobs);
            $inClause = implode(',', $ids);
            $now = date('Y-m-d H:i:s');
            $pdo->exec("UPDATE async_job_queue SET status = 'processing', attempts = attempts + 1, last_attempt_at = '{$now}' WHERE id IN ({$inClause})");
            $pdo->commit();
            $stats['claimed'] = count($jobs);
        } catch (\Throwable $e) {
            try {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (\Throwable $ignore) {}
            error_log('AsyncQueue claim failed: ' . $e->getMessage());
            return $stats;
        }

        foreach ($jobs as $job) {
            $jobId = (int)$job['id'];
            $log("[Worker] Processing job #{$jobId} ({$job['job_type']}, attempt " . ((int)$job['attempts'] + 1) . '/' . (int)$job['max_attempts'] . ')');

            try {
                self::handle($job, $log);
                db()->update('async_job_queue', [
                    'status'       => 'completed',
                    'processed_at' => date('Y-m-d H:i:s'),
                ], 'id = ?', [$jobId]);
                $log("[Worker] Job #{$jobId} COMPLETED.");
                $stats['completed']++;
            } catch (AsyncJobDeferred $e) {
                // Not a failure: the owning record moved its schedule after
                // this job was queued. Sleep until the record's new slot with
                // no retry penalty and no failure notification.
                try {
                    db()->update('async_job_queue', [
                        'status'       => 'pending',
                        'error_log'    => mb_substr($e->getMessage(), 0, 900),
                        'scheduled_at' => $e->resumeAt,
                    ], 'id = ?', [$jobId]);
                    $log("[Worker] Job #{$jobId} deferred to {$e->resumeAt}: {$e->getMessage()}");
                } catch (\Throwable $deferErr) {
                    error_log('AsyncQueue defer update failed: ' . $deferErr->getMessage());
                    $stats['failed'] += self::failJob($job, $e, $log);
                }
            } catch (\Throwable $e) {
                $stats['failed'] += self::failJob($job, $e, $log);
            }
        }

        return $stats;
    }

    // ------------------------------------------------------------------
    //  Job handlers
    // ------------------------------------------------------------------

    private static function handle(array $job, callable $log): void
    {
        // Provider-job traceability (§6): reset the gateway's last-awaited
        // job marker, run the handler, then stamp zernio_job_id onto this
        // queue row when the handler awaited a Zernio 202 job.
        if (class_exists('ThirdPartyGateway')) {
            ThirdPartyGateway::$lastAwaitedJobId = null;
            ThirdPartyGateway::$lastRetryAfterSeconds = null;
        }
        self::handleInner($job, $log);
        if (class_exists('ThirdPartyGateway') && !empty(ThirdPartyGateway::$lastAwaitedJobId)) {
            try {
                db()->update('async_job_queue', [
                    'zernio_job_id' => ThirdPartyGateway::$lastAwaitedJobId,
                ], 'id = ?', [(int)$job['id']]);
            } catch (\Throwable $e) {
                $log('[Worker] zernio_job_id stamp failed for job #' . (int)$job['id'] . ': ' . $e->getMessage());
            }
        }
    }

    private static function handleInner(array $job, callable $log): void
    {
        $payload = json_decode((string)$job['payload'], true) ?: [];
        $payload['job_id'] = (int)$job['id'];
        // The queue row is authoritative; never let a payload override its owner.
        $payload['user_id'] = (int)($job['user_id'] ?? 0);

        switch ((string)$job['job_type']) {
            case 'organic_publish_post':
                self::handleOrganicPublishPost($payload, $log);
                return;
            case 'organic_cancel_post':
                self::handleOrganicCancelPost($payload, $log);
                return;
            case 'organic_promote_ad':
                self::handleOrganicPromoteAd($payload, $log);
                return;
            case 'zernio_launch_ad':
                self::handleZernioLaunchAd($payload, $log);
                return;
            case 'zernio_toggle_status':
                self::handleZernioToggleStatus($payload, $log);
                return;
            case 'zernio_set_budget':
                self::handleZernioSetBudget($payload, $log);
                return;
            case 'zernio_delete_campaign':
                self::handleZernioDeleteCampaign($payload, $log);
                return;
            case 'zernio_update_campaign':
                self::handleZernioUpdateCampaign($payload, $log);
                return;
            case 'zernio_wa_template':
                self::handleZernioWaTemplate($payload, $log);
                return;
            case 'zernio_send_conversion':
                self::handleZernioSendConversion($payload, $log);
                return;
            case 'zernio_google_business_post':
                self::handleZernioGoogleBusinessPost($payload, $log);
                return;
            case 'zernio_review_reply':
                self::handleZernioReviewReply($payload, $log);
                return;
            case 'zernio_poll_leads':
                self::handleZernioPollLeads($payload, $log);
                return;
            case 'zernio_webhook_event':
                self::handleZernioWebhookEvent($payload, $log);
                return;
            case 'zernio_comment_private_reply':
                self::handleZernioCommentPrivateReply($payload, $log);
                return;
            case 'zernio_inbox_reply':
                self::handleZernioInboxReply($payload, $log);
                return;
            case 'zernio_boost_post':
                self::handleZernioBoostPost($payload, $log);
                return;
            case 'zernio_create_creator_campaign':
                self::handleZernioCreateCreatorCampaign($payload, $log);
                return;
            case 'zernio_creator_action':
                self::handleZernioCreatorAction($payload, $log);
                return;
            case 'organic_edit_post':
                self::handleOrganicEditPost($payload, $log);
                return;
            case 'zernio_webhook_subscription':
                self::handleZernioWebhookSubscription($payload, $log);
                return;
            case 'tracking_routing_enable':
                self::handleTrackingRoutingEnable($payload, $log);
                return;
            case 'zernio_provision_profile':
                self::handleZernioProvisionProfile($payload, $log);
                return;
            case 'zernio_create_managed_onboarding':
                self::handleZernioCreateManagedOnboarding($payload, $log);
                return;
        }
        throw new \RuntimeException("Unknown job type '{$job['job_type']}'.");
    }

    /** Dispatch an organic post row via the Zernio publishing API. */
    private static function handleOrganicPublishPost(array $payload, callable $log): void
    {
        $postId = (int)($payload['post_id'] ?? $payload['internal_post_id'] ?? 0);
        if ($postId <= 0) {
            throw new \RuntimeException('organic_publish_post payload missing post_id.');
        }

        require_once __DIR__ . '/social_post_engine.php';

        // Idempotency: a row already published (with a real external id)
        // makes the job a no-op success rather than a scary retry.
        $row = db()->fetchOne("SELECT status, gateway_post_id FROM scheduled_posts WHERE id = ?", [$postId]);
        if ($row && $row['status'] === 'published' && !empty($row['gateway_post_id'])) {
            $log('[Worker] Post #' . $postId . ' already published (external id recorded) — nothing to do.');
            return;
        }

        $result = SocialPostEngine::publishScheduledRow($postId);

        if (empty($result['success'])) {
            throw new \RuntimeException((string)($result['error'] ?? 'Zernio publish failed.'));
        }

        // Guard against simulated payloads sneaking through as real outcomes.
        $data = $result['data'] ?? [];
        if (!empty($data['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio answered from the sandbox (placeholder API key) — publish held, nothing recorded as real.');
        }

        $log('[Worker] Post #' . $postId . ' dispatched via Zernio.');
    }

    /** Ask Zernio to withdraw a previously dispatched scheduled post. */
    private static function handleOrganicCancelPost(array $payload, callable $log): void
    {
        $gatewayPostId = (string)($payload['gateway_post_id'] ?? '');
        if ($gatewayPostId === '') {
            $log('[Worker] organic_cancel_post: no external id to withdraw; local cancel already applied.');
            return;
        }
        $res = ThirdPartyGateway::deleteOrganicPost($gatewayPostId);
        if (!empty($res['data']['simulated'])) {
            // A simulated delete invents nothing — the local row is already
            // cancelled, so the job completes honestly without recording it.
            $log('[Worker] organic_cancel_post: sandbox-simulated withdrawal (nothing recorded).');
            return;
        }
        if (empty($res['success'])) {
            throw new \RuntimeException((string)($res['error'] ?? 'Zernio cancel failed.'));
        }
        $log('[Worker] organic_cancel_post: withdrawn via Zernio.');
    }

    /**
     * Queue the organic cross-post job for a just-launched paid campaign
     * (organic_promote_ad). Idempotent: the hasActive() guard plus the
     * ad_promotion_queued_at spec marker prevent duplicate jobs when the
     * launch job retries or the worker restarts mid-flight.
     */
    private static function enqueueAdPromotion(int $campaignId, int $userId, callable $log): void
    {
        try {
            $campaign = db()->fetchOne("SELECT targeting_spec FROM ad_campaigns WHERE id = ?", [$campaignId]);
            if (!$campaign) {
                return;
            }
            $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
            if (!empty($spec['ad_promotion_queued_at']) || !empty($spec['ad_promotion_post_id'])) {
                return; // already queued (or already promoted)
            }

            $platforms = [];
            $specRaw = $spec;
            foreach ((array)($specRaw['platforms'] ?? []) as $p) {
                $platforms[] = (string)$p;
            }

            $jobId = AsyncQueue::push(
                $userId,
                'organic_promote_ad',
                ['internal_campaign_id' => $campaignId, 'platforms' => $platforms],
                null,
                'ad-promote:' . $campaignId
            );
            if ($jobId > 0) {
                $spec['ad_promotion_queued_at'] = date('c');
                db()->update('ad_campaigns', ['targeting_spec' => json_encode($spec)], 'id = ?', [$campaignId]);
                $log("[Worker] Organic ad promotion queued for campaign #{$campaignId} (job #{$jobId}).");
            }
        } catch (\Throwable $e) {
            // A promotion-queue failure must never fail the paid launch.
            error_log('Ad-promotion enqueue failed for campaign ' . $campaignId . ': ' . $e->getMessage());
        }
    }

    /**
     * Cross-post a LIVE paid campaign to the organic channels it runs on.
     *
     * Fired by handleZernioLaunchAd the moment Zernio CONFIRMS the launch:
     * the ad's creative (image/video) + copy are dispatched through the
     * user's own Zernio profile to every connected account of a
     * platform the campaign actually targets (meta → Facebook/Instagram,
     * tiktok → TikTok, snapchat → Snapchat, pinterest → Pinterest,
     * google → YouTube).
     *
     * Honesty rules (same as every gateway job): a SIMULATED answer is held
     * (nothing recorded, retryable via --retry-failed) and the local
     * promotion markers are persisted ONLY after a confirmed non-simulated
     * gateway answer. A promotion failure never un-launches the paid
     * campaign — the ad is live regardless; the job retries with backoff.
     */
    private static function handleOrganicPromoteAd(array $payload, callable $log): void
    {
        $campaignId = (int)($payload['internal_campaign_id'] ?? 0);
        if ($campaignId <= 0) {
            throw new \RuntimeException('organic_promote_ad payload missing internal_campaign_id.');
        }

        $campaign = db()->fetchOne("SELECT * FROM ad_campaigns WHERE id = ?", [$campaignId]);
        if (!$campaign) {
            $log('[Worker] Campaign #' . $campaignId . ' no longer exists — promotion dropped.');
            return;
        }

        $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
        if (!empty($spec['ad_promotion_post_id'])) {
            $log("[Worker] Campaign #{$campaignId} already promoted (post {$spec['ad_promotion_post_id']}) — no-op.");
            return;
        }

        // Organic channels matching where the ad actually runs.
        $map = [
            'meta'      => ['facebook', 'instagram'],
            'facebook'  => ['facebook'],
            'instagram' => ['instagram'],
            'tiktok'    => ['tiktok'],
            // No snapchat organic mapping: the organic engine rejects it as
            // a paid-only channel (SocialPostEngine::SUPPORTED_PLATFORMS).
            'pinterest' => ['pinterest'],
            'google'    => ['youtube'],
            'google_ads'=> ['youtube'],
            'youtube'   => ['youtube'],
        ];
        $wanted = [];
        foreach ((array)($payload['platforms'] ?? ($spec['platforms'] ?? [])) as $p) {
            foreach ($map[strtolower(trim((string)$p))] ?? [] as $organic) {
                $wanted[$organic] = true;
            }
        }
        if (!$wanted) {
            $log('[Worker] Campaign #' . $campaignId . ' has no organic-channel mapping — promotion skipped.');
            return;
        }

        // Keep only platforms the user ACTUALLY connected (Zernio resolves
        // each destination from GET /v2/accounts — unknown channels are
        // skipped instead of dispatched to a missing account).
        $userId = (int)($payload['user_id'] ?? ($campaign['user_id'] ?? 0));
        $connected = [];
        try {
            foreach (db()->fetchAll(
                "SELECT DISTINCT platform_name FROM connected_accounts
                 WHERE user_id = ? AND gateway_provider = 'zernio'
                   AND account_type = 'organic_profile' AND status = 'connected'",
                [$userId]
            ) as $r) {
                $connected[strtolower((string)($r['platform_name'] ?? ''))] = true;
            }
        } catch (\Throwable $e) {
            $connected = [];
        }
        $types = array_values(array_filter(array_keys($wanted), fn($t) => isset($connected[$t])));
        if (!$types) {
            $log('[Worker] Campaign #' . $campaignId . ': user has no connected organic accounts on the targeted channels — promotion skipped (not failed).');
            try {
                $spec['ad_promotion_skipped'] = 'no connected organic accounts on targeted channels';
                db()->update('ad_campaigns', ['targeting_spec' => json_encode($spec)], 'id = ?', [$campaignId]);
            } catch (\Throwable $e) {}
            return;
        }

        $creative = (string)($campaign['creative_media_url'] ?? '');
        $creativeUrl = ($creative !== '' && !str_starts_with($creative, 'http'))
            ? (BASE_URL . '/' . ltrim($creative, '/'))
            : $creative;

        $caption = trim((string)($campaign['headline'] ?? ''));
        if ((string)($campaign['primary_text'] ?? '') !== '') {
            $caption = trim($caption . "\n\n" . (string)$campaign['primary_text']);
        }
        if ((string)($campaign['destination_url'] ?? '') !== '') {
            $caption = trim($caption . "\n" . (string)$campaign['destination_url']);
        }
        if ($caption === '') {
            $caption = 'New campaign is live: ' . (string)($campaign['campaign_name'] ?? 'Adsbooster');
        }

        $res = ThirdPartyGateway::createOrganicPost([
            'user_id'      => $userId,
            'platforms'    => $types,
            'caption'      => $caption,
            'media_urls'   => $creativeUrl !== '' ? [$creativeUrl] : [],
            'scheduled_at' => null,
        ]);

        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio sandbox ad promotion — nothing recorded, retryable.');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Zernio refused the ad promotion: ' . mb_substr((string)($res['error'] ?? 'unknown'), 0, 300));
        }

        $postId = (string)($res['data']['post_id'] ?? ($res['data']['id'] ?? ''));
        $spec['ad_promoted_at']       = date('c');
        $spec['ad_promotion_post_id'] = $postId;
        $spec['ad_promotion_channels'] = $types;
        db()->update('ad_campaigns', ['targeting_spec' => json_encode($spec)], 'id = ?', [$campaignId]);

        try {
            require_once __DIR__ . '/notifier.php';
            Notifier::user($userId, 'ad_published', [
                'campaign_name' => (string)($campaign['campaign_name'] ?? 'Campaign'),
                'campaign_id'   => $postId !== '' ? $postId : (string)$campaignId,
                'platforms'     => implode(', ', array_map('ucfirst', $types)),
                'budget'        => number_format((float)($campaign['budget_amount'] ?? 0), 2),
                'link'          => (defined('BASE_URL') ? BASE_URL : '') . '/post-creator',
                'time'          => date('c'),
            ]);
        } catch (\Throwable $mailErr) {
            error_log('Ad-promotion email failed: ' . $mailErr->getMessage());
        }

        $log('[Worker] Campaign #' . $campaignId . ' promoted organically on ' . implode(', ', $types) . ' (post ' . ($postId ?: 'n/a') . ').');
    }

    /** Launch a paid campaign via Zernio from the local ad_campaigns row. */
    private static function handleZernioLaunchAd(array $payload, callable $log): void
    {
        $campaignId = (int)($payload['internal_campaign_id'] ?? 0);
        if ($campaignId <= 0) {
            throw new \RuntimeException('zernio_launch_ad payload missing internal_campaign_id.');
        }

        $campaign = db()->fetchOne("SELECT * FROM ad_campaigns WHERE id = ?", [$campaignId]);
        if (!$campaign) {
            throw new \RuntimeException("Campaign #{$campaignId} no longer exists.");
        }
        if ((int)($payload['user_id'] ?? 0) <= 0
            || (int)$payload['user_id'] !== (int)$campaign['user_id']) {
            throw new \RuntimeException("Campaign #{$campaignId} does not belong to this queue job's user.");
        }

        // Idempotency: already launched and mapped (real, non-simulated id)
        // → resolve as a no-op so worker retries never double-launch.
        if (!empty($campaign['zernio_campaign_id']) && !empty($campaign['status'])
            && $campaign['status'] === 'active'
            && strpos((string)$campaign['zernio_campaign_id'], 'simulated') === false) {
            $log("[Worker] Campaign #{$campaignId} already launched on Zernio (id {$campaign['zernio_campaign_id']}) — nothing to do.");
            // Crash-recovery: the launch succeeded in a previous run but the
            // process died before the organic promotion could be queued.
            self::enqueueAdPromotion($campaignId, (int)$campaign['user_id'], $log);
            return;
        }

        $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];

        // A permanently-rejected launch has already been refunded — the
        // campaign is done; the user re-creates it (and pays again) if they
        // want it. Never relaunch a refunded campaign for free.
        if (!empty($spec['credits_refunded_at'])) {
            $log("[Worker] Campaign #{$campaignId} was refunded after rejection — relaunch skipped (re-create the campaign to launch again).");
            return;
        }
        $adAccountId = (string)($payload['ad_account_id'] ?: ($spec['zernio_ad_account_id'] ?? ''));
        $platforms = (array)($payload['platforms'] ?: ($spec['platforms'] ?? ['meta']));
        $connectedAccount = db()->fetchOne(
            "SELECT id FROM connected_accounts
              WHERE user_id = ? AND gateway_provider = 'zernio'
                AND account_type = 'ad_account' AND status = 'connected'
                AND external_account_id = ? LIMIT 1",
            [(int)$campaign['user_id'], $adAccountId]
        );
        $accountError = ($adAccountId === '' || !$connectedAccount)
            ? "Campaign #{$campaignId} has no verified owner-scoped Zernio ad account; dispatch was refused."
            : '';

        // The platform currency is NGN; the ad gateway bills in its own
        // currency — convert at THIS boundary only (admin-tunable rate).
        $budgetNgn = (float)($campaign['budget_amount'] ?? 0);
        $budgetType = RateSheet::normalizeBudgetType((string)($campaign['budget_type'] ?? 'daily'));
        $budgetGateway = round($budgetNgn / money_ngn_per_usd_rate(), 2);

        // The network's own minimum is enforced here: a tiny naira budget
        // must NOT be rounded up to $10/day behind the user's back.
        if ($budgetGateway <= 0) {
            throw new \RuntimeException('The campaign budget converts to zero in the ad network currency — launch refused (nothing was spent).');
        }
        if ($budgetType === 'daily' && $budgetGateway < 1.0) {
            throw new \RuntimeException('The daily budget converts to $' . number_format($budgetGateway, 2)
                . ' in the ad network currency — below the network minimum of $1. Launch refused (nothing was spent).');
        }

        $res = null;

        // Instant lead form: create the form on Meta FIRST (once) and
        // persist only the CONFIRMED id; the launch below carries it as
        // leadGenFormId. A sandbox answer is used for this attempt only
        // and never persisted as real data.
        if ($accountError === ''
            && AdDestination::normalize((string)($spec['destination_type'] ?? '')) === 'lead_form'
            && trim((string)($spec['lead_form_id'] ?? '')) === ''
            && is_array($spec['lead_form'] ?? null)) {
            $formRes = ThirdPartyGateway::createLeadForm(
                $adAccountId,
                $spec['lead_form'],
                'adsbooster_leadform_' . $campaignId,
                // The form must match the ad account's network: Meta forms
                // on meta/whatsapp campaigns, LinkedIn forms on LinkedIn.
                in_array('linkedin', $platforms, true) ? 'linkedin' : 'meta'
            );
            $createdId     = trim((string)($formRes['data']['lead_form_id'] ?? ''));
            $formSimulated = !empty($formRes['data']['simulated']);
            if ($createdId !== '' && !$formSimulated) {
                // Locked read-modify-write (same lock order as the refund
                // path) so a concurrent edit can never clobber the id.
                db()->query("BEGIN");
                db()->fetchOne("SELECT id FROM ad_campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                $locked = db()->fetchOne("SELECT targeting_spec FROM ad_campaigns WHERE id = ? FOR UPDATE", [$campaignId]);
                $lockedSpec = $locked ? (json_decode((string)($locked['targeting_spec'] ?? '{}'), true) ?: []) : [];
                if (!empty($lockedSpec['credits_refunded_at'])) {
                    db()->query("COMMIT");
                    $log("[Worker] Campaign #{$campaignId} was refunded — lead form creation and launch skipped.");
                    return;
                }
                $lockedSpec['lead_form_id'] = $createdId;
                db()->update('ad_campaigns', [
                    'targeting_spec' => json_encode($lockedSpec),
                ], 'id = ?', [$campaignId]);
                db()->query("COMMIT");
                $spec = $lockedSpec;
                $log("[Worker] Campaign #{$campaignId} lead form created on Meta ({$createdId}).");
            } elseif ($createdId !== '') {
                // Sandbox form id — in-memory for this attempt only.
                $spec['lead_form_id'] = $createdId;
            } elseif (empty($formRes['success'])) {
                $formError = 'Lead form creation failed: ' . mb_substr(
                    (string)($formRes['data']['error'] ?? json_encode($formRes['data'] ?? [])),
                    0,
                    400
                );
                $res = [
                    'success'     => false,
                    'status_code' => (int)($formRes['status_code'] ?? 502),
                    'error'       => $formError,
                    'data'        => ['error' => $formError, 'simulated' => !empty($formRes['data']['simulated'])],
                ];
            }
            // Simulated success without an id: fall through — the launch
            // below is simulated too and stays held like any sandbox answer.
        }

        if ($res === null) {
            $res = $accountError !== ''
                ? ['success' => false, 'status_code' => 400, 'data' => ['error' => $accountError]]
                : ThirdPartyGateway::launchPaidCampaign([
                'user_id'           => (int)$campaign['user_id'],
                'internal_campaign_id' => $campaignId,
                'ad_account_id'      => $adAccountId,
                'platforms'          => $platforms,
                'title'              => (string)($campaign['campaign_name'] ?? 'Adsbooster Campaign'),
                'objective'          => (string)($campaign['objective'] ?? 'conversions'),
                'budget_amount'      => $budgetGateway,
                // The budget STRUCTURE must reach the gateway: a lifetime budget
                // sent as 'daily' would turn a ₦30,000 lifetime commitment into
                // a $19.35 *daily* budget.
                'budget_type'        => $budgetType,
                'call_to_action'     => (string)($spec['call_to_action'] ?? 'LEARN_MORE'),
                'bid_strategy'       => (string)($spec['bid_strategy'] ?? ''),
                'bid_amount'         => (float)($spec['bid_amount'] ?? 0),
                'roas_average_floor' => (float)($spec['roas_average_floor'] ?? 0),
                'start_date'         => (string)($spec['start_date'] ?? ''),
                'end_date'           => (string)($spec['end_date'] ?? ''),
                'placements'         => is_array($spec['placements'] ?? null) ? $spec['placements'] : [],
                'headline'           => (string)($campaign['headline'] ?? ''),
                'primary_text'       => (string)($campaign['primary_text'] ?? ''),
                // UTM parameters are applied at dispatch only — the stored
                // destination_url stays exactly what the advertiser typed.
                'destination_url'    => AdDestination::applyUtm(
                    (string)($campaign['destination_url'] ?? ''),
                    is_array($spec['utm'] ?? null) ? $spec['utm'] : []
                ),
                'creative_media_url' => (string)($campaign['creative_media_url'] ?? ''),
                'targeting'          => $spec,
            ]);
        }

        $zid = (string)($res['data']['campaign_id'] ?? ($res['data']['id'] ?? ''));

        // Email-first: report a launch failure to the user exactly once per
        // campaign (the queue retries with backoff, so a plain throw would
        // mail the user on every attempt).
        $failReason = null;
        if (!empty($res['data']['simulated'])) {
            $failReason = 'The ad gateway answered from its sandbox (placeholder API key), so the launch was held and no campaign was created.';
        } elseif (empty($res['success']) || $zid === '') {
            $failReason = 'The ad network rejected the launch: ' . mb_substr((string)($res['error'] ?? json_encode($res['data'] ?? [])), 0, 400);

            // Permanent rejection → refund the launch fee exactly once.
            // (A sandbox hold is NOT a rejection: the campaign stays
            // retryable there, so the wallet must wait for a live key.)
            if (empty($spec['credits_refunded_at'])) {
                try {
                    // Lock order is always WALLET → CAMPAIGN (the same order
                    // the launcher, the API and the edit page use), so a
                    // concurrent edit can never deadlock this refund.
                    db()->query("BEGIN");
                    $campaignUserId = (int)($campaign['user_id'] ?? 0);
                    db()->fetchOne("SELECT id FROM users WHERE id = ? FOR UPDATE", [$campaignUserId]);
                    $locked = db()->fetchOne(
                        "SELECT id, budget_amount, budget_type, targeting_spec
                           FROM ad_campaigns WHERE id = ? FOR UPDATE",
                        [$campaignId]
                    );
                    $lockedSpec = $locked ? (json_decode((string)($locked['targeting_spec'] ?? '{}'), true) ?: []) : [];
                    if (!empty($lockedSpec['credits_refunded_at'])) {
                        db()->query("COMMIT");
                        $failReason .= ' The launch fee was already refunded.';
                        $spec = $lockedSpec;
                    } else {
                        // The fee is read from the LOCKED row: a pending budget
                        // edit may have changed the real debit since the
                        // campaign was read at the top of this handler, and a
                        // stale amount would refund the wrong sum.
                        $fee = (float)($lockedSpec['launch_fee_ngn'] ?? RateSheet::committedCampaignCost(
                            (float)($locked['budget_amount'] ?? 0),
                            (string)($locked['budget_type'] ?? 'daily'),
                            (int)($lockedSpec['campaign_days'] ?? 30)
                        ));
                        if ($fee > 0) {
                            db()->query(
                                "UPDATE users SET ad_credits = ad_credits + ? WHERE id = ?",
                                [$fee, $campaignUserId]
                            );
                        }
                        $lockedSpec['credits_refunded_at']   = date('c');
                        $lockedSpec['credits_refunded_ngn'] = $fee;
                        db()->update('ad_campaigns', [
                            'status'         => 'failed',
                            'targeting_spec' => json_encode($lockedSpec),
                        ], 'id = ?', [$campaignId]);
                        db()->query("COMMIT");
                        // Keep the in-memory copy in step with the row: the
                        // notification write below must NOT overwrite the
                        // refund marker with a stale snapshot (that would let
                        // a retry refund the wallet twice).
                        $spec = $lockedSpec;
                        if ($fee > 0) {
                            $failReason .= " ₦" . number_format($fee, 2) . " in ad credits has been refunded.";
                            $log("[Worker] Campaign #{$campaignId} launch rejected — ₦{$fee} ad credits refunded.");
                        }
                    }
                } catch (\Throwable $refundErr) {
                    try {
                        db()->query("ROLLBACK");
                    } catch (\Throwable $ignoreRollback) {
                        // No open transaction — nothing to undo.
                    }
                    error_log('Ad-credit refund failed for campaign ' . $campaignId . ': ' . $refundErr->getMessage());
                }
            }
        }

        if ($failReason !== null) {
            try {
                if (empty($spec['failure_notified_at'])) {
                    require_once __DIR__ . '/notifier.php';
                    Notifier::user((int)$campaign['user_id'], 'ad_failed', [
                        'campaign_name' => (string)($campaign['campaign_name'] ?? 'Campaign'),
                        'reason'        => $failReason,
                        'link'          => (defined('BASE_URL') ? BASE_URL : '') . '/create-ad',
                        'time'          => date('c'),
                    ]);
                    // Merge the marker into the CURRENT row, never into a
                    // stale snapshot: overwriting the spec blindly would
                    // erase the refund marker (and any budget edit that
                    // landed in the meantime).
                    $current = db()->fetchOne(
                        "SELECT targeting_spec FROM ad_campaigns WHERE id = ?",
                        [$campaignId]
                    );
                    $currentSpec = $current
                        ? (json_decode((string)($current['targeting_spec'] ?? '{}'), true) ?: [])
                        : $spec;
                    if (empty($currentSpec['failure_notified_at'])) {
                        $currentSpec['failure_notified_at'] = date('c');
                        db()->update('ad_campaigns', ['targeting_spec' => json_encode($currentSpec)], 'id = ?', [$campaignId]);
                    }
                    $spec = $currentSpec;
                }
            } catch (\Throwable $mailErr) {
                error_log('Ad-failed email failed: ' . $mailErr->getMessage());
            }

            if (!empty($res['data']['simulated'])) {
                // Honest hold: the campaign stays 'pending' (nothing invented);
                // retryFailed() re-queues once a live Zernio key is configured.
                throw new \RuntimeException('SIMULATED: Zernio answered from the sandbox (placeholder API key) — launch held, campaign remains pending.');
            }

            throw new \RuntimeException('Zernio launch failed: ' . json_encode($res['data'] ?? ($res['error'] ?? 'unknown')));
        }

        $spec['gateway']             = 'zernio';
        $spec['zernio_campaign_id']  = $zid;
        $spec['zernio_ad_account_id']= $adAccountId;
        $spec['zernio_status_code']  = (int)($res['status_code'] ?? 200);
        $spec['queued_job_id']       = (int)$payload['job_id'];
        $spec['launched_at']         = date('c');

        db()->update('ad_campaigns', [
            'status'               => 'active',
            'zernio_campaign_id'   => $zid,
            'zernio_ad_account_id' => $adAccountId,
            'targeting_spec'       => json_encode($spec),
            'updated_at'           => date('Y-m-d H:i:s'),
        ], 'id = ?', [$campaignId]);

        // The ad is LIVE on Zernio → cross-post it organically to the
        // user's connected social accounts on the channels it targets
        // (Zernio organic profiles). Out-of-band via its own job so a
        // promotion failure never touches the paid launch.
        self::enqueueAdPromotion($campaignId, (int)$campaign['user_id'], $log);

        // Email-first: the campaign is genuinely live — tell the user.
        try {
            require_once __DIR__ . '/notifier.php';
            Notifier::user((int)$campaign['user_id'], 'ad_published', [
                'campaign_name' => (string)($campaign['campaign_name'] ?? 'Campaign'),
                'campaign_id'   => $zid,
                'platforms'     => implode(', ', array_map('ucfirst', array_map('strval', $platforms))),
                'budget'        => number_format((float)($campaign['budget_amount'] ?? 0), 2),
                'link'          => (defined('BASE_URL') ? BASE_URL : '') . '/create-ad',
                'time'          => date('c'),
            ]);
        } catch (\Throwable $mailErr) {
            error_log('Ad-published email failed: ' . $mailErr->getMessage());
        }

        $log("[Worker] Campaign #{$campaignId} launched on Zernio (ID: {$zid}).");
    }    /** Pause/resume a mapped campaign via Zernio; persist only on confirmation. */
    private static function handleZernioToggleStatus(array $payload, callable $log): void
    {
        $campaignId = (int)($payload['internal_campaign_id'] ?? 0);
        $targetStatus = strtolower((string)($payload['target_status'] ?? ''));
        if ($campaignId <= 0 || !in_array($targetStatus, ['active', 'paused'], true)) {
            throw new \RuntimeException('zernio_toggle_status requires internal_campaign_id + target_status (active|paused).');
        }

        $campaign = db()->fetchOne(
            "SELECT id, status, zernio_campaign_id, targeting_spec FROM ad_campaigns WHERE id = ?",
            [$campaignId]
        );
        if (!$campaign) {
            throw new \RuntimeException("Campaign #{$campaignId} no longer exists.");
        }
        if (empty($campaign['zernio_campaign_id'])) {
            // Not mapped yet (e.g. launch still queued) — nothing to confirm;
            // fall back to launching first by failing this attempt.
            throw new \RuntimeException("Campaign #{$campaignId} has no zernio_campaign_id mapping yet.");
        }

        // Idempotency: if the currently confirmed status already equals the
        // target (e.g. the toggle was applied by another job), the gateway
        // call is unnecessary — record success without touching anything.
        if (($campaign['status'] ?? '') === $targetStatus) {
            $log("[Worker] Campaign #{$campaignId} is already {$targetStatus} — toggle job resolved as no-op.");
            return;
        }

        // The Zernio status write needs the posting platform (required body
        // field on PUT /v1/ads/campaigns/{id}/status); derive it from the
        // campaign's stored launch spec.
        $toggleSpec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
        $togglePlatform = (string)($payload['platform'] ?? '');
        if ($togglePlatform === '' && !empty($toggleSpec['platforms']) && is_array($toggleSpec['platforms'])) {
            $togglePlatform = (string)($toggleSpec['platforms'][0] ?? '');
        }

        $res = ThirdPartyGateway::setAdCampaignStatus((string)$campaign['zernio_campaign_id'], $targetStatus, $togglePlatform);

        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio sandbox status toggle — local status left unchanged (source of truth preserved).');
        }

        if (empty($res['success'])) {
            throw new \RuntimeException('Zernio refused the ' . $targetStatus . ' toggle; status unchanged.');
        }

        db()->update('ad_campaigns', [
            'status'     => $targetStatus,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$campaignId]);
        if (function_exists('audit_write')) {
            $row = db()->fetchOne("SELECT user_id FROM ad_campaigns WHERE id = ?", [$campaignId]);
            audit_write('user', (int)($row['user_id'] ?? $payload['user_id'] ?? 0) ?: null, (int)($row['user_id'] ?? 0) ?: null,
                'campaign_status_' . $targetStatus, 'ad_campaign', $campaignId,
                ['reason' => "Status set to {$targetStatus} on Zernio (gateway-confirmed)."]);
        }

        $log("[Worker] Campaign #{$campaignId} {$targetStatus} confirmed by Zernio.");
    }

    /** Delete a mapped campaign via Zernio (DELETE /v2/campaigns/{id});
     *  local status flips to 'deleted' only on gateway confirmation.
     *  An unmapped campaign (never launched) has nothing external to
     *  delete: any queued launch is cancelled and the row is retired
     *  locally. No wallet refund — committed budget already spent or
     *  committed is not silently returned by a delete. */
    private static function handleZernioDeleteCampaign(array $payload, callable $log): void
    {
        $campaignId = (int)($payload['internal_campaign_id'] ?? 0);
        if ($campaignId <= 0) {
            throw new \RuntimeException('zernio_delete_campaign requires internal_campaign_id.');
        }

        $campaign = db()->fetchOne(
            "SELECT id, user_id, status, zernio_campaign_id FROM ad_campaigns WHERE id = ?",
            [$campaignId]
        );
        if (!$campaign) {
            throw new \RuntimeException("Campaign #{$campaignId} no longer exists.");
        }
        if ((int)($payload['user_id'] ?? 0) <= 0
            || (int)($payload['user_id'] ?? 0) !== (int)$campaign['user_id']) {
            throw new \RuntimeException("Campaign #{$campaignId} does not belong to this queue job's user.");
        }
        if (($campaign['status'] ?? '') === 'deleted') {
            $log("[Worker] Campaign #{$campaignId} already deleted — delete job resolved as no-op.");
            return;
        }

        if (empty($campaign['zernio_campaign_id'])) {
            self::cancelSubject('zernio_launch_ad', 'campaign:' . $campaignId);
            db()->update('ad_campaigns', [
                'status'     => 'deleted',
                'updated_at' => date('Y-m-d H:i:s'),
            ], 'id = ?', [$campaignId]);
            $log("[Worker] Campaign #{$campaignId} was never launched — retired locally, queued launch cancelled.");
            return;
        }

        $res = ThirdPartyGateway::deleteAdCampaign((string)$campaign['zernio_campaign_id']);

        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio sandbox delete — local status left unchanged (source of truth preserved).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Zernio refused the delete; campaign left unchanged.');
        }

        db()->update('ad_campaigns', [
            'status'     => 'deleted',
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$campaignId]);
        if (function_exists('audit_write')) {
            audit_write('user', (int)$campaign['user_id'] ?: null, (int)$campaign['user_id'] ?: null,
                'campaign_deleted', 'ad_campaign', $campaignId,
                ['reason' => 'Campaign deleted on Zernio (gateway-confirmed).']);
        }

        $log("[Worker] Campaign #{$campaignId} deleted on Zernio (confirmed).");
    }

    /** Patch a LIVE campaign's name/bidding/targeting on Zernio; the local
     *  row is updated only on gateway confirmation. An unmapped campaign
     *  has nothing external to patch — the local edit applies directly
     *  (no external claim is made). Creative/copy edits are NOT part of
     *  this job: the campaigns PATCH surface has no headline/body fields,
     *  so copy changes stay local-only by design (see edit-campaign.php). */
    private static function handleZernioUpdateCampaign(array $payload, callable $log): void
    {
        $campaignId = (int)($payload['internal_campaign_id'] ?? 0);
        if ($campaignId <= 0) {
            throw new \RuntimeException('zernio_update_campaign requires internal_campaign_id.');
        }
        $campaign = db()->fetchOne("SELECT * FROM ad_campaigns WHERE id = ?", [$campaignId]);
        if (!$campaign) {
            throw new \RuntimeException("Campaign #{$campaignId} no longer exists.");
        }
        if ((int)($payload['user_id'] ?? 0) <= 0
            || (int)($payload['user_id'] ?? 0) !== (int)$campaign['user_id']) {
            throw new \RuntimeException("Campaign #{$campaignId} does not belong to this queue job's user.");
        }
        if (($campaign['status'] ?? '') === 'deleted') {
            throw new \RuntimeException("Campaign #{$campaignId} is deleted and cannot be updated.");
        }

        $fields = is_array($payload['fields'] ?? null) ? $payload['fields'] : [];
        $targeting = is_array($payload['targeting'] ?? null) ? $payload['targeting'] : [];

        $applyLocal = static function () use ($campaignId, $fields): void {
            $spec = db()->fetchOne("SELECT targeting_spec FROM ad_campaigns WHERE id = ?", [$campaignId]);
            $specArr = $spec ? (json_decode((string)($spec['targeting_spec'] ?? '{}'), true) ?: []) : [];
            $update = ['updated_at' => date('Y-m-d H:i:s')];
            if (trim((string)($fields['name'] ?? '')) !== '') {
                $update['campaign_name'] = mb_substr(trim((string)$fields['name']), 0, 190);
            }
            if ((float)($fields['bid_amount'] ?? 0) > 0) {
                $update['bid_amount'] = (float)$fields['bid_amount'];
                $specArr['bid_amount'] = (float)$fields['bid_amount'];
            }
            $strategy = strtoupper(trim((string)($fields['bid_strategy'] ?? '')));
            if (in_array($strategy, ThirdPartyGateway::BID_STRATEGIES, true)) {
                $specArr['bid_strategy'] = $strategy;
            }
            if ((float)($fields['roas_average_floor'] ?? 0) > 0) {
                $specArr['roas_average_floor'] = (float)$fields['roas_average_floor'];
            }
            $update['targeting_spec'] = json_encode($specArr);
            db()->update('ad_campaigns', $update, 'id = ?', [$campaignId]);
        };

        if (empty($campaign['zernio_campaign_id'])) {
            $applyLocal();
            $log("[Worker] Campaign #{$campaignId} is not mapped on Zernio yet — edit applied locally only.");
            return;
        }

        if ($fields !== []) {
            $res = ThirdPartyGateway::updateCampaign((string)$campaign['zernio_campaign_id'], $fields);
            if (!empty($res['data']['simulated'])) {
                throw new \RuntimeException('SIMULATED: Zernio sandbox campaign patch — local edit left unapplied (source of truth preserved).');
            }
            if (empty($res['success'])) {
                throw new \RuntimeException('Zernio refused the campaign patch; local edit left unapplied.');
            }
        }
        if ($targeting !== []) {
            $tres = ThirdPartyGateway::patchCampaignTargeting((string)$campaign['zernio_campaign_id'], $targeting);
            if (!empty($tres['data']['simulated'])) {
                throw new \RuntimeException('SIMULATED: Zernio sandbox targeting patch — local edit left unapplied (source of truth preserved).');
            }
            if (empty($tres['success'])) {
                // A 420/400 here (nothing structured to send) must not hold
                // the whole edit hostage when the main patch already landed.
                if ((int)($tres['status_code'] ?? 0) === 400) {
                    $log("[Worker] Campaign #{$campaignId} targeting patch skipped (no structured fields): " . (string)($tres['error'] ?? ''));
                } else {
                    throw new \RuntimeException('Zernio refused the targeting patch; local edit left unapplied.');
                }
            }
        }

        $applyLocal();
        if (function_exists('audit_write')) {
            audit_write('user', (int)$campaign['user_id'] ?: null, (int)$campaign['user_id'] ?: null,
                'campaign_updated', 'ad_campaign', $campaignId,
                ['reason' => 'Name/bidding/targeting patched on Zernio (gateway-confirmed).', 'fields' => array_keys($fields), 'targeting' => array_keys($targeting)]);
        }
        $log("[Worker] Campaign #{$campaignId} patched on Zernio (confirmed) and synced locally.");
    }

    /** Create a WhatsApp template on the owner's channel (worker-only). */
    private static function handleZernioWaTemplate(array $payload, callable $log): void
    {
        $accountId = trim((string)($payload['account_id'] ?? ''));
        $spec = is_array($payload['spec'] ?? null) ? $payload['spec'] : [];
        if ($accountId === '') {
            throw new \RuntimeException('zernio_wa_template requires a WhatsApp channel account id.');
        }
        $ownerId = (int)($payload['user_id'] ?? 0);
        $owned = $ownerId > 0 ? db()->fetchOne(
            "SELECT id FROM connected_accounts
              WHERE user_id = ? AND gateway_provider = 'zernio' AND status = 'connected'
                AND external_account_id = ? LIMIT 1",
            [$ownerId, $accountId]
        ) : null;
        if (!$owned) {
            throw new \RuntimeException('WhatsApp channel account does not belong to this queue job\'s user.');
        }
        $res = ThirdPartyGateway::createWhatsAppTemplate($accountId, $spec);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio sandbox WhatsApp template create — nothing was created on WhatsApp.');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Zernio refused the WhatsApp template creation: ' . mb_substr((string)($res['error'] ?? 'unknown error'), 0, 300));
        }
        $log('[Worker] WhatsApp template "' . (string)($spec['name'] ?? '') . '" created on channel ' . $accountId . '.');
    }

    /** Apply a new budget to a LIVE Zernio campaign (worker-only).
     *  The platform stores budgets in ₦; the gateway amount is converted
     *  here at the dispatch boundary. */
    private static function handleZernioSetBudget(array $payload, callable $log): void
    {
        $campaignId = (int)($payload['internal_campaign_id'] ?? 0);
        $zernioId   = (string)($payload['zernio_campaign_id'] ?? '');
        $newBudgetNgn = (float)($payload['new_budget_ngn'] ?? 0);
        $requestedType = strtolower(trim((string)($payload['new_budget_type'] ?? 'daily')));
        $newBudgetType = in_array($requestedType, ['daily', 'lifetime'], true) ? $requestedType : 'daily';
        // Idempotency token for the wallet adjustment — a worker retry must
        // never charge (or credit) the same budget change twice.
        $changeToken = (string)($payload['change_token'] ?? '');

        if ($campaignId <= 0 || $zernioId === '' || $newBudgetNgn <= 0) {
            throw new \RuntimeException('zernio_set_budget payload missing campaign id, Zernio id or budget.');
        }

        $campaign = db()->fetchOne("SELECT * FROM ad_campaigns WHERE id = ?", [$campaignId]);
        if (!$campaign) {
            throw new \RuntimeException("Campaign #{$campaignId} no longer exists.");
        }

        $spec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
        $campaignDays = max(1, min(365, (int)($payload['campaign_days'] ?? ($spec['campaign_days'] ?? 30))));

        // The wallet is the spend ceiling. The delta is computed from the
        // REMAINING commitment, not the original timeline: the elapsed days
        // were already paced (and paid for) at the old daily amount.
        //
        // Spend-to-date matters whenever EITHER side of the change is a
        // lifetime budget (a lifetime → daily conversion must be priced on
        // the unspent remainder, not on the original lifetime amount). It is
        // loaded for every live campaign so the worker computes exactly the
        // same delta as the API and the edit page.
        $spentNgn = !empty($campaign['zernio_campaign_id'])
            ? self::campaignSpendNgn($campaignId)
            : null;
        $change = RateSheet::budgetChangeDelta(
            $campaign,
            $spec,
            $newBudgetNgn,
            $newBudgetType,
            $campaignDays,
            $spentNgn
        );

        if ($change['expired']) {
            throw new \RuntimeException('The prepaid commitment for this campaign has ended, so its budget can no longer be changed. Start a new campaign to spend more.');
        }

        $walletDelta = (float)$change['delta_ngn'];
        $newCommitted = (float)$change['new_remaining_ngn'];
        $remainingDays = (int)$change['remaining_days'];

        // A budget increase is only applied when the ad credits already cover
        // it. Checked BEFORE the gateway call so the live campaign can never
        // drift ahead of the money behind it.
        if ($walletDelta > 0) {
            $wallet = db()->fetchOne("SELECT ad_credits FROM users WHERE id = ?", [(int)$campaign['user_id']]);
            $balance = (float)($wallet['ad_credits'] ?? 0);
            if ($balance < $walletDelta) {
                throw new \RuntimeException('Not enough ad credits for the new budget: the wallet holds ₦'
                    . number_format($balance, 2) . ' but the change needs ₦' . number_format($walletDelta, 2)
                    . ' more. The live budget was left unchanged.');
            }
        }

        $oldBudgetType = RateSheet::normalizeBudgetType((string)($campaign['budget_type'] ?? 'daily'));
        $oldBudgetGateway = round((float)($campaign['budget_amount'] ?? 0) / money_ngn_per_usd_rate(), 2);
        $newBudgetGateway = round($newBudgetNgn / money_ngn_per_usd_rate(), 2);
        if ($newBudgetGateway <= 0) {
            throw new \RuntimeException('The new budget converts to zero in the ad network currency — change refused.');
        }

        $res = ThirdPartyGateway::setCampaignBudget(
            $zernioId,
            $newBudgetGateway,
            $newBudgetType
        );

        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio sandbox budget update — local budget left unchanged (source of truth preserved).');
        }

        if (empty($res['success'])) {
            throw new \RuntimeException('Zernio refused the budget update: ' . (string)($res['error'] ?? ('HTTP ' . ($res['status_code'] ?? 0))) . ' — local budget unchanged.');
        }

        // Local budget persists only on gateway confirmation (Zernio holds
        // the live spend — the local row follows in ₦, never leads).
        // The commitment + pacing record comes from the SAME definition the
        // launcher, the API and the edit page use.
        $commitmentStartedAt = $spec['commitment_started_at'] ?? date('Y-m-d H:i:s');
        $spec = array_merge($spec, RateSheet::commitmentSpec(
            $newBudgetNgn,
            $newBudgetType,
            $campaignDays,
            $commitmentStartedAt,
            $newCommitted
        ));
        $spec['budget_remaining_days'] = $remainingDays;

        if ($changeToken !== '' && (string)($spec['budget_wallet_synced_token'] ?? '') !== $changeToken) {
            // The wallet adjustment and the local row move together: a retry
            // can never charge the same budget change twice, and the local
            // budget can never move without its wallet entry.
            db()->query("BEGIN");
            try {
                if ($walletDelta > 0) {
                    $affected = db()->query(
                        "UPDATE users SET ad_credits = ad_credits - ? WHERE id = ? AND ad_credits >= ?",
                        [$walletDelta, (int)$campaign['user_id'], $walletDelta]
                    )->rowCount();
                    if ($affected < 1) {
                        // The wallet lost the race between the pre-flight
                        // check and this debit. The gateway already holds
                        // the new budget, so the gateway is restored to the
                        // old budget and the local row is left untouched —
                        // an unfunded campaign must never run ahead of the
                        // money behind it.
                        throw new \RuntimeException('wallet-debit-failed');
                    }
                } elseif ($walletDelta < 0) {
                    db()->query(
                        "UPDATE users SET ad_credits = ad_credits + ? WHERE id = ?",
                        [abs($walletDelta), (int)$campaign['user_id']]
                    );
                }
                $spec['budget_wallet_synced_token'] = $changeToken;
                $spec['budget_wallet_delta_ngn']    = $walletDelta;

                db()->update('ad_campaigns', [
                    'budget_amount'  => $newBudgetNgn,
                    'budget_type'    => $newBudgetType,
                    'targeting_spec' => json_encode($spec),
                ], 'id = ?', [$campaignId]);
                db()->query("COMMIT");
            } catch (\Throwable $walletErr) {
                try {
                    db()->query("ROLLBACK");
                } catch (\Throwable $ignoreRollback) {
                    // No open transaction — nothing to undo.
                }
                if ($walletErr->getMessage() === 'wallet-debit-failed') {
                    // Compensate the gateway: put the campaign back on the
                    // budget the wallet can actually fund. The compensation
                    // is VERIFIED — a gateway that answers with an error (or
                    // from its sandbox) has NOT been restored, and that must
                    // never be reported as a successful rollback.
                    $compensated = false;
                    $compensateError = '';
                    try {
                        $compensation = ThirdPartyGateway::setCampaignBudget(
                            $zernioId,
                            $oldBudgetGateway > 0 ? $oldBudgetGateway : 1,
                            $oldBudgetType
                        );
                        $compensated = !empty($compensation['success'])
                            && empty($compensation['data']['simulated']);
                        if (!$compensated) {
                            $compensateError = (string)($compensation['error']
                                ?? ('HTTP ' . (int)($compensation['status_code'] ?? 0)));
                            if (!empty($compensation['data']['simulated'])) {
                                $compensateError = 'the ad network answered from its sandbox';
                            }
                        }
                    } catch (\Throwable $compensateErr) {
                        $compensateError = $compensateErr->getMessage();
                    }

                    if (!$compensated) {
                        // The network may still be spending the unfunded
                        // budget: record it on the campaign so reconciliation
                        // can find it, and tell the user the truth.
                        $reconcileSpec = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
                        $reconcileSpec['budget_reconciliation_required'] = [
                            'requested_budget_ngn' => $newBudgetNgn,
                            'requested_budget_type' => $newBudgetType,
                            'wallet_delta_ngn'    => $walletDelta,
                            'reason'              => 'wallet debit failed after the gateway confirmed the new budget',
                            'compensation_error'  => $compensateError,
                            'recorded_at'         => date('c'),
                        ];
                        db()->update('ad_campaigns', [
                            'targeting_spec' => json_encode($reconcileSpec),
                            'updated_at'     => date('Y-m-d H:i:s'),
                        ], 'id = ?', [$campaignId]);
                        error_log('Budget compensation failed for campaign ' . $campaignId . ': ' . $compensateError);
                        throw new \RuntimeException(
                            'The wallet could not cover the new budget and the ad network could not be restored to the previous budget'
                            . ($compensateError !== '' ? ' (' . $compensateError . ')' : '')
                            . '. Your wallet was not charged, but the live campaign needs manual reconciliation — support has been notified.'
                        );
                    }

                    throw new \RuntimeException('The wallet could not cover the new budget, so the ad network was restored to the previous budget and your wallet was not charged.');
                }
                throw $walletErr;
            }
        } else {
            db()->update('ad_campaigns', [
                'budget_amount'  => $newBudgetNgn,
                'budget_type'    => $newBudgetType,
                'targeting_spec' => json_encode($spec),
            ], 'id = ?', [$campaignId]);
        }

        $log('[Worker] Campaign #' . $campaignId . ' budget set to ₦' . number_format($newBudgetNgn, 2) . ' on Zernio.');
    }

    /**
     * Deliver one queued conversion event through the Zernio Ads Engine
     * (one gateway call per destination pixel — Meta + TikTok are routing
     * labels; Zernio holds the platform credentials).
     */
    private static function handleZernioSendConversion(array $payload, callable $log): void
    {
        require_once __DIR__ . '/server_tracking.php';

        $rowId = (int)($payload['event_row_id'] ?? 0);
        if ($rowId <= 0) {
            throw new \RuntimeException('zernio_send_conversion payload missing event_row_id.');
        }

        // Idempotency: already-dispatched (non-queued) events resolve as
        // no-ops so worker retries never double-deliver.
        $row = db()->fetchOne("SELECT * FROM server_tracking_events WHERE id = ?", [$rowId]);
        if (!$row) {
            $log('[Worker] Conversion event row #' . $rowId . ' no longer exists — nothing to do.');
            return;
        }
        $metaStatus   = (string)$row['meta_capi_status'];
        $tiktokStatus = (string)$row['tiktok_events_status'];
        $final = static function (string $s): bool {
            return $s !== 'queued' && $s !== 'pending';
        };
        if ($final($metaStatus) && $final($tiktokStatus)) {
            $log('[Worker] Event ' . ($row['event_id'] ?? '#') . ' already delivered (' . $metaStatus . ' / ' . $tiktokStatus . ') — no-op.');
            return;
        }

        $res = ServerTrackingEngine::dispatchQueuedEvent($row, $log);
        $log('[Worker] Event ' . ($row['event_id'] ?? ('#' . $rowId)) . ' routed via Zernio. Meta: ' . $res['meta'] . ' | TikTok: ' . $res['tiktok']);
    }

    private static function handleZernioGoogleBusinessPost(array $payload, callable $log): void
    {
        $userId = (int)($payload['user_id'] ?? 0);
        $accountId = trim((string)($payload['account_id'] ?? ''));
        $content = trim((string)($payload['content'] ?? ''));
        $idempotencyKey = trim((string)($payload['idempotency_key'] ?? ''));
        if ($userId <= 0 || $accountId === '' || $content === '' || $idempotencyKey === '') {
            throw new \RuntimeException('zernio_google_business_post payload is incomplete.');
        }

        $account = db()->fetchOne(
            "SELECT id FROM connected_accounts
              WHERE user_id = ? AND gateway_provider = 'zernio'
                AND account_type = 'organic_profile'
                AND platform_name = 'google_business'
                AND external_account_id = ? AND status = 'connected'
              LIMIT 1",
            [$userId, $accountId]
        );
        if (!$account) {
            throw new \RuntimeException('The Google Business Profile is no longer connected to this user.');
        }

        $result = ThirdPartyGateway::createGoogleBusinessPost(
            $accountId,
            $content,
            $idempotencyKey,
            is_array($payload['platform_options'] ?? null) ? $payload['platform_options'] : []
        );
        if (!empty($result['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio sandbox accepted no real Google Business post; publication was held.');
        }
        if (empty($result['success']) || (int)($result['status_code'] ?? 0) < 200 || (int)($result['status_code'] ?? 0) >= 300) {
            $error = (string)($result['data']['error'] ?? $result['error'] ?? 'Zernio refused the Google Business post.');
            throw new \RuntimeException($error);
        }

        $responseData = is_array($result['data'] ?? null) ? $result['data'] : [];
        $postId = (string)($responseData['id'] ?? ($responseData['post']['id'] ?? ''));
        $log('[Worker] Google Business update accepted by Zernio' . ($postId !== '' ? ' (post ' . $postId . ')' : '') . '.');
    }

    /**
     * Reply to one Google Business review through the documented V2
     * endpoint (POST /v2/reviews/{reviewId}/replies {text}). Enqueued from
     * the request handler; the mutation itself only ever happens here, out
     * of the request loop (async boundary).
     *
     * Simulated answers are terminal-failed with an honest SIMULATED note —
     * a sandbox reply is never reported as posted to Google.
     */
    private static function handleZernioReviewReply(array $payload, callable $log): void
    {
        $userId = (int)($payload['user_id'] ?? 0);
        $accountId = trim((string)($payload['account_id'] ?? ''));
        $reviewId = trim((string)($payload['review_id'] ?? ''));
        $replyText = trim((string)($payload['reply_text'] ?? ''));
        if ($userId <= 0 || $accountId === '' || $reviewId === '' || $replyText === '') {
            throw new \RuntimeException('zernio_review_reply payload is incomplete.');
        }

        // Ownership: the reply may only go through a Google Business account
        // still connected to this user — never an arbitrary review id.
        $account = db()->fetchOne(
            "SELECT id FROM connected_accounts
              WHERE user_id = ? AND gateway_provider = 'zernio'
                AND account_type = 'organic_profile'
                AND platform_name = 'google_business'
                AND external_account_id = ? AND status = 'connected'
              LIMIT 1",
            [$userId, $accountId]
        );
        if (!$account) {
            throw new \RuntimeException('The Google Business Profile is no longer connected to this user.');
        }

        $result = ThirdPartyGateway::replyToReview($reviewId, $replyText);
        if (!empty($result['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: Zernio sandbox accepted no real review reply; nothing was posted to Google.');
        }
        if (empty($result['success']) || (int)($result['status_code'] ?? 0) < 200 || (int)($result['status_code'] ?? 0) >= 300) {
            $error = (string)($result['data']['error'] ?? $result['error'] ?? 'Zernio refused the review reply.');
            throw new \RuntimeException($error);
        }

        $log('[Worker] Review reply posted through Zernio (review ' . mb_substr($reviewId, 0, 24) . '…).');
    }

    /**
     * Pull lead-form submissions for a live lead-form campaign
     * (V2 `GET /v2/lead-forms/{formId}/leads`) and store new ones in
     * lead_form_submissions, deduplicated by the gateway's lead id.
     *
     * Simulated (sandbox) answers are logged and dropped — never persisted
     * as real leads.
     */
    private static function handleZernioPollLeads(array $payload, callable $log): void
    {
        $campaignId = (int)($payload['campaign_id'] ?? 0);
        if ($campaignId <= 0) {
            throw new \RuntimeException('zernio_poll_leads payload missing campaign_id.');
        }
        $campaign = db()->fetchOne("SELECT * FROM ad_campaigns WHERE id = ?", [$campaignId]);
        if (!$campaign) {
            // Campaign deleted — nothing to poll; cancel quietly.
            $log("[Worker] Campaign #{$campaignId} no longer exists — lead poll cancelled.");
            return;
        }

        $spec   = json_decode((string)($campaign['targeting_spec'] ?? '{}'), true) ?: [];
        $formId = trim((string)($spec['lead_form_id'] ?? ''));
        if ($formId === '') {
            $log("[Worker] Campaign #{$campaignId} has no confirmed lead form yet — lead poll skipped.");
            return;
        }

        $res = ThirdPartyGateway::listLeadFormLeads($formId);
        if (empty($res['success'])) {
            throw new \RuntimeException('Lead pull for campaign #' . $campaignId . ' failed at the gateway.');
        }
        if (!empty($res['simulated'])) {
            $log("[Worker] Campaign #{$campaignId} lead answer came from the sandbox — nothing persisted.");
            return;
        }

        $inserted = 0;
        foreach ($res['leads'] as $lead) {
            $gatewayLeadId = trim((string)($lead['id'] ?? ($lead['leadId'] ?? '')));
            $fields = is_array($lead['fields'] ?? null) ? $lead['fields']
                : (is_array($lead['data'] ?? null) ? $lead['data'] : $lead);

            if ($gatewayLeadId !== '') {
                $exists = db()->fetchOne(
                    "SELECT id FROM lead_form_submissions WHERE gateway_lead_id = ? LIMIT 1",
                    [$gatewayLeadId]
                );
                if ($exists) {
                    continue;
                }
            }

            $capturedAt = (string)($lead['createdAt'] ?? ($lead['created_at'] ?? ($lead['capturedAt'] ?? '')));
            $capturedTs = $capturedAt !== '' && strtotime($capturedAt) !== false
                ? date('Y-m-d H:i:s', strtotime($capturedAt))
                : date('Y-m-d H:i:s');

            try {
                db()->insert('lead_form_submissions', [
                    'user_id'        => (int)$campaign['user_id'],
                    'campaign_id'    => $campaignId,
                    'lead_form_id'   => $formId,
                    'gateway_lead_id' => $gatewayLeadId !== '' ? $gatewayLeadId : null,
                    'fields_json'    => json_encode($fields, JSON_UNESCAPED_UNICODE),
                    'captured_at'    => $capturedTs,
                ]);
                $inserted++;
            } catch (\Throwable $insertErr) {
                // Unique-key race with a concurrent poll — treat as duplicate.
                $log("[Worker] Lead insert skipped for campaign #{$campaignId}: " . $insertErr->getMessage());
            }
        }

        if ($inserted > 0) {
            $log("[Worker] Campaign #{$campaignId}: {$inserted} new lead(s) stored.");
            try {
                require_once __DIR__ . '/notifier.php';
                Notifier::user((int)$campaign['user_id'], 'lead_list_ready', [
                    'campaign_name' => (string)($campaign['campaign_name'] ?? 'Campaign'),
                    'count'         => $inserted,
                    'link'          => (defined('BASE_URL') ? BASE_URL : '') . '/leads',
                    'time'          => date('c'),
                ]);
            } catch (\Throwable $mailErr) {
                error_log('Lead notification email failed: ' . $mailErr->getMessage());
            }
        }
    }

    /**
     * Apply an inbound Zernio webhook event to local state.
     *
     * The RECEIVER (api/v1/zernio-webhook.php) has already verified the
     * Standard Webhooks signature, stored the event row with its event id in
     * a UNIQUE index (at-least-once delivery ⇒ idempotency) and enqueued this
     * job with just {event_id} — the full payload is re-read from the event
     * row, so retries never re-carry oversized bodies.
     *
     * Only documented event families are applied; everything else is marked
     * `skipped` with a note (never silently dropped, never guessed at).
     */
    private static function handleZernioWebhookEvent(array $payload, callable $log): void
    {
        require_once __DIR__ . '/zernio_webhook.php';

        $eventId = trim((string)($payload['event_id'] ?? ''));
        if ($eventId === '') {
            throw new \RuntimeException('zernio_webhook_event payload missing event_id.');
        }
        $event = db()->fetchOne(
            "SELECT * FROM zernio_webhook_events WHERE event_id = ?",
            [$eventId]
        );
        if (!$event) {
            $log("[Worker] Webhook event {$eventId} has no stored row — nothing to apply.");
            return;
        }
        if (in_array((string)$event['status'], ['processed', 'skipped'], true)) {
            $log("[Worker] Webhook event {$eventId} already " . $event['status'] . ' — idempotent skip.');
            return;
        }

        $type = (string)$event['type'];
        $data = json_decode((string)($event['payload'] ?? '{}'), true);
        $data = is_array($data) ? $data : [];
        // v2 envelope: {id, type, apiVersion, createdAt, data:{object, …}} —
        // the resource the event is about lives at data.object (docs:
        // "data.object is the resource, as the v2 API returns it").
        $object = is_array($data['data']['object'] ?? null) ? $data['data']['object'] : [];
        $note = '';

        if (!ZernioWebhook::isHandled($type)) {
            db()->update('zernio_webhook_events', [
                'status'          => 'skipped',
                'processing_note' => mb_substr('event family not applied: ' . $type, 0, 255),
                'processed_at'    => date('Y-m-d H:i:s'),
            ], 'event_id = ?', [$eventId]);
            $log("[Worker] Webhook event {$eventId} ({$type}) skipped — family not applied.");
            return;
        }

        // Truncated payloads (spec: dataTruncated=true ⇒ data.object holds
        // only id+type): refetch the full resource by id instead of
        // applying partial state. Unavailable/simulated refetch ⇒ skip
        // with an honest note (the event is stored for audit).
        $truncated = ($data['dataTruncated'] ?? ($data['data']['dataTruncated'] ?? false)) === true;
        if ($truncated) {
            $objectId = trim((string)($object['id'] ?? ($data['data']['account']['id'] ?? '')));
            $refetched = null;
            if ($objectId !== '') {
                $ref = str_starts_with($type, 'account.')
                    ? ThirdPartyGateway::getZernioAccount($objectId)
                    : (str_starts_with($type, 'post.') ? ThirdPartyGateway::getZernioPost($objectId) : null);
                if (is_array($ref) && !empty($ref['success']) && empty($ref['data']['simulated']) && is_array($ref['data'] ?? null)) {
                    $refetched = $ref['data'];
                }
            }
            if ($refetched === null) {
                db()->update('zernio_webhook_events', [
                    'status'          => 'skipped',
                    'processing_note' => mb_substr('truncated payload; full-object refetch unavailable — partial state not applied', 0, 255),
                    'processed_at'    => date('Y-m-d H:i:s'),
                ], 'event_id = ?', [$eventId]);
                $log("[Worker] Webhook event {$eventId} ({$type}) skipped — truncated payload, refetch unavailable.");
                return;
            }
            $object = array_merge($object, $refetched);
            $log("[Worker] Webhook event {$eventId} ({$type}) was truncated — refetched full object {$objectId}.");
        }

        try {
            switch (true) {
                case $type === 'post.published' || $type === 'post.platform.published':
                    $note = self::applyWebhookPostPublished($object, $log);
                    break;

                case $type === 'post.failed' || $type === 'post.platform.failed':
                    $reason = trim((string)($data['reason'] ?? ($object['statusReason'] ?? ($object['error'] ?? ''))));
                    $note = self::applyWebhookPostFailed($object, $reason !== '' ? $reason : 'reported failed by the platform webhook', $log);
                    break;

                case $type === 'post.platform.deleted':
                    $note = self::applyWebhookPostDeleted($object, $log);
                    break;

                case in_array($type, ['account.connected', 'account.recovered', 'account.disconnected', 'account.restricted'], true):
                    $note = self::applyWebhookAccountStatus($type, $object, $log);
                    break;

                case in_array($type, ['comment.received', 'comment.updated', 'comment.deleted', 'mention.received', 'conversation.started', 'message.received'], true):
                    $note = self::applyWebhookInbox($type, $data, $object, $log);
                    break;
            }

            db()->update('zernio_webhook_events', [
                'status'          => 'processed',
                'processing_note' => mb_substr($note, 0, 255),
                'processed_at'    => date('Y-m-d H:i:s'),
            ], 'event_id = ?', [$eventId]);
            $log("[Worker] Webhook event {$eventId} ({$type}) applied: {$note}");
        } catch (\Throwable $e) {
            db()->update('zernio_webhook_events', [
                'status'          => 'failed',
                'processing_note' => mb_substr($e->getMessage(), 0, 255),
                'processed_at'    => date('Y-m-d H:i:s'),
            ], 'event_id = ?', [$eventId]);
            throw $e; // let the queue's retry/backoff handle transient DB issues
        }
    }

    /**
     * Inbox families (§7F) → social_inbox_messages, owned by the user whose
     * connected_accounts row matches data.account.id. Payload shapes are
     * the documented ones (comment.received: object.id is the composite
     * "{accountId}:{platformPostId}:{platformCommentId}", object.message
     * is the text, object.from is the author); every field is read
     * defensively so an unexpected shape stores nothing rather than junk.
     * comment.received additionally runs the owner's keyword rules: a
     * match enqueues ONE comment-to-DM job (subject-deduped per comment,
     * so webhook redelivery can never double-DM).
     */
    private static function applyWebhookInbox(string $type, array $data, array $object, callable $log): string
    {
        $envelopeData = is_array($data['data'] ?? null) ? $data['data'] : [];
        $accountId = trim((string)($envelopeData['account']['id'] ?? ($object['accountId'] ?? '')));
        $externalId = trim((string)($object['id'] ?? ''));
        if ($externalId === '') {
            return 'no object id in payload';
        }

        if ($type === 'comment.updated' || $type === 'comment.deleted') {
            $row = db()->fetchOne('SELECT id, status FROM social_inbox_messages WHERE external_id = ? LIMIT 1', [$externalId]);
            if (!$row) {
                return 'comment not stored locally';
            }
            if ($type === 'comment.updated') {
                $text = trim((string)($object['message'] ?? ''));
                if ($text !== '') {
                    db()->update('social_inbox_messages', ['message_text' => $text], 'id = ?', [(int)$row['id']]);
                }
                return "comment #{$row['id']} text updated";
            }
            db()->update('social_inbox_messages', ['status' => 'closed'], 'id = ?', [(int)$row['id']]);
            return "comment #{$row['id']} closed (deleted on platform)";
        }

        // Deduped store: UNIQUE(external_id) is the belt; this check is the braces.
        $existing = db()->fetchOne('SELECT id FROM social_inbox_messages WHERE external_id = ? LIMIT 1', [$externalId]);
        if ($existing) {
            return "inbox row #{$existing['id']} already stored";
        }

        $owner = $accountId !== ''
            ? db()->fetchOne('SELECT user_id FROM connected_accounts WHERE external_account_id = ? LIMIT 1', [$accountId])
            : null;
        if (!$owner) {
            return 'account not connected in Adsbooster';
        }
        $userId = (int)$owner['user_id'];

        $platformRaw = strtolower(trim((string)($object['platform'] ?? ($envelopeData['account']['platform'] ?? ''))));
        $platform = match (true) {
            str_contains($platformRaw, 'instagram') => 'instagram',
            str_contains($platformRaw, 'facebook') || $platformRaw === 'meta' => 'facebook',
            str_contains($platformRaw, 'tiktok') => 'tiktok',
            str_contains($platformRaw, 'whatsapp') => 'whatsapp',
            default => null,
        };
        if ($platform === null) {
            return 'unsupported inbox platform';
        }

        $text = trim((string)($object['message'] ?? ($object['text'] ?? ($object['body'] ?? ''))));
        $from = is_array($object['from'] ?? null) ? $object['from'] : [];
        $senderId = trim((string)($from['id'] ?? ($object['senderId'] ?? '')));
        $senderName = trim((string)($from['username'] ?? ($from['name'] ?? $senderId)));
        if ($senderId === '' || $text === '') {
            return 'missing sender/text in payload';
        }

        $messageType = in_array($type, ['message.received', 'conversation.started'], true) ? 'dm' : 'comment';
        // Composite comment id "{accountId}:{platformPostId}:{platformCommentId}".
        $postContextId = null;
        $parts = explode(':', $externalId);
        if ($messageType === 'comment' && count($parts) >= 3) {
            $postContextId = $parts[1];
        }
        $conversationId = trim((string)($object['conversationId'] ?? ($envelopeData['conversation']['id'] ?? ''))) ?: null;

        $rowId = db()->insert('social_inbox_messages', [
            'user_id'             => $userId,
            'platform'            => $platform,
            'sender_id'           => $senderId,
            'sender_name'         => $senderName !== '' ? $senderName : $senderId,
            'sender_avatar'       => isset($from['avatar']) ? mb_substr((string)$from['avatar'], 0, 500) : null,
            'message_type'        => $messageType,
            'post_context_id'     => $postContextId,
            'message_text'        => $text,
            'external_id'         => $externalId,
            'conversation_id'     => $conversationId,
            'platform_account_id' => $accountId !== '' ? $accountId : null,
            'raw_json'            => json_encode($object),
        ]);
        $log("[Worker] Webhook inbox: stored {$messageType} #{$rowId} for user {$userId} ({$platform}).");

        // Keyword Comment-to-DM: comments only, owner rules only, once per comment.
        if ($type === 'comment.received') {
            $dmNote = self::maybeEnqueueCommentDm($userId, $platform, $text, $externalId, $senderName, (int)$rowId, $log);
            return "comment #{$rowId} stored; {$dmNote}";
        }
        return "{$messageType} #{$rowId} stored";
    }

    /** Keyword rules (§7F) for one freshly stored comment. Returns a note. */
    private static function maybeEnqueueCommentDm(int $userId, string $platform, string $text, string $commentId, string $senderName, int $inboxRowId, callable $log): string
    {
        try {
            $rules = db()->fetchAll(
                'SELECT * FROM social_inbox_rules WHERE user_id = ? AND is_active = 1 AND auto_dm_enabled = 1',
                [$userId]
            );
        } catch (\Throwable $e) {
            return 'rules unavailable';
        }
        foreach ($rules as $rule) {
            $platforms = array_filter(array_map('trim', explode(',', strtolower((string)($rule['platforms'] ?? '')))));
            if ($platforms !== [] && !in_array($platform, $platforms, true)) {
                continue;
            }
            $keywords = array_filter(array_map('trim', explode(',', (string)($rule['trigger_keywords'] ?? ''))));
            $matched = false;
            foreach ($keywords as $kw) {
                if ($kw !== '' && stripos($text, $kw) !== false) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                continue;
            }
            $template = trim((string)($rule['reply_template'] ?? ''));
            if ($template === '') {
                return 'keyword matched but rule has no reply template';
            }
            $rendered = strtr($template, [
                '{code}'     => (string)($rule['promo_discount_code'] ?? ''),
                '{link}'     => (string)($rule['product_link'] ?? ''),
                '{username}' => $senderName,
            ]);
            $subject = 'comment-dm:' . substr(hash('sha256', $commentId), 0, 40);
            $jobId = self::push($userId, 'zernio_comment_private_reply', [
                'comment_id'       => $commentId,
                'text'             => mb_substr($rendered, 0, 1000),
                'inbox_message_id' => $inboxRowId,
                'rule_id'          => (int)$rule['id'],
            ], null, $subject);
            if ($jobId > 0) {
                db()->update('social_inbox_messages', [
                    'ai_auto_replied' => 1,
                    'auto_reply_text' => mb_substr($rendered, 0, 1000),
                ], 'id = ?', [$inboxRowId]);
                $log("[Worker] Webhook inbox: comment-to-DM job #{$jobId} queued for comment {$commentId} (rule #{$rule['id']}).");
                return "comment-to-DM queued (job #{$jobId})";
            }
            return 'comment-to-DM could NOT be queued';
        }
        return 'no keyword rule matched';
    }

    /** zernio_comment_private_reply → POST /v2/comments/{id}/private-replies (worker-only). */
    private static function handleZernioCommentPrivateReply(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $commentId = trim((string)($payload['comment_id'] ?? ''));
        $text = trim((string)($payload['text'] ?? ''));
        $userId = (int)($payload['user_id'] ?? 0);
        if ($commentId === '' || $text === '') {
            throw new \RuntimeException('zernio_comment_private_reply payload missing comment_id/text.');
        }
        // Ownership: the comment's embedded account id (first composite
        // segment) must belong to the queue row's owner — never DM on behalf
        // of another tenant's account.
        $accountId = explode(':', $commentId)[0];
        $owner = $accountId !== ''
            ? db()->fetchOne('SELECT user_id FROM connected_accounts WHERE external_account_id = ? LIMIT 1', [$accountId])
            : null;
        if (!$owner || (int)$owner['user_id'] !== $userId) {
            throw new \RuntimeException("Comment {$commentId} does not belong to user {$userId} — refused (permanent).");
        }

        $res = ThirdPartyGateway::replyToCommentPrivate($commentId, $text);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: comment private reply held — no live Zernio key (job retained for --retry-failed).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Comment private reply refused by Zernio: ' . ThirdPartyGateway::describeFailure('zernio', $res));
        }
        $inboxId = (int)($payload['inbox_message_id'] ?? 0);
        if ($inboxId > 0) {
            db()->update('social_inbox_messages', [
                'status'     => 'replied',
                'replied_at' => date('Y-m-d H:i:s'),
            ], 'id = ? AND user_id = ?', [$inboxId, $userId]);
        }
        if (function_exists('audit_write')) {
            audit_write('ai_autopilot', $userId, $userId, 'comment_dm_sent', 'social_inbox_message', $inboxId ?: null, [
                'comment_id' => $commentId,
                'rule_id'    => (int)($payload['rule_id'] ?? 0),
                'message_id' => (string)($res['data']['messageId'] ?? ''),
            ]);
        }
        $log("[Worker] Comment-to-DM sent for comment {$commentId} (provider message " . (string)($res['data']['messageId'] ?? '(no id)') . ').');
    }

    /** zernio_inbox_reply → POST /v2/messages (worker-only DM send). */
    private static function handleZernioInboxReply(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $conversationId = trim((string)($payload['conversation_id'] ?? ''));
        $message = trim((string)($payload['message'] ?? ''));
        $userId = (int)($payload['user_id'] ?? 0);
        $accountId = trim((string)($payload['platform_account_id'] ?? ''));
        if ($conversationId === '' || $message === '') {
            throw new \RuntimeException('zernio_inbox_reply payload missing conversation_id/message.');
        }
        // Ownership: the target account must be connected to the queue owner.
        $owner = $accountId !== ''
            ? db()->fetchOne('SELECT user_id FROM connected_accounts WHERE external_account_id = ? LIMIT 1', [$accountId])
            : null;
        if (!$owner || (int)$owner['user_id'] !== $userId) {
            throw new \RuntimeException("Inbox account {$accountId} does not belong to user {$userId} — refused (permanent).");
        }

        $inboxId = (int)($payload['inbox_message_id'] ?? 0);
        $idempotencyKey = 'inbox-reply-' . ($inboxId > 0 ? $inboxId : 'x') . '-' . substr(hash('sha256', $conversationId . '|' . $message), 0, 32);
        $res = ThirdPartyGateway::sendInboxMessage($conversationId, $message, $accountId, $idempotencyKey);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: inbox reply held — no live Zernio key (job retained for --retry-failed).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Inbox reply refused by Zernio: ' . ThirdPartyGateway::describeFailure('zernio', $res));
        }
        if ($inboxId > 0) {
            db()->update('social_inbox_messages', [
                'status'     => 'replied',
                'replied_at' => date('Y-m-d H:i:s'),
            ], 'id = ? AND user_id = ?', [$inboxId, $userId]);
        }
        audit_write('user', $userId, $userId, 'inbox_reply_sent', 'social_inbox_message', $inboxId ?: null, [
            'conversation_id' => $conversationId,
        ]);
        $log("[Worker] Inbox reply sent in conversation {$conversationId}.");
    }

    /**
     * zernio_boost_post → POST /v2/ad-accounts/{id}/boosts (worker-only).
     * Ownership is re-verified here: the scheduled_posts row AND the ad
     * account must both belong to the queue row's owner. Amounts are in
     * the ad account's currency (Zernio/Meta semantics) — the payload's
     * amount is passed through untouched, never converted by guessing.
     */
    private static function handleZernioBoostPost(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $userId = (int)($payload['user_id'] ?? 0);
        $postId = (int)($payload['post_id'] ?? 0);
        $adAccountId = trim((string)($payload['ad_account_id'] ?? ''));
        $amount = (float)($payload['budget_amount'] ?? 0);
        $budgetType = trim((string)($payload['budget_type'] ?? 'daily'));
        $goal = trim((string)($payload['goal'] ?? ''));
        if ($postId <= 0 || $adAccountId === '' || $amount <= 0 || !in_array($budgetType, ['daily', 'lifetime'], true) || $goal === '') {
            throw new \RuntimeException('zernio_boost_post payload missing post/account/budget/goal.');
        }
        $post = db()->fetchOne('SELECT id, user_id, gateway_post_id, status FROM scheduled_posts WHERE id = ?', [$postId]);
        if (!$post || (int)$post['user_id'] !== $userId) {
            throw new \RuntimeException("Post {$postId} does not belong to user {$userId} — refused (permanent).");
        }
        if (trim((string)($post['gateway_post_id'] ?? '')) === '') {
            throw new \RuntimeException("Post {$postId} has no confirmed gateway post id — cannot boost (permanent).");
        }
        $acct = db()->fetchOne(
            "SELECT user_id FROM connected_accounts WHERE external_account_id = ? AND account_type = 'ad_account' LIMIT 1",
            [$adAccountId]
        );
        if (!$acct || (int)$acct['user_id'] !== $userId) {
            throw new \RuntimeException("Ad account {$adAccountId} does not belong to user {$userId} — refused (permanent).");
        }

        $res = ThirdPartyGateway::createBoost($adAccountId, [
            'post_id'        => (string)$post['gateway_post_id'],
            'name'           => trim((string)($payload['name'] ?? 'Boosted post')) ?: 'Boosted post',
            'goal'           => $goal,
            'budget_amount'  => $amount,
            'budget_type'    => $budgetType,
            'link_url'       => trim((string)($payload['link_url'] ?? '')) ?: null,
            // Stable per queue job: a queue retry replays the same key, and
            // Zernio keeps keys 24h per credential — at-most-once creation.
            'idempotency_key' => 'boost-job-' . (int)($payload['job_id'] ?? 0),
        ]);
        if (!empty($res['data']['simulated']) || !empty($res['data']['result']['simulated'])) {
            throw new \RuntimeException('SIMULATED: boost held — no live Zernio key (job retained for --retry-failed, nothing spent).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Boost refused by Zernio: ' . ThirdPartyGateway::describeFailure('zernio', $res));
        }
        audit_write('user', $userId, $userId, 'post_boost_created', 'scheduled_post', $postId, [
            'ad_account_id' => $adAccountId,
            'goal'          => $goal,
            'amount'        => $amount,
            'budget_type'   => $budgetType,
            'campaign_id'   => (string)($res['data']['campaignId'] ?? ''),
        ]);
        $log("[Worker] Boost created for post #{$postId} on ad account {$adAccountId} (goal {$goal}, {$budgetType} {$amount}).");
    }

    /**
     * zernio_create_creator_campaign → POST /v2/creator-campaigns
     * (worker-only). The profile is resolved server-side from the queue
     * owner (never from payload), economics is rebuilt through the spec
     * builder (invalid input fails before any gateway call), settlement
     * is forced to none/external (treasury never offered), and simulated
     * answers are held — a campaign is never claimed created offline.
     */
    private static function handleZernioCreateCreatorCampaign(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $userId = (int)($payload['user_id'] ?? 0);
        $name = trim((string)($payload['name'] ?? ''));
        $brandName = trim((string)($payload['brand_name'] ?? ''));
        $econIn = is_array($payload['economics'] ?? null) ? $payload['economics'] : [];
        $type = trim((string)($econIn['type'] ?? ''));
        if ($userId <= 0 || $name === '' || $brandName === '' || $type === '') {
            throw new \RuntimeException('zernio_create_creator_campaign payload missing user/name/brand/economics.type.');
        }
        try {
            $economics = ThirdPartyGateway::buildCreatorEconomics($type, $econIn);
        } catch (\InvalidArgumentException $e) {
            // Invalid user input can never succeed on retry: consume the job.
            $log('[Worker] Creator campaign refused (invalid economics): ' . $e->getMessage());
            audit_write('user', $userId, $userId, 'creator_campaign_refused', 'creator_campaign', null, ['reason' => $e->getMessage()]);
            return;
        }
        $profileId = ThirdPartyGateway::userZernioProfileId($userId, 'ads');
        if ($profileId === '' || $profileId === 'sim_profile') {
            throw new \RuntimeException('SIMULATED: creator campaign held — no live Zernio profile (job retained for --retry-failed).');
        }
        $res = ThirdPartyGateway::createCreatorCampaign($profileId, $name, $brandName, [
            'economics'             => $economics,
            'settlement'            => trim((string)($payload['settlement'] ?? 'none')) ?: 'none',
            'platforms'             => is_array($payload['platforms'] ?? null) ? $payload['platforms'] : null,
            'store_account_id'      => trim((string)($payload['store_account_id'] ?? '')) ?: null,
            'landing_url'           => trim((string)($payload['landing_url'] ?? '')) ?: null,
            'code_discount_percent' => isset($payload['code_discount_percent']) && $payload['code_discount_percent'] !== '' ? (int)$payload['code_discount_percent'] : null,
        ]);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: creator campaign held — no live Zernio key (job retained for --retry-failed, nothing created).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Creator campaign refused by Zernio: ' . ThirdPartyGateway::describeFailure('zernio', $res));
        }
        $campaignId = (string)($res['data']['id'] ?? '');
        audit_write('user', $userId, $userId, 'creator_campaign_created', 'creator_campaign', $campaignId ?: null, [
            'name' => $name, 'type' => $type, 'status' => (string)($res['data']['status'] ?? ''),
        ]);
        $log("[Worker] Creator campaign created: {$name} ({$type}) id={$campaignId}.");
    }

    /**
     * zernio_creator_action → one documented creator action (worker-only).
     * Ownership: the campaign is fetched live and its profileId must
     * match the queue owner's resolved ads profile — a campaign from
     * another tenant is refused permanently without acting. Simulated
     * campaign reads (sandbox) hold the job instead of acting blind.
     * Per-action body validation happens here (spec-required fields).
     */
    private static function handleZernioCreatorAction(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $userId = (int)($payload['user_id'] ?? 0);
        $action = trim((string)($payload['action'] ?? ''));
        $campaignId = trim((string)($payload['campaign_id'] ?? ''));
        $subjectId = trim((string)($payload['subject_id'] ?? ''));
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];
        if ($userId <= 0 || $action === '' || $campaignId === '') {
            throw new \RuntimeException('zernio_creator_action payload missing user/action/campaign_id.');
        }

        // Spec-required body fields per action (validated before any call).
        $require = static function (array $fields) use ($body, $action): void {
            foreach ($fields as $f) {
                if (!isset($body[$f]) || $body[$f] === '') {
                    throw new \RuntimeException("Creator action {$action} needs body field {$f} (permanent).");
                }
            }
        };
        switch ($action) {
            case 'adjustment':
                $require(['participantId', 'amountCents', 'cause']);
                break;
            case 'participant_add':
                $require(['displayName']);
                break;
            case 'submission_reject':
                $require(['reason']);
                break;
        }

        $profileId = ThirdPartyGateway::userZernioProfileId($userId, 'ads');
        if ($profileId === '' || $profileId === 'sim_profile') {
            throw new \RuntimeException('SIMULATED: creator action held — no live Zernio profile (job retained for --retry-failed).');
        }
        $res = ThirdPartyGateway::getCreatorCampaign($campaignId);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: creator action held — campaign ownership cannot be verified in sandbox (job retained).');
        }
        if (empty($res['success']) || !is_array($res['data'] ?? null)) {
            throw new \RuntimeException('Creator campaign could not be read for ownership check: ' . ThirdPartyGateway::describeFailure('zernio', is_array($res) ? $res : []));
        }
        $ownerProfile = (string)($res['data']['profileId'] ?? ($res['data']['profile']['id'] ?? ''));
        if ($ownerProfile === '' || !hash_equals($profileId, $ownerProfile)) {
            throw new \RuntimeException("Creator campaign {$campaignId} does not belong to user {$userId} — refused (permanent).");
        }

        $key = 'creator-job-' . (int)($payload['job_id'] ?? 0) . '-' . $action;
        $res = ThirdPartyGateway::creatorCampaignAction($action, $campaignId, ['subject_id' => $subjectId], $body, $key);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: creator action held — no live Zernio key (job retained for --retry-failed).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException("Creator action {$action} refused by Zernio: " . ThirdPartyGateway::describeFailure('zernio', $res));
        }
        audit_write('user', $userId, $userId, 'creator_action_' . $action, 'creator_campaign', $campaignId, [
            'subject_id' => $subjectId !== '' ? $subjectId : null,
            'path' => (string)($res['path'] ?? ''),
        ]);
        $log("[Worker] Creator action {$action} applied to campaign {$campaignId}" . ($subjectId !== '' ? " (subject {$subjectId})" : '') . '.');
    }

    /**
     * organic_edit_post → edit a published post's content (worker-only).
     * Re-verifies row ownership + confirmed gateway id + account
     * ownership from current DB state; simulated answers HELD, local
     * caption updates only on confirmed success.
     */
    private static function handleOrganicEditPost(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $userId = (int)($payload['user_id'] ?? 0);
        $postId = (int)($payload['post_id'] ?? 0);
        $content = trim((string)($payload['content'] ?? ''));
        $accountId = trim((string)($payload['account_id'] ?? ''));
        if ($postId <= 0 || $content === '' || $accountId === '') {
            throw new \RuntimeException('organic_edit_post payload missing post/content/account.');
        }
        $post = db()->fetchOne('SELECT id, user_id, platform, gateway_post_id, status FROM scheduled_posts WHERE id = ?', [$postId]);
        if (!$post || (int)$post['user_id'] !== $userId) {
            throw new \RuntimeException("Post {$postId} does not belong to user {$userId} — refused (permanent).");
        }
        $gid = trim((string)($post['gateway_post_id'] ?? ''));
        if ($gid === '') {
            throw new \RuntimeException("Post {$postId} has no confirmed gateway id — cannot edit (permanent).");
        }
        $acct = db()->fetchOne(
            "SELECT user_id FROM connected_accounts WHERE external_account_id = ? AND user_id = ? AND account_type = 'organic_profile' AND status = 'connected' LIMIT 1",
            [$accountId, $userId]
        );
        if (!$acct) {
            throw new \RuntimeException("Account {$accountId} is not this user's connected organic account — refused (permanent).");
        }
        $platform = (string)$post['platform'] === 'meta' ? 'facebook' : (string)$post['platform'];
        $res = ThirdPartyGateway::editPublishedOrganicPost($gid, $platform, $accountId, $content);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: post edit held — no live Zernio key (job retained for --retry-failed, nothing changed).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Platform refused the edit: ' . ThirdPartyGateway::describeFailure('zernio', $res));
        }
        db()->update('scheduled_posts', ['caption' => $content, 'updated_at' => date('Y-m-d H:i:s')], 'id = ? AND user_id = ?', [$postId, $userId]);
        audit_write('user', $userId, $userId, 'published_post_edited', 'scheduled_post', $postId);
        $log("[Worker] Published post #{$postId} edit applied via Zernio.");
    }

    /**
     * zernio_webhook_subscription → admin create/delete/test of the INBOUND
     * subscription (worker-only). Actor must still be admin/superadmin at
     * execution time. On create success the signing secret is persisted
     * through the credential chain (encrypted layer first, then the
     * legacy site_settings row) — it is never rendered by this worker.
     */
    private static function handleZernioWebhookSubscription(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $actorId = (int)($payload['user_id'] ?? 0);
        $op = trim((string)($payload['op'] ?? ''));
        $actor = $actorId > 0 ? db()->fetchOne("SELECT id, role FROM users WHERE id = ? AND status = 'active'", [$actorId]) : null;
        if (!$actor || !in_array((string)$actor['role'], ['admin', 'superadmin'], true)) {
            throw new \RuntimeException("Webhook subscription actor {$actorId} is not an active admin — refused (permanent).");
        }

        if ($op === 'create') {
            $name = trim((string)($payload['name'] ?? 'Adsbooster receiver')) ?: 'Adsbooster receiver';
            $receiverUrl = trim((string)($payload['receiver_url'] ?? ''));
            $events = is_array($payload['events'] ?? null) ? array_values(array_map('strval', $payload['events'])) : [];
            if ($receiverUrl === '') {
                throw new \RuntimeException('zernio_webhook_subscription create missing receiver_url (permanent).');
            }
            $res = ThirdPartyGateway::createZernioWebhook($name, $receiverUrl, $events);
            if (!empty($res['data']['simulated'])) {
                throw new \RuntimeException('SIMULATED: webhook subscription held — no live Zernio key (nothing registered, no secret issued).');
            }
            if (empty($res['success'])) {
                throw new \RuntimeException('Zernio refused the subscription: ' . ThirdPartyGateway::describeFailure('zernio', $res));
            }
            $secret = (string)($res['data']['secret'] ?? '');
            $stored = false;
            if ($secret !== '') {
                $cipherFile = __DIR__ . '/config_cipher.php';
                if (is_file($cipherFile)) {
                    require_once $cipherFile;
                    $stored = function_exists('config_secret_set') && config_secret_set('zernio_webhook_secret', $secret);
                }
                if (!$stored) {
                    db()->query(
                        "INSERT INTO site_settings (setting_key, setting_value) VALUES ('zernio_webhook_secret', ?)
                         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                        [$secret]
                    );
                }
            }
            audit_write('admin', $actorId, $actorId, 'zernio_webhook_created', 'zernio_webhook', (string)($res['data']['id'] ?? null), [
                'name' => $name, 'secret_stored' => $stored || $secret !== '',
            ]);
            $log('[Worker] Zernio webhook subscription created (id ' . (string)($res['data']['id'] ?? '?') . '), signing secret stored=' . ($secret !== '' ? 'yes' : 'none-returned') . '.');
            return;
        }

        if ($op === 'delete' || $op === 'test') {
            $webhookId = trim((string)($payload['webhook_id'] ?? ''));
            if ($webhookId === '') {
                throw new \RuntimeException("zernio_webhook_subscription {$op} missing webhook_id (permanent).");
            }
            $res = $op === 'delete'
                ? ThirdPartyGateway::deleteZernioWebhook($webhookId)
                : ThirdPartyGateway::testZernioWebhook($webhookId);
            if (!empty($res['data']['simulated'])) {
                throw new \RuntimeException("SIMULATED: webhook {$op} held — no live Zernio key (nothing changed).");
            }
            if (empty($res['success'])) {
                throw new \RuntimeException("Zernio refused the webhook {$op}: " . ThirdPartyGateway::describeFailure('zernio', $res));
            }
            audit_write('admin', $actorId, $actorId, 'zernio_webhook_' . $op, 'zernio_webhook', $webhookId, [
                'delivered' => !empty($res['data']['delivered']),
            ]);
            $log("[Worker] Zernio webhook {$op} applied to {$webhookId}" . ($op === 'test' ? ' (delivered=' . (!empty($res['data']['delivered']) ? 'yes' : 'no') . ')' : '') . '.');
            return;
        }

        throw new \RuntimeException("Unknown webhook subscription op '{$op}' (permanent).");
    }

    /**
     * tracking_routing_enable → ServerTrackingEngine::enableAdAccountRouting
     * executed by the worker (the engine dials Zernio; request handlers
     * only enqueue). Simulated reports are HELD so nothing claims routing
     * was turned on offline.
     */
    /**
     * Dedicated Zernio profile provisioning (owner scope, or an agency's
     * isolated per-client brand). Worker-only: sandbox answers throw a
     * SIMULATED hold; only gateway-confirmed profile ids are cached by
     * ensureZernioClientProfileId (client_id column scopes agency brands).
     */
    private static function handleZernioProvisionProfile(array $payload, callable $log): void
    {
        $ownerId = (int)($payload['user_id'] ?? 0);
        if ($ownerId <= 0) {
            throw new \RuntimeException('zernio_provision_profile requires an owner user id.');
        }
        $journey = trim((string)($payload['journey'] ?? 'organic')) === 'ads' ? 'ads' : 'organic';
        $clientId = isset($payload['client_id']) && (int)$payload['client_id'] > 0 ? (int)$payload['client_id'] : null;
        if ($clientId !== null) {
            $owned = db()->fetchOne(
                "SELECT id FROM agency_client_accounts WHERE id = ? AND agency_user_id = ?",
                [$clientId, $ownerId]
            );
            if (!$owned) {
                throw new \RuntimeException("Client #{$clientId} does not belong to this queue job's agency user.");
            }
            $profileId = ThirdPartyGateway::ensureZernioClientProfileId($ownerId, $clientId, $journey);
        } else {
            $profileId = ThirdPartyGateway::ensureZernioProfileId($ownerId, $journey);
        }
        if ($profileId === 'sim_profile') {
            throw new \RuntimeException('SIMULATED: Zernio sandbox profile provision — nothing created on the gateway.');
        }
        if ($profileId === '') {
            throw new \RuntimeException('Zernio refused profile provisioning: ' . (ThirdPartyGateway::lastConnectFailure() ?? 'gateway refused'));
        }
        $log('[Worker] Zernio profile provisioned for user #' . $ownerId . ' (' . $journey . ($clientId !== null ? ', client #' . $clientId : '') . ').');
    }

    private static function handleTrackingRoutingEnable(array $payload, callable $log): void
    {
        require_once __DIR__ . '/server_tracking.php';
        require_once __DIR__ . '/audit_log.php';
        $userId = (int)($payload['user_id'] ?? 0);
        if ($userId <= 0) {
            throw new \RuntimeException('tracking_routing_enable payload missing user_id.');
        }
        $report = ServerTrackingEngine::enableAdAccountRouting($userId);
        if (!empty($report['simulated'])) {
            throw new \RuntimeException('SIMULATED: ad-account routing held — no live Zernio key (nothing turned on; job retained for --retry-failed).');
        }
        if (empty($report['success'])) {
            throw new \RuntimeException('Routing enable failed: ' . implode(' · ', (array)($report['errors'] ?? [])));
        }
        audit_write('user', $userId, $userId, 'tracking_routing_enabled', 'user', $userId, [
            'turned_on' => (array)($report['turned_on'] ?? []),
            'skipped' => (array)($report['skipped'] ?? []),
        ]);
        $log('[Worker] Tracking routing enabled for user ' . $userId . ': ' . ((string)($report['message'] ?? '') ?: 'done') . '.');
    }

    /**
     * zernio_create_managed_onboarding → POST /v2/ads/managed-onboardings
     * (worker-only). Profile resolved from the queue owner; body rebuilt
     * through the spec builder (invalid input consumes the job audited,
     * simulating nothing). Simulated answers HELD — no application is
     * ever claimed submitted offline.
     */
    private static function handleZernioCreateManagedOnboarding(array $payload, callable $log): void
    {
        require_once __DIR__ . '/audit_log.php';
        $userId = (int)($payload['user_id'] ?? 0);
        $in = is_array($payload['onboarding'] ?? null) ? $payload['onboarding'] : [];
        if ($userId <= 0) {
            throw new \RuntimeException('zernio_create_managed_onboarding payload missing user_id.');
        }
        $profileId = ThirdPartyGateway::userZernioProfileId($userId, 'ads');
        if ($profileId === '' || $profileId === 'sim_profile') {
            throw new \RuntimeException('SIMULATED: managed onboarding held — no live Zernio profile (job retained for --retry-failed).');
        }
        try {
            $body = ThirdPartyGateway::buildManagedOnboardingBody($in, $profileId);
        } catch (\InvalidArgumentException $e) {
            $log('[Worker] Managed onboarding refused (invalid input): ' . $e->getMessage());
            audit_write('user', $userId, $userId, 'managed_onboarding_refused', 'managed_account', null, ['reason' => $e->getMessage()]);
            return;
        }
        $res = ThirdPartyGateway::createManagedOnboarding($body);
        if (!empty($res['data']['simulated'])) {
            throw new \RuntimeException('SIMULATED: managed onboarding held — no live Zernio key (job retained for --retry-failed, nothing submitted).');
        }
        if (empty($res['success'])) {
            throw new \RuntimeException('Managed onboarding refused by Zernio: ' . ThirdPartyGateway::describeFailure('zernio', $res));
        }
        $enrollmentId = (string)($res['data']['enrollment']['id'] ?? ($res['data']['id'] ?? ''));
        audit_write('user', $userId, $userId, 'managed_onboarding_created', 'managed_account', $enrollmentId ?: null, [
            'platform' => $body['platform'], 'legal_name' => $body['legalName'],
        ]);
        $log("[Worker] Managed onboarding submitted for {$body['platform']} (enrollment {$enrollmentId}).");
    }

    /** post.published / post.platform.published → flip the local row to published. */
    private static function applyWebhookPostPublished(array $object, callable $log): string
    {
        $postId = trim((string)($object['id'] ?? ''));
        if ($postId === '') {
            return 'no post id in payload';
        }
        $row = db()->fetchOne(
            "SELECT id, user_id, status FROM scheduled_posts WHERE gateway_post_id = ? LIMIT 1",
            [$postId]
        );
        if (!$row) {
            return 'post not managed by Adsbooster';
        }
        if ((string)$row['status'] === 'published') {
            return 'row already published';
        }
        // The gateway (or the platform, via post.platform.*) says published —
        // that is provider truth and syncs over the local pipeline state.
        db()->update('scheduled_posts', [
            'status'        => 'published',
            'publish_error' => null,
            'updated_at'    => date('Y-m-d H:i:s'),
        ], 'id = ?', [(int)$row['id']]);
        $log("[Worker] Webhook: post #{$row['id']} marked published from {$row['status']} (gateway {$postId}).");
        return "row #{$row['id']} {$row['status']} → published";
    }

    /** post.failed / post.platform.failed → record the platform reason. */
    private static function applyWebhookPostFailed(array $object, string $reason, callable $log): string
    {
        $postId = trim((string)($object['id'] ?? ''));
        if ($postId === '') {
            return 'no post id in payload';
        }
        $row = db()->fetchOne(
            "SELECT id, status FROM scheduled_posts WHERE gateway_post_id = ? LIMIT 1",
            [$postId]
        );
        if (!$row) {
            return 'post not managed by Adsbooster';
        }
        if ((string)$row['status'] === 'published') {
            // Never un-publish a confirmed row on a late failure event for an
            // earlier attempt — the worker's confirmed state wins.
            return 'row already published; late failure event ignored';
        }
        db()->update('scheduled_posts', [
            'status'        => 'failed',
            'publish_error' => mb_substr($reason, 0, 1000),
            'updated_at'    => date('Y-m-d H:i:s'),
        ], 'id = ?', [(int)$row['id']]);
        $log("[Worker] Webhook: post #{$row['id']} marked failed ({$reason}).");
        return "row #{$row['id']} → failed ({$reason})";
    }

    /** post.platform.deleted → tell the owner their live post was removed. */
    private static function applyWebhookPostDeleted(array $object, callable $log): string
    {
        $postId = trim((string)($object['id'] ?? ''));
        if ($postId === '') {
            return 'no post id in payload';
        }
        $row = db()->fetchOne(
            "SELECT id, user_id, platform FROM scheduled_posts WHERE gateway_post_id = ? LIMIT 1",
            [$postId]
        );
        if (!$row) {
            return 'post not managed by Adsbooster';
        }
        try {
            require_once __DIR__ . '/notifier.php';
            Notifier::user(
                (int)$row['user_id'],
                'post_deleted_on_platform',
                [
                    'platform' => (string)$row['platform'],
                    'post_id'  => (int)$row['id'],
                    'time'     => date('c'),
                ]
            );
        } catch (\Throwable $mailErr) {
            error_log('Webhook deletion notification failed: ' . $mailErr->getMessage());
        }
        $log("[Worker] Webhook: post #{$row['id']} was deleted on the platform — owner notified.");
        return "row #{$row['id']} deleted on platform; owner notified";
    }

    /** account.connected/disconnected/recovered/restricted → connection status sync. */
    private static function applyWebhookAccountStatus(string $type, array $object, callable $log): string
    {
        $accountId = trim((string)($object['id'] ?? ($object['accountId'] ?? '')));
        if ($accountId === '') {
            return 'no account id in payload';
        }
        $newStatus = match ($type) {
            'account.connected', 'account.recovered' => 'connected',
            'account.disconnected'                   => 'expired',
            'account.restricted'                     => 'error',
            default                                  => null,
        };
        if ($newStatus === null) {
            return 'unmapped account status';
        }
        $rows = db()->fetchAll(
            "SELECT id, user_id, status, platform_name FROM connected_accounts WHERE external_account_id = ?",
            [$accountId]
        );
        if ($rows === []) {
            return 'account not connected in Adsbooster';
        }
        $changed = 0;
        foreach ($rows as $row) {
            if ((string)$row['status'] === $newStatus) {
                continue;
            }
            db()->update('connected_accounts', ['status' => $newStatus], 'id = ?', [(int)$row['id']]);
            $changed++;
            $log("[Worker] Webhook: connected account {$accountId} ({$row['platform_name']}) {$row['status']} → {$newStatus}.");
        }
        return $changed > 0 ? "{$changed} connection row(s) → {$newStatus}" : 'rows already in target status';
    }

    // ------------------------------------------------------------------
    //  Internals
    // ------------------------------------------------------------------

    /**
     * Retry with exponential backoff, or terminate with an honest error log
     * and a user notification.
     *
     * @return int 1 when the job was recorded failed/backed-off.
     */
    private static function failJob(array $job, \Throwable $e, callable $log): int
    {
        $jobId = (int)$job['id'];
        $attempts = (int)$job['attempts'] + 1;
        $maxAttempts = (int)$job['max_attempts'];
        $message = mb_substr($e->getMessage(), 0, 900);

        if ($attempts >= $maxAttempts
            || str_starts_with($message, 'SIMULATED:')
            || self::isPermanentFailure($message)) {
            // Terminal failure: retries exhausted, a sandbox hold that only a
            // live key / retryFailed() can clear, or a condition retrying can
            // never fix (missing/removed connected account, ownership and
            // payload validation refusals). Permanent failures stay visibly
            // actionable and remain re-queueable via --retry-failed once the
            // user reconnects the account — but they must not burn five
            // pointless backoff cycles first.
            db()->update('async_job_queue', [
                'status'       => 'failed',
                'attempts'     => $attempts,
                'error_log'    => $message,
                'processed_at' => date('Y-m-d H:i:s'),
                'retry_after'  => null,
            ], 'id = ?', [$jobId]);
            $log("[Worker] Job #{$jobId} FAILED (terminal, attempt {$attempts}/{$maxAttempts}): {$message}");
            self::notifyFailure((int)$job['user_id'], (string)$job['job_type'], $message);
            return 1;
        }

        // Exponential backoff: 30s, 60s, 120s, 240s, ... capped at 1h.
        // retry_after mirrors scheduled_at (§6) so the next-attempt instant
        // is queryable without parsing the scheduling column semantics.
        // A provider Retry-After (429) captured during this attempt always
        // wins over the guess — retrying earlier than the provider allows
        // just earns another 429.
        $delay = min(self::BACKOFF_MAX_SECONDS, self::BACKOFF_BASE_SECONDS * (2 ** $attempts));
        $providerDelay = ThirdPartyGateway::$lastRetryAfterSeconds ?? null;
        if ($providerDelay !== null && $providerDelay > 0) {
            $delay = min(86400, max($delay, $providerDelay));
        }
        $retryAt = date('Y-m-d H:i:s', time() + $delay);
        db()->update('async_job_queue', [
            'status'       => 'pending',
            'attempts'     => $attempts,
            'error_log'    => $message,
            'scheduled_at' => $retryAt,
            'retry_after'  => $retryAt,
        ], 'id = ?', [$jobId]);
        $log("[Worker] Job #{$jobId} retry scheduled in {$delay}s (attempt {$attempts}/{$maxAttempts}): {$message}");
        return 1;
    }

    /**
     * Failures that retrying can never fix (missing/removed connected
     * account, wrong channel, ownership or payload validation refusals).
     * They are recorded as terminal `failed` — still re-queueable with
     * --retry-failed once the user reconnects — instead of burning the
     * full exponential-backoff budget on an error that will never change.
     *
     * Deliberately conservative: transient conditions (network, rate limit,
     * 5xx, sandbox holds) are NOT listed and keep retrying normally.
     */
    private static function isPermanentFailure(string $message): bool
    {
        $markers = [
            'No connected Zernio account was found',
            'is not an organic publishing channel',
            'is no longer connected to this user',
            'The stored Zernio account is no longer available',
            'No verified Zernio account is assigned',
            'A campaign owner is required',
            'Invalid scheduled time format.',
        ];
        foreach ($markers as $marker) {
            if ($marker !== '' && str_contains($message, $marker)) {
                return true;
            }
        }
        return false;
    }

    private static function notifyFailure(int $userId, string $jobType, string $message): void
    {
        try {
            db()->insert('notifications', [
                'user_id'    => $userId,
                'title'      => 'Background job failed',
                'body'       => 'Your ' . str_replace('_', ' ', $jobType) . ' job could not be completed: ' . mb_substr($message, 0, 300),
                'type'       => 'system',
                'is_read'    => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            error_log('AsyncQueue notification insert failed: ' . $e->getMessage());
        }
    }

    /**
     * Worker heartbeat — the liveness signal the status page and admin
     * surface read. Written on every processBatch pass (even an idle one),
     * so a stale heartbeat means the worker is NOT running and scheduled
     * publishing is silently down (the exact failure that hides behind a
     * green status page).
     */
    public static function heartbeat(array $stats): void
    {
        try {
            $payload = json_encode([
                'ts'        => time(),
                'iso'       => date('c'),
                'claimed'   => (int)($stats['claimed'] ?? 0),
                'completed' => (int)($stats['completed'] ?? 0),
                'failed'    => (int)($stats['failed'] ?? 0),
            ]);
            db()->query(
                "INSERT INTO site_settings (setting_key, setting_value) VALUES ('queue_worker_heartbeat', ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                [$payload]
            );
        } catch (\Throwable $e) {
            error_log('AsyncQueue heartbeat failed: ' . $e->getMessage());
        }
    }

    /** Parse the stored heartbeat; null when never written. */
    public static function lastHeartbeat(): ?array
    {
        try {
            $row = db()->fetchOne("SELECT setting_value FROM site_settings WHERE setting_key = 'queue_worker_heartbeat'");
            $data = json_decode((string)($row['setting_value'] ?? ''), true);
            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Operator alert for a dead-letter pile-up: when terminal failures in
     * the last 24 h cross the threshold, notify every admin ONCE per hour
     * (deduped through site_settings — a hundred failed jobs must not mean
     * a hundred emails).
     */
    public static function maybeAlertFailurePileUp(): void
    {
        try {
            $sentAt = (string)(db()->fetchOne(
                "SELECT setting_value FROM site_settings WHERE setting_key = 'job_failure_alert_sent_at'"
            )['setting_value'] ?? '');
            if ($sentAt !== '' && (time() - (int)strtotime($sentAt)) < 3600) {
                return; // one alert per hour
            }
            $stats = db()->fetchOne(
                "SELECT COUNT(*) AS failed_24h, COUNT(DISTINCT job_type) AS types
                   FROM async_job_queue
                  WHERE status = 'failed' AND processed_at >= (NOW() - INTERVAL 24 HOUR)"
            );
            $failed24h = (int)($stats['failed_24h'] ?? 0);
            if ($failed24h < 25) {
                return;
            }
            $admins = db()->fetchAll("SELECT id FROM users WHERE role IN ('superadmin','admin')");
            foreach ($admins as $admin) {
                try {
                    db()->insert('notifications', [
                        'user_id'    => (int)$admin['id'],
                        'title'      => 'Background job failure pile-up',
                        'body'       => "{$failed24h} background jobs terminal-failed in the last 24 hours across {$stats['types']} job type(s). Inspect the failed jobs (Worker → retry-failed) and check the gateway status.",
                        'type'       => 'system',
                        'is_read'    => 0,
                        'created_at' => date('Y-m-d H:i:s'),
                    ]);
                } catch (\Throwable $e) {
                    error_log('failure pile-up notification failed: ' . $e->getMessage());
                }
            }
            db()->query(
                "INSERT INTO site_settings (setting_key, setting_value) VALUES ('job_failure_alert_sent_at', ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)",
                [date('Y-m-d H:i:s')]
            );
            error_log("AsyncQueue: failure pile-up alert sent ({$failed24h} terminal failures in 24h).");
        } catch (\Throwable $e) {
            error_log('AsyncQueue failure alert check failed: ' . $e->getMessage());
        }
    }

    /** Requeue jobs stuck in 'processing' from a crashed worker. */
    private static function reclaimStaleProcessing(callable $log): void
    {
        try {
            $n = db()->update(
                'async_job_queue',
                [
                    'status'     => 'pending',
                    'error_log'  => 'Reclaimed: worker died mid-execution (stale lock)',
                ],
                "status = 'processing' AND last_attempt_at < ?",
                [date('Y-m-d H:i:s', time() - self::STALE_PROCESSING_SECONDS)]
            );
            if ($n > 0) {
                $log("[Worker] Reclaimed {$n} stale 'processing' job(s).");
            }
        } catch (\Throwable $e) {
            error_log('AsyncQueue stale reclaim failed: ' . $e->getMessage());
        }
    }
}

/**
 * Handler-level signal: put this job back to sleep until a specific time
 * without burning a retry attempt or recording a failure. Thrown when the
 * owning record was rescheduled after the job was queued.
 */
class AsyncJobDeferred extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $resumeAt
    ) {
        parent::__construct($message);
    }
}
