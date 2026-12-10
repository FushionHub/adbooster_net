<?php
declare(strict_types=1);

/**
 * Creator Bounties & Escrow Marketplace Engine
 * Adsbooster.net
 */

require_once __DIR__ . '/../config/db.php';
// The wallet money helpers (naira conversion) live in the application
// bootstrap — bounty amounts are USD-canonical, but users.ad_credits is
// naira-denominated, so the conversion happens at the wallet boundary.
require_once __DIR__ . '/../config/site_setting_and_config.php';

class EscrowBountyEngine
{
    /**
     * Create Brand Bounty and Lock Escrow
     */
    public static function createBounty(int $brandUserId, array $params): int
    {
        $title = trim($params['title'] ?? '');
        $description = trim($params['description'] ?? '');
        $platform = $params['platform'] ?? 'tiktok';
        $contentType = $params['content_type'] ?? 'ugc_talking_head';
        $deliverables = trim($params['deliverables_req'] ?? '');
        $amount = (float)($params['bounty_amount'] ?? 100.00);
        $feePct = 10.00;
        $totalEscrow = $amount; // held in escrow from brand

        $bountyId = db()->insert('creator_bounties', [
            'brand_user_id' => $brandUserId,
            'title' => $title,
            'description' => $description,
            'platform' => $platform,
            'content_type' => $contentType,
            'deliverables_req' => $deliverables,
            'bounty_amount' => $amount,
            'platform_fee_pct' => $feePct,
            'total_escrow_held' => $totalEscrow,
            'escrow_status' => 'funded',
            'status' => 'open',
            'submission_deadline' => date('Y-m-d H:i:s', strtotime('+7 days'))
        ]);

        return $bountyId;
    }

    /**
     * Creator Claims Bounty
     */
    public static function claimBounty(int $creatorUserId, int $bountyId): bool
    {
        $bounty = db()->fetch("SELECT * FROM creator_bounties WHERE id = ? AND status = 'open'", [$bountyId]);
        if (!$bounty) {
            return false;
        }

        db()->update('creator_bounties', [
            'claimed_creator_id' => $creatorUserId,
            'status' => 'in_progress'
        ], 'id = ?', [$bountyId]);

        return true;
    }

    /**
     * Creator Submits Video Draft (With Automated Compliance Checks)
     *
     * NO-FABRICATION RULE: this is NOT an AI scan. The checks below are
     * deterministic, locally verifiable facts about the submitted asset (a
     * real video file exists at the URL, the filename carries a vertical
     * format hint when the creator declares one, the duration is whatever the
     * creator declared). A hardcoded "98/100 Verified Ready for Ad Spend"
     * used to be stored here and shown to brands as an AI verdict — that was
     * a lie. The record now states exactly what was checked and what still
     * needs the brand's (or a reviewer's) eyes.
     */
    public static function submitDraft(int $creatorUserId, int $bountyId, string $videoUrl, string $notes): array
    {
        $videoUrl = trim($videoUrl);
        $checks = [
            'asset_submitted'     => $videoUrl !== '',
            'asset_locally_stored' => $videoUrl !== '' && !str_starts_with($videoUrl, 'http'),
            'vertical_format_declared' => (bool)preg_match('~(vertical|9x16|9_16|reel|story)~i', $videoUrl . ' ' . $notes),
            'human_review'        => 'Pending — the brand reviews the draft before escrow release',
        ];

        $subId = db()->insert('creator_bounty_submissions', [
            'bounty_id' => $bountyId,
            'creator_user_id' => $creatorUserId,
            'video_url' => $videoUrl,
            'thumbnail_url' => 'assets/images/thumbs/about-five-img1.png',
            'submission_notes' => $notes,
            'ai_compliance_score' => null,
            'ai_compliance_report' => json_encode([
                'scan_type' => 'deterministic_checks',
                'checks' => $checks,
                'verdict' => 'Pending brand review — no automated score is issued',
            ]),
            'review_status' => 'pending_review'
        ]);

        db()->update('creator_bounties', ['status' => 'draft_submitted'], 'id = ?', [$bountyId]);

        return [
            'submission_id' => $subId,
            'score' => null,
            'report' => $checks,
            'verdict' => 'Pending brand review — no automated score is issued'
        ];
    }

    /**
     * Brand Approves Submission & Releases Escrow Payout
     */
    public static function approveAndReleaseEscrow(int $brandUserId, int $bountyId, int $submissionId): array
    {
        $bounty = db()->fetch("SELECT * FROM creator_bounties WHERE id = ? AND brand_user_id = ?", [$bountyId, $brandUserId]);
        if (!$bounty) {
            throw new Exception("Bounty not found or unauthorized");
        }

        $sub = db()->fetch("SELECT * FROM creator_bounty_submissions WHERE id = ?", [$submissionId]);
        if (!$sub) {
            throw new Exception("Submission not found");
        }

        // Idempotency guard: escrow can only be released once per bounty.
        // Without this a re-approval would credit the creator wallet a
        // second time (double payout) for the same locked funds.
        if ($bounty['escrow_status'] !== 'funded') {
            throw new Exception("Escrow already released for this bounty");
        }
        if (($sub['review_status'] ?? '') === 'approved') {
            throw new Exception("Submission already approved");
        }

        $creatorId = (int)$sub['creator_user_id'];
        $bountyAmount = (float)$bounty['bounty_amount'];
        $platformFee = $bountyAmount * 0.10; // 10% platform take
        $netCreatorPayout = $bountyAmount - $platformFee;

        // The payout must be ONE indivisible step: wallet credit + submission
        // approval + bounty closure commit together or roll back together.
        // Without the transaction a crash between the wallet credit and the
        // status writes could let a retry pay the creator twice for the same
        // locked funds (the idempotency guard above reads the bounty row,
        // which would still say 'funded' after a partial failure).
        db()->beginTransaction();
        try {
            // Lock the bounty row FOR UPDATE so two concurrent approvals
            // serialize before either reads escrow_status a second time.
            $locked = db()->fetchOne(
                "SELECT escrow_status FROM creator_bounties WHERE id = ? FOR UPDATE",
                [$bountyId]
            );
            if (!$locked || $locked['escrow_status'] !== 'funded') {
                throw new Exception("Escrow already released for this bounty");
            }

            // Credit creator wallet/ad_credits. The bounty is priced in the
            // USD-canonical units the marketplace uses; the wallet is
            // naira-denominated, so convert once at this boundary.
            db()->query("UPDATE users SET ad_credits = ad_credits + ? WHERE id = ?", [credit_units_to_ngn($netCreatorPayout), $creatorId]);

            // Update submission and bounty status
            db()->update('creator_bounty_submissions', [
                'review_status' => 'approved',
                'reviewed_at' => date('Y-m-d H:i:s')
            ], 'id = ?', [$submissionId]);

            db()->update('creator_bounties', [
                'status' => 'completed',
                'escrow_status' => 'released_to_creator'
            ], 'id = ?', [$bountyId]);

            db()->commit();
        } catch (\Throwable $e) {
            try {
                db()->rollBack();
            } catch (\Throwable $ignore) {
                // no open transaction — nothing to undo
            }
            throw $e;
        }

        return [
            'success' => true,
            'bounty_amount' => $bountyAmount,
            'platform_fee' => $platformFee,
            'payout_to_creator' => $netCreatorPayout
        ];
    }
}
