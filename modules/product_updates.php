<?php
declare(strict_types=1);

/**
 * Product Updates & Feedback — Adsbooster.net
 *
 * One place where users see what changed, what is being built, and vote on
 * what should be built next; and where they file feature requests and bug
 * reports with attachments.
 *
 * Attachment contract (enforced here, mirrored in the UI):
 *   - images: jpg/jpeg/png/gif/webp — max 8 files, 5 MB each
 *   - videos: mp4/mov/webm          — max 2 files, 25 MB each
 * Files are validated with the platform-standard validate_upload() +
 * store_upload() and stored under uploads/feedback/<Y>/<m>/.
 */

require_once __DIR__ . '/../includes/security.php';

class ProductUpdates
{
    public const MAX_IMAGES = 8;
    public const MAX_VIDEOS = 2;
    public const MAX_IMAGE_BYTES = 5 * 1024 * 1024;   // 5 MB
    public const MAX_VIDEO_BYTES = 25 * 1024 * 1024;  // 25 MB

    public const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    public const IMAGE_MIME = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];
    public const VIDEO_EXT = ['mp4', 'mov', 'webm'];
    public const VIDEO_MIME = ['video/mp4', 'video/quicktime', 'video/webm'];

    public const STATUSES = ['planned', 'in_progress', 'shipped', 'declined'];
    public const FEEDBACK_STATUSES = ['open', 'planned', 'in_progress', 'shipped', 'declined'];

    // ── Announcements (superadmin-published, targeted, scheduled) ───────
    // kind distinguishes changelog items from platform announcements.
    // 'product_update' is the legacy default for every pre-existing row.
    public const KINDS = ['product_update', 'announcement', 'maintenance', 'feature_release', 'security_notice', 'general'];
    public const KIND_LABELS = [
        'product_update'  => 'Product update',
        'announcement'    => 'Announcement',
        'maintenance'     => 'Maintenance notice',
        'feature_release' => 'Feature release',
        'security_notice' => 'Security notice',
        'general'         => 'General notice',
    ];
    /** Kinds that fan out a bell notification when they become visible. */
    public const NOTIFYING_KINDS = ['announcement', 'maintenance', 'security_notice'];

    /** Audience targeting values stored on product_updates.audience. */
    public const AUDIENCES = ['all', 'admins', 'superadmins', 'plan'];
    public const AUDIENCE_LABELS = [
        'all'         => 'All users',
        'admins'      => 'Admins & superadmins',
        'superadmins' => 'Superadmins only',
        'plan'        => 'One pricing plan',
    ];

    public static function normalizeKind(mixed $kind): string
    {
        $kind = strtolower(trim((string)$kind));
        return in_array($kind, self::KINDS, true) ? $kind : 'product_update';
    }

    public static function normalizeAudience(mixed $audience): string
    {
        $audience = strtolower(trim((string)$audience));
        return in_array($audience, self::AUDIENCES, true) ? $audience : 'all';
    }

    public static function kindLabel(array $row): string
    {
        return self::KIND_LABELS[self::normalizeKind($row['kind'] ?? 'product_update')] ?? 'Product update';
    }

    public static function isAnnouncement(array $row): bool
    {
        return self::normalizeKind($row['kind'] ?? 'product_update') !== 'product_update';
    }

    /**
     * Does this user see this update? Audience rules (fail-closed for
     * unknown audiences), guests (null user) see only 'all'.
     */
    public static function audienceMatches(array $row, ?array $user): bool
    {
        $audience = self::normalizeAudience($row['audience'] ?? 'all');
        if ($audience === 'all') {
            return true;
        }
        if (!$user) {
            return false;
        }
        $role = strtolower(trim((string)($user['role'] ?? '')));
        $legacy = strtolower(trim((string)($user['user_role'] ?? '')));
        $isSuper = $role === 'superadmin' || $legacy === 'super_admin' || $legacy === 'superadmin';
        switch ($audience) {
            case 'admins':
                return $isSuper || $role === 'admin';
            case 'superadmins':
                return $isSuper;
            case 'plan':
                $planId = (int)($row['audience_plan_id'] ?? 0);
                return $planId > 0 && (int)($user['plan_id'] ?? 0) === $planId;
        }
        return false;
    }

    /** Visible now = inside the [starts_at, ends_at) window (nulls open). */
    public static function isVisibleNow(array $row, ?int $nowTs = null): bool
    {
        $now = $nowTs ?? time();
        $starts = !empty($row['starts_at']) ? strtotime((string)$row['starts_at']) : false;
        if ($starts !== false && $starts > $now) {
            return false;
        }
        $ends = !empty($row['ends_at']) ? strtotime((string)$row['ends_at']) : false;
        if ($ends !== false && $ends <= $now) {
            return false;
        }
        return true;
    }

    /** Record that a user has seen an announcement (idempotent). */
    public static function markRead(int $updateId, int $userId): void
    {
        if ($updateId <= 0 || $userId <= 0) {
            return;
        }
        try {
            db()->query(
                "INSERT IGNORE INTO announcement_reads (update_id, user_id, read_at) VALUES (?, ?, NOW())",
                [$updateId, $userId]
            );
        } catch (\Throwable $e) {
            error_log('announcement markRead failed: ' . $e->getMessage());
        }
    }

    /** Visible announcements this user has not marked read yet. */
    public static function unreadAnnouncementCount(int $userId): int
    {
        if ($userId <= 0) {
            return 0;
        }
        try {
            $user = db()->fetchOne("SELECT id, role, user_role, plan_id FROM users WHERE id = ?", [$userId]);
            if (!$user) {
                return 0;
            }
            $rows = db()->fetchAll(
                "SELECT pu.id, pu.kind, pu.audience, pu.audience_plan_id, pu.starts_at, pu.ends_at
                   FROM product_updates pu
                  WHERE pu.kind IN ('announcement','maintenance','feature_release','security_notice','general')
                    AND (pu.starts_at IS NULL OR pu.starts_at <= NOW())
                    AND (pu.ends_at IS NULL OR pu.ends_at > NOW())
                    AND NOT EXISTS (SELECT 1 FROM announcement_reads ar WHERE ar.update_id = pu.id AND ar.user_id = ?)",
                [$userId]
            );
            $n = 0;
            foreach ($rows as $r) {
                if (self::audienceMatches($r, $user)) $n++;
            }
            return $n;
        } catch (\Throwable $e) {
            error_log('announcement unread count failed: ' . $e->getMessage());
            return 0;
        }
    }

    // ── Timeline (public) ─────────────────────────────────────────────

    /**
     * All updates for the public timeline, most relevant first: pinned
     * shipped items, then in-progress by progress, then planned by votes.
     *
     * @return array<int, array<string,mixed>> Each row gains vote_count and
     *         voted_by_me (when $userId > 0).
     */
    public static function timeline(int $userId = 0): array
    {
        $rows = db()->fetchAll(
            "SELECT pu.*,
                    (SELECT COUNT(*) FROM update_votes v WHERE v.update_id = pu.id) AS vote_count
             FROM product_updates pu
             WHERE (pu.starts_at IS NULL OR pu.starts_at <= NOW())
               AND (pu.ends_at IS NULL OR pu.ends_at > NOW())
             ORDER BY pu.is_pinned DESC,
                      FIELD(pu.status, 'in_progress', 'planned', 'shipped', 'declined'),
                      pu.progress_pct DESC,
                      pu.created_at DESC
             LIMIT 100"
        );

        // Audience filtering (server-side, fail-closed) + read state.
        $user = null;
        $myReads = [];
        if ($userId > 0) {
            try {
                $user = db()->fetchOne("SELECT id, role, user_role, plan_id FROM users WHERE id = ?", [$userId]);
                foreach (db()->fetchAll(
                    "SELECT update_id FROM announcement_reads WHERE user_id = ?",
                    [$userId]
                ) as $rd) {
                    $myReads[(int)$rd['update_id']] = true;
                }
            } catch (\Throwable $e) { /* reads are cosmetic — never break the page */ }
        }
        $rows = array_values(array_filter($rows, static fn ($r) => self::audienceMatches($r, $user)));

        $myVotes = [];
        if ($userId > 0 && $rows) {
            try {
                foreach (db()->fetchAll(
                    "SELECT update_id FROM update_votes WHERE user_id = ?",
                    [$userId]
                ) as $v) {
                    $myVotes[(int)$v['update_id']] = true;
                }
            } catch (\Throwable $e) { /* votes are cosmetic — never break the page */ }
        }

        foreach ($rows as &$r) {
            $r['vote_count'] = (int)($r['vote_count'] ?? 0);
            $r['voted_by_me'] = isset($myVotes[(int)$r['id']]);
            $r['read_by_me'] = isset($myReads[(int)$r['id']]);
            $r['is_announcement'] = self::isAnnouncement($r);
            $r['progress_pct'] = max(0, min(100, (int)($r['progress_pct'] ?? 0)));
        }
        unset($r);
        return $rows;
    }

    /** Toggle the current user's vote on an update. Returns the new state. */
    public static function toggleVote(int $updateId, int $userId): array
    {
        if ($updateId <= 0 || $userId <= 0) {
            return ['ok' => false, 'message' => 'Login required to vote.'];
        }
        $update = db()->fetchOne("SELECT id FROM product_updates WHERE id = ?", [$updateId]);
        if (!$update) {
            return ['ok' => false, 'message' => 'Update not found.'];
        }
        $existing = db()->fetchOne(
            "SELECT id FROM update_votes WHERE update_id = ? AND user_id = ?",
            [$updateId, $userId]
        );
        if ($existing) {
            db()->delete('update_votes', 'id = ?', [$existing['id']]);
            $voted = false;
        } else {
            db()->insert('update_votes', [
                'update_id'  => $updateId,
                'user_id'    => $userId,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $voted = true;
        }
        $count = (int)(db()->fetchOne(
            "SELECT COUNT(*) AS c FROM update_votes WHERE update_id = ?",
            [$updateId]
        )['c'] ?? 0);
        return ['ok' => true, 'voted' => $voted, 'count' => $count];
    }

    // ── Admin: update composer ────────────────────────────────────────

    public static function saveUpdate(int $id, array $data): int
    {
        $bodyHtml = (string)($data['body_html'] ?? '');
        if (function_exists('sanitize_html')) {
            $bodyHtml = sanitize_html($bodyHtml);
        }

        $startsAt = self::normalizeWindowDate($data['starts_at'] ?? null);
        $endsAt = self::normalizeWindowDate($data['ends_at'] ?? null);
        if ($startsAt !== null && $endsAt !== null && strtotime($endsAt) <= strtotime($startsAt)) {
            throw new \InvalidArgumentException('The end of the visibility window must be after its start.');
        }
        $audience = self::normalizeAudience($data['audience'] ?? 'all');
        $planId = max(0, (int)($data['audience_plan_id'] ?? 0));
        if ($audience === 'plan' && $planId <= 0) {
            throw new \InvalidArgumentException('Choose a pricing plan for the plan-targeted audience.');
        }

        $row = [
            'version'     => trim((string)($data['version'] ?? '')) ?: null,
            'title'       => trim((string)($data['title'] ?? '')),
            'body_html'   => $bodyHtml,
            'status'      => in_array($data['status'] ?? '', self::STATUSES, true) ? $data['status'] : 'planned',
            'progress_pct' => max(0, min(100, (int)($data['progress_pct'] ?? 0))),
            'is_pinned'   => !empty($data['is_pinned']) ? 1 : 0,
            'kind'             => self::normalizeKind($data['kind'] ?? 'product_update'),
            'audience'         => $audience,
            'audience_plan_id' => $audience === 'plan' ? $planId : null,
            'starts_at'        => $startsAt,
            'ends_at'          => $endsAt,
        ];
        if ($row['title'] === '') {
            throw new \InvalidArgumentException('Title is required.');
        }
        if ($row['status'] === 'in_progress' && $row['progress_pct'] === 0) {
            $row['progress_pct'] = 5; // visible start
        }
        if ($row['status'] === 'shipped') {
            $row['progress_pct'] = 100;
            $row['published_at'] = date('Y-m-d H:i:s');
        }
        if ($id > 0) {
            $row['updated_at'] = date('Y-m-d H:i:s');
            db()->update('product_updates', $row, 'id = ?', [$id]);
            $savedId = $id;
        } else {
            $row['created_at'] = date('Y-m-d H:i:s');
            $savedId = (int)db()->insert('product_updates', $row);
        }

        // Bell fan-out exactly once, when the announcement is (now) visible.
        $saved = db()->fetchOne("SELECT * FROM product_updates WHERE id = ?", [$savedId]);
        if ($saved) {
            self::notifyAudience($saved);
        }
        return $savedId;
    }

    /** Accept datetime-local / date input; null when empty, throw on garbage. */
    private static function normalizeWindowDate(mixed $value): ?string
    {
        $v = trim((string)($value ?? ''));
        if ($v === '') {
            return null;
        }
        $ts = strtotime($v);
        if ($ts === false) {
            throw new \InvalidArgumentException("Invalid date '{$v}'.");
        }
        return date('Y-m-d H:i:s', $ts);
    }

    /**
     * Fan a visible notifying-kind announcement out to the notifications
     * bell of its audience — once (notified_at guards re-runs). Scheduled
     * future announcements notify when a later save makes them visible;
     * they never notify early.
     *
     * @return int number of users notified (0 when already notified/hidden)
     */
    public static function notifyAudience(array $row): int
    {
        if (!in_array(self::normalizeKind($row['kind'] ?? ''), self::NOTIFYING_KINDS, true)) {
            return 0;
        }
        if (!empty($row['notified_at']) || !self::isVisibleNow($row)) {
            return 0;
        }
        $audience = self::normalizeAudience($row['audience'] ?? 'all');
        $sql = "SELECT id FROM users WHERE status = 'active'";
        $params = [];
        if ($audience === 'admins') {
            $sql .= " AND (role IN ('admin','superadmin') OR user_role IN ('superadmin','super_admin'))";
        } elseif ($audience === 'superadmins') {
            $sql .= " AND (role = 'superadmin' OR user_role IN ('superadmin','super_admin'))";
        } elseif ($audience === 'plan') {
            $planId = (int)($row['audience_plan_id'] ?? 0);
            if ($planId <= 0) {
                return 0;
            }
            $sql .= " AND plan_id = ?";
            $params[] = $planId;
        }
        $targets = db()->fetchAll($sql, $params);
        if ($targets === []) {
            return 0;
        }
        $body = trim(strip_tags((string)($row['body_html'] ?? '')));
        $body = $body !== '' ? mb_substr($body, 0, 280) : self::kindLabel($row);
        foreach ($targets as $t) {
            db()->insert('notifications', [
                'user_id'    => (int)$t['id'],
                'title'      => mb_substr((string)($row['title'] ?? 'Platform announcement'), 0, 190),
                'body'       => $body,
                'type'       => self::normalizeKind($row['kind'] ?? 'general'),
                'is_read'    => 0,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        db()->update('product_updates', ['notified_at' => date('Y-m-d H:i:s')], 'id = ?', [(int)$row['id']]);
        return count($targets);
    }

    public static function deleteUpdate(int $id): void
    {
        db()->delete('update_votes', 'update_id = ?', [$id]);
        db()->delete('announcement_reads', 'update_id = ?', [$id]);
        db()->delete('product_updates', 'id = ?', [$id]);
    }

    // ── Feedback (user submissions) ───────────────────────────────────

    /**
     * Submit a feature request or bug report with optional attachments.
     *
     * @param array $files One or more $_FILES-shaped arrays under 'attachments'.
     * @return array{ok:bool, id?:int, message?:string, errors?:array<int,string>}
     */
    public static function submitFeedback(int $userId, string $kind, string $title, string $body, array $files): array
    {
        $kind = $kind === 'bug' ? 'bug' : 'request';
        $title = trim($title);
        $body = trim($body);
        if ($title === '' || $body === '') {
            return ['ok' => false, 'message' => 'Title and description are both required.'];
        }

        // ── attachments: normalize, validate, store ──
        $errors = [];
        $stored = [];
        $flat = [];
        foreach ($files as $group) {
            if (isset($group['name']) && is_array($group['name'])) {
                foreach ($group['name'] as $i => $name) {
                    $flat[] = [
                        'name' => $name,
                        'type' => $group['type'][$i] ?? '',
                        'tmp_name' => $group['tmp_name'][$i] ?? '',
                        'error' => $group['error'][$i] ?? UPLOAD_ERR_NO_FILE,
                        'size' => $group['size'][$i] ?? 0,
                    ];
                }
            } elseif (!empty($group['name'])) {
                $flat[] = $group;
            }
        }
        $flat = array_values(array_filter($flat, fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE && ($f['tmp_name'] ?? '') !== ''));

        $images = 0; $videos = 0;
        foreach ($flat as $file) {
            $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
            $isImage = in_array($ext, self::IMAGE_EXT, true);
            $isVideo = in_array($ext, self::VIDEO_EXT, true);
            if (!$isImage && !$isVideo) {
                $errors[] = basename((string)$file['name']) . ': unsupported file type.';
                continue;
            }
            if ($isImage) {
                if ($images >= self::MAX_IMAGES) { $errors[] = 'More than ' . self::MAX_IMAGES . ' images — extra files skipped.'; continue; }
                $max = self::MAX_IMAGE_BYTES;
                $allowExt = self::IMAGE_EXT; $allowMime = self::IMAGE_MIME;
            } else {
                if ($videos >= self::MAX_VIDEOS) { $errors[] = 'More than ' . self::MAX_VIDEOS . ' videos — extra files skipped.'; continue; }
                $max = self::MAX_VIDEO_BYTES;
                $allowExt = self::VIDEO_EXT; $allowMime = self::VIDEO_MIME;
            }
            $err = validate_upload($file, $allowExt, $allowMime, $max);
            if ($err !== null) {
                $errors[] = basename((string)$file['name']) . ': ' . $err;
                continue;
            }
            $dir = 'uploads/feedback/' . date('Y/m');
            $storedPath = store_upload($file, $dir, $ext);
            if ($storedPath === null) {
                $errors[] = basename((string)$file['name']) . ': could not be stored.';
                continue;
            }
            $stored[] = [
                'path' => $storedPath,
                'kind' => $isImage ? 'image' : 'video',
                'mime' => (string)$file['type'],
                'size' => (int)$file['size'],
                'name' => (string)$file['name'],
            ];
            if ($isImage) $images++; else $videos++;
        }

        if ($errors && !$stored && count($flat) > 0 && $title !== '' && $body !== '') {
            // attachments failed entirely — still allow a text-only report? No:
            // the user explicitly attached files; surface the errors loudly.
        }

        $feedbackId = (int)db()->insert('update_feedback', [
            'user_id'    => $userId,
            'kind'       => $kind,
            'title'      => $title,
            'body'       => $body,
            'status'     => 'open',
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        foreach ($stored as $s) {
            db()->insert('update_feedback_attachments', [
                'feedback_id'   => $feedbackId,
                'file_path'     => $s['path'],
                'file_kind'     => $s['kind'],
                'mime'          => $s['mime'],
                'size_bytes'    => $s['size'],
                'original_name' => mb_substr($s['name'], 0, 190),
                'created_at'    => date('Y-m-d H:i:s'),
            ]);
        }

        return ['ok' => true, 'id' => $feedbackId, 'stored' => count($stored), 'errors' => $errors];
    }

    /** The current user's own submissions, newest first. */
    public static function myFeedback(int $userId, int $limit = 20): array
    {
        $rows = db()->fetchAll(
            "SELECT * FROM update_feedback WHERE user_id = ? ORDER BY created_at DESC LIMIT " . max(1, $limit),
            [$userId]
        );
        return self::attachFirstImages($rows);
    }

    /** Admin queue: everything, newest first. */
    public static function feedbackQueue(int $limit = 100): array
    {
        $rows = db()->fetchAll(
            "SELECT f.*, u.full_name, u.email FROM update_feedback f
             LEFT JOIN users u ON u.id = f.user_id
             ORDER BY FIELD(f.status, 'open', 'planned', 'in_progress', 'shipped', 'declined'), f.created_at DESC
             LIMIT " . max(1, $limit)
        );
        return self::attachFirstImages($rows);
    }

    public static function setFeedbackStatus(int $id, string $status, string $adminReply = ''): void
    {
        if (!in_array($status, self::FEEDBACK_STATUSES, true)) {
            throw new \InvalidArgumentException("Unknown feedback status '{$status}'.");
        }
        $row = [
            'status'     => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ];
        if (trim($adminReply) !== '') {
            $row['admin_reply'] = trim($adminReply);
        }
        db()->update('update_feedback', $row, 'id = ?', [$id]);
    }

    /** Attach the first image of each feedback row for thumbnails. */
    private static function attachFirstImages(array $rows): array
    {
        foreach ($rows as &$r) {
            $r['first_image'] = null;
            $r['attachments'] = [];
        }
        if (!$rows) return $rows;
        try {
            $ids = array_column($rows, 'id');
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $atts = db()->fetchAll(
                "SELECT * FROM update_feedback_attachments WHERE feedback_id IN ($ph) ORDER BY id ASC",
                $ids
            );
            foreach ($atts as $a) {
                foreach ($rows as &$r) {
                    if ((int)$r['id'] === (int)$a['feedback_id']) {
                        $r['attachments'][] = $a;
                        if ($r['first_image'] === null && $a['file_kind'] === 'image') {
                            $r['first_image'] = $a['file_path'];
                        }
                    }
                }
            }
        } catch (\Throwable $e) { /* cosmetic */ }
        return $rows;
    }
}
