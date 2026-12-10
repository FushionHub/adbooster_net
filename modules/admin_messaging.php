<?php
declare(strict_types=1);

/**
 * Admin Messaging Engine — Adsbooster.net
 *
 * Lets an administrator email REAL groups of users (paid, free, one user,
 * everyone) through the platform's email-first stack (EmailService, which
 * logs every attempt to `email_logs`).
 *
 * Audience semantics (one definition, reused everywhere):
 *   - PAID user: has at least one SUCCESSFUL `plan_subscription` transaction.
 *     This is the same definition the dashboard's plan badge uses, so an
 *     admin messaging "paid users" reaches exactly the people the product
 *     calls paying customers — no second, drifting source of truth.
 *   - FREE user: everyone else (registered, no successful plan payment).
 *
 * Delivery: sends run in CHUNKS (one HTTP request = one chunk) so a large
 * audience can never time out a PHP request, and each recipient gets their
 * own message instance (no shared To: header — no address leakage between
 * users). Every chunk result is reported back to the UI honestly.
 */

require_once __DIR__ . '/email_service.php';

class AdminMessaging
{
    /** How many emails one request sends before returning control. */
    public const CHUNK_SIZE = 40;

    /**
     * The ONE paid-user definition: a user is PAID when the account carries a
     * plan (users.plan_id, set at purchase by the payment processor) OR has at
     * least one successful plan_subscription transaction. Both signals are
     * consulted so a payer is never missed by either path.
     */
    private const PAID_EXPR = "(
        (u.plan_id IS NOT NULL AND u.plan_id > 0)
        OR EXISTS (
            SELECT 1 FROM transactions t
            WHERE t.user_id = u.id
              AND t.type = 'plan_subscription'
              AND t.status = 'successful'
        )
    )";

    /**
     * Resolve an audience to a compact recipient list.
     *
     * @param string $audience  all | paid | free | single
     * @param int    $singleId  user id when $audience === 'single'
     * @return array<int, array{id:int,email:string,full_name:string,plan:string}>
     */
    public static function resolveAudience(string $audience, int $singleId = 0): array
    {
        $paidExpr = self::PAID_EXPR;

        if ($audience === 'single') {
            $u = db()->fetchOne(
                "SELECT u.id, u.email, u.full_name FROM users u WHERE u.id = ?",
                [$singleId]
            );
            if (!$u || trim((string)$u['email']) === '') {
                return [];
            }
            return [[
                'id'        => (int)$u['id'],
                'email'     => (string)$u['email'],
                'full_name' => (string)($u['full_name'] ?? ''),
                'plan'      => 'single',
            ]];
        }

        $where = match ($audience) {
            'paid'  => "AND $paidExpr",
            'free'  => "AND NOT $paidExpr",
            default => '', // 'all'
        };

        try {
            $rows = db()->fetchAll(
                "SELECT u.id, u.email, u.full_name, ($paidExpr) AS is_paid
                 FROM users u
                 WHERE u.status = 'active' AND u.email IS NOT NULL AND u.email <> ''
                 $where
                 ORDER BY u.id ASC"
            );
        } catch (\Throwable $e) {
            error_log('AdminMessaging audience query failed: ' . $e->getMessage());
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            if (trim((string)$r['email']) === '' || !filter_var((string)$r['email'], FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            $out[] = [
                'id'        => (int)$r['id'],
                'email'     => (string)$r['email'],
                'full_name' => (string)($r['full_name'] ?? ''),
                'plan'      => !empty($r['is_paid']) ? 'paid' : 'free',
            ];
        }
        return $out;
    }

    /**
     * Live audience counts for the composer UI.
     *
     * @return array{all:int, paid:int, free:int}
     */
    public static function audienceCounts(): array
    {
        $paidExpr = self::PAID_EXPR;
        try {
            $row = db()->fetchOne(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN $paidExpr THEN 1 ELSE 0 END) AS paid
                 FROM users u
                 WHERE u.status = 'active' AND u.email IS NOT NULL AND u.email <> ''"
            );
            $total = (int)($row['total'] ?? 0);
            $paid  = (int)($row['paid'] ?? 0);
            return ['all' => $total, 'paid' => $paid, 'free' => max(0, $total - $paid)];
        } catch (\Throwable $e) {
            return ['all' => 0, 'paid' => 0, 'free' => 0];
        }
    }

    /**
     * Send one personalised message to one recipient.
     *
     * @param array{id:int,email:string,full_name:string} $to
     */
    public static function sendOne(array $to, string $subject, string $htmlBody): array
    {
        $greeting = trim($to['full_name'] !== '' ? explode(' ', trim($to['full_name']))[0] : 'there');
        $personal = "<p style=\"margin:0 0 14px 0;\">Hi {$greeting},</p>\n" . $htmlBody;

        return EmailService::sendDirectEmail($to['email'], $subject, $personal, (int)$to['id']);
    }
}
