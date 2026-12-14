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
        $amount = round((float)($params['bounty_amount'] ?? 100.00), 2);
        if (!is_finite($amount) || $amount <= 0) {
            throw new \InvalidArgumentException('Bounty amount must be greater than zero.');
        }
        $feePct = 10.00;
        $totalEscrow = $amount; // held in escrow from brand

        db()->beginTransaction();
        try {
            $escrowDebit = credit_units_to_ngn($amount);
            $debited = db()->query(
                'UPDATE users
                    SET ad_credits = COALESCE(ad_credits, 0) - ?
                  WHERE id = ? AND COALESCE(ad_credits, 0) >= ?',
                [$escrowDebit, $brandUserId, $escrowDebit]
            )->rowCount();
            if ($debited !== 1) {
                throw new \DomainException('Insufficient ad-credit balance to fund this bounty.');
            }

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
            db()->commit();
            return $bountyId;
        } catch (\Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Creator Claims Bounty
     */
    public static function claimBounty(int $creatorUserId, int $bountyId): bool
    {
        return db()->update('creator_bounties', [
            'claimed_creator_id' => $creatorUserId,
            'status' => 'in_progress'
        ], "id = ? AND status = 'open' AND claimed_creator_id IS NULL", [$bountyId]) === 1;
    }

    /**
     * Creator Submits Video Draft (With Automated Compliance Checks)
     *
     * NO-FABRICATION RULE: this is not an AI scan. The checks record that an
     * HTTPS link was submitted and whether its URL/notes mention a vertical
     * format. The remote media is not fetched or inspected. A hardcoded
     * "98/100 Verified Ready for Ad Spend" used to be stored here and shown
     * as an AI verdict; the record now leaves review to the brand.
     */
    public static function submitDraft(int $creatorUserId, int $bountyId, string $videoUrl, string $notes): array
    {
        $videoUrl = trim($videoUrl);
        $parts = parse_url($videoUrl);
        if ($videoUrl === '' || !filter_var($videoUrl, FILTER_VALIDATE_URL)
            || !is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        ) {
            throw new \InvalidArgumentException('Submit a valid HTTPS link to your video draft.');
        }
        $checks = [
            'asset_submitted'     => $videoUrl !== '',
            'asset_locally_stored' => false,
            'vertical_format_declared' => (bool)preg_match('~(vertical|9x16|9_16|reel|story)~i', $videoUrl . ' ' . $notes),
            'human_review'        => 'Pending — the brand reviews the draft before escrow release',
        ];

        db()->beginTransaction();
        try {
            $bounty = db()->fetchOne(
                'SELECT status, claimed_creator_id FROM creator_bounties WHERE id = ? FOR UPDATE',
                [$bountyId]
            );
            if (!$bounty || (int)$bounty['claimed_creator_id'] !== $creatorUserId || $bounty['status'] !== 'in_progress') {
                throw new \DomainException('Only the creator who claimed an in-progress bounty can submit a draft.');
            }

            $subId = db()->insert('creator_bounty_submissions', [
                'bounty_id' => $bountyId,
                'creator_user_id' => $creatorUserId,
                'video_url' => $videoUrl,
                'thumbnail_url' => null,
                'submission_notes' => $notes,
                'ai_compliance_score' => null,
                'ai_compliance_report' => json_encode([
                    'scan_type' => 'deterministic_checks',
                    'checks' => $checks,
                    'verdict' => 'Pending brand review — no automated score is issued',
                ]),
                'review_status' => 'pending_review'
            ]);

            $updated = db()->update(
                'creator_bounties',
                ['status' => 'draft_submitted'],
                "id = ? AND claimed_creator_id = ? AND status = 'in_progress'",
                [$bountyId, $creatorUserId]
            );
            if ($updated !== 1) {
                throw new \DomainException('The bounty changed before the draft could be submitted.');
            }
            db()->commit();
        } catch (\Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
            }
            throw $e;
        }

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

        $bountyAmount = (float)$bounty['bounty_amount'];
        $platformFee = $bountyAmount * 0.10;
        $netCreatorPayout = $bountyAmount - $platformFee;

        db()->beginTransaction();
        try {
            $locked = db()->fetchOne(
                "SELECT brand_user_id, claimed_creator_id, status, escrow_status
                   FROM creator_bounties WHERE id = ? FOR UPDATE",
                [$bountyId]
            );
            if (!$locked || (int)$locked['brand_user_id'] !== $brandUserId) {
                throw new \DomainException("Bounty not found or unauthorized");
            }
            if ($locked['escrow_status'] !== 'funded') {
                throw new \DomainException("Escrow already released for this bounty");
            }
            $sub = db()->fetchOne(
                "SELECT id, creator_user_id, review_status FROM creator_bounty_submissions
                  WHERE id = ? AND bounty_id = ?",
                [$submissionId, $bountyId]
            );
            if (!$sub) {
                throw new Exception("Submission not found");
            }
            if ($locked['status'] !== 'draft_submitted' || empty($locked['claimed_creator_id'])) {
                throw new \DomainException("Bounty has no pending creator submission");
            }
            $creatorId = (int)$locked['claimed_creator_id'];
            if ((int)$sub['creator_user_id'] !== $creatorId || $sub['review_status'] !== 'pending_review') {
                throw new \DomainException("Submission not found or not pending review");
            }

            $credited = db()->query(
                "UPDATE users SET ad_credits = ad_credits + ? WHERE id = ?",
                [credit_units_to_ngn($netCreatorPayout), $creatorId]
            )->rowCount();
            if ($credited !== 1) {
                throw new \RuntimeException('Creator wallet could not be credited.');
            }

            $submissionUpdated = db()->update('creator_bounty_submissions', [
                'review_status' => 'approved',
                'reviewed_at' => date('Y-m-d H:i:s')
            ], "id = ? AND bounty_id = ? AND creator_user_id = ? AND review_status = 'pending_review'",
                [$submissionId, $bountyId, $creatorId]);
            if ($submissionUpdated !== 1) {
                throw new \RuntimeException('Submission changed before approval could be recorded.');
            }

            $bountyUpdated = db()->update('creator_bounties', [
                'status' => 'completed',
                'escrow_status' => 'released_to_creator'
            ], "id = ? AND brand_user_id = ? AND status = 'draft_submitted' AND escrow_status = 'funded'",
                [$bountyId, $brandUserId]);
            if ($bountyUpdated !== 1) {
                throw new \RuntimeException('Bounty changed before escrow could be released.');
            }

            db()->commit();
        } catch (\Throwable $e) {
            if (db()->inTransaction()) {
                db()->rollBack();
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
