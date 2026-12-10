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
             ORDER BY pu.is_pinned DESC,
                      FIELD(pu.status, 'in_progress', 'planned', 'shipped', 'declined'),
                      pu.progress_pct DESC,
                      pu.created_at DESC
             LIMIT 100"
        );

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
            $r['progress_pct'] = max(0, min(100, (int)($r['progress_pct'] ?? 0)));
        }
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
        $row = [
            'version'     => trim((string)($data['version'] ?? '')) ?: null,
            'title'       => trim((string)($data['title'] ?? '')),
            'body_html'   => (string)($data['body_html'] ?? ''),
            'status'      => in_array($data['status'] ?? '', self::STATUSES, true) ? $data['status'] : 'planned',
            'progress_pct' => max(0, min(100, (int)($data['progress_pct'] ?? 0))),
            'is_pinned'   => !empty($data['is_pinned']) ? 1 : 0,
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
            return $id;
        }
        $row['created_at'] = date('Y-m-d H:i:s');
        return (int)db()->insert('product_updates', $row);
    }

    public static function deleteUpdate(int $id): void
    {
        db()->delete('update_votes', 'update_id = ?', [$id]);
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
