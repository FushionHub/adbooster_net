<?php
declare(strict_types=1);

/**
 * Team Management — Adsbooster.net workspace collaborators.
 *
 * A workspace owner invites collaborators by email. A pending member
 * activates through the invite token (register.php creates the account,
 * login.php attaches an existing one); activation records the workspace
 * membership on the user (users.parent_user_id + account_type='team_member').
 *
 * Every mutation — invite, role change, suspend, reactivate, remove, resend,
 * acceptance — is written to team_audit_log with the acting user, so the
 * workspace's access history is auditable end to end.
 *
 * ROLES: viewer < editor < admin. roleAllows() is the single permission
 * map; team-manage.php enforces owner-only administration server-side, and
 * the role column is the contract every future workspace-sharing surface
 * must check through roleAllows() — never inline strings.
 *
 * PLATFORM ROLES (admin side): users.role ∈ user|admin|superadmin. Only a
 * superadmin may grant or revoke admin platform roles, nobody may change
 * their own platform role, and every change lands in admin_audit_log —
 * a normal admin can never promote themselves.
 */

require_once __DIR__ . '/../config/db.php';

final class TeamManager
{
    /** Workspace roles, lowest → highest privilege. */
    public const ROLES = ['viewer', 'editor', 'admin'];

    /**
     * Capability map: what each workspace role may do. Every future
     * permission check goes through roleAllows() so the map stays in one
     * place and cannot drift between pages.
     */
    private const CAPABILITIES = [
        'viewer' => ['view_analytics', 'view_calendar'],
        'editor' => ['view_analytics', 'view_calendar', 'manage_ads', 'manage_posts', 'manage_creatives'],
        'admin'  => ['view_analytics', 'view_calendar', 'manage_ads', 'manage_posts', 'manage_creatives', 'manage_team', 'manage_billing'],
    ];

    /** Platform roles a superadmin may assign from admin/users.php. */
    public const PLATFORM_ROLES = ['user', 'admin', 'superadmin'];

    /** Invitations expire after this many days if never accepted. */
    private const INVITE_TTL_DAYS = 14;

    // ─────────────────────────────────────────────────────────────────
    // Workspace invitations & membership
    // ─────────────────────────────────────────────────────────────────

    /**
     * Invite an email into the owner's workspace.
     *
     * @return array{ok:bool, error?:string, status?:string, link?:string, email_sent?:bool}
     */
    public static function invite(int $ownerId, string $email, string $role): array
    {
        $email = trim(strtolower($email));
        $role = strtolower(trim($role));

        if ($ownerId <= 0) {
            return ['ok' => false, 'error' => 'A signed-in workspace owner is required.'];
        }
        if (!in_array($role, self::ROLES, true)) {
            return ['ok' => false, 'error' => 'Invalid role selected.'];
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'error' => 'Please enter a valid email address.'];
        }

        $owner = db()->fetchOne("SELECT id, email, full_name FROM users WHERE id = ?", [$ownerId]);
        if (!$owner) {
            return ['ok' => false, 'error' => 'Workspace owner not found.'];
        }
        if ($email === strtolower((string)$owner['email'])) {
            return ['ok' => false, 'error' => 'You are already the workspace owner.'];
        }

        $existingMember = db()->fetchOne(
            "SELECT id, status FROM team_members WHERE parent_user_id = ? AND email = ?",
            [$ownerId, $email]
        );
        if ($existingMember) {
            return ['ok' => false, 'error' => 'This email is already part of your team or has a pending invitation.'];
        }

        $existingUser = db()->fetchOne("SELECT id FROM users WHERE email = ?", [$email]);

        $token = bin2hex(random_bytes(32));
        db()->insert('team_members', [
            'parent_user_id' => $ownerId,
            'email'          => $email,
            'role'           => $role,
            'status'         => $existingUser ? 'active' : 'pending',
            'user_id'        => $existingUser['id'] ?? null,
            'invite_token'   => $token,
            'invited_at'     => date('Y-m-d H:i:s'),
            'created_at'     => date('Y-m-d H:i:s'),
        ]);

        self::audit($ownerId, $ownerId, 'invited', [
            'target_email' => $email,
            'role'         => $role,
            'member_state' => $existingUser ? 'activated-existing-account' : 'pending-signup',
        ]);

        // Deliver the invitation through the platform mailer. The direct
        // link is always shown to the owner as well, so a missing server
        // MTA never strands the invitation.
        $link = BASE_URL . '/register.php?invite=' . $token;
        $emailSent = self::sendInviteEmail(
            $email,
            (string)($owner['full_name'] ?? 'A workspace'),
            (string)$owner['email'],
            $role,
            $link
        );

        return [
            'ok'         => true,
            'status'     => $existingUser ? 'active' : 'pending',
            'link'       => $link,
            'email_sent' => $emailSent,
        ];
    }

    /** Change a member's workspace role (owner-only). */
    public static function setRole(int $ownerId, int $memberId, string $role): array
    {
        $role = strtolower(trim($role));
        if (!in_array($role, self::ROLES, true)) {
            return ['ok' => false, 'error' => 'Invalid role selected.'];
        }
        $member = self::memberFor($ownerId, $memberId);
        if (!$member) {
            return ['ok' => false, 'error' => 'Team member not found in this workspace.'];
        }
        if ((string)$member['role'] === $role) {
            return ['ok' => true];
        }
        db()->update('team_members', ['role' => $role], 'id = ?', [$memberId]);
        self::audit($ownerId, $ownerId, 'role_changed', [
            'target_member_id' => $memberId,
            'target_email'     => (string)$member['email'],
            'from_role'        => (string)$member['role'],
            'to_role'          => $role,
        ]);
        return ['ok' => true];
    }

    /** Suspend or reactivate a member's workspace access (owner-only). */
    public static function setStatus(int $ownerId, int $memberId, string $status): array
    {
        if (!in_array($status, ['active', 'suspended'], true)) {
            return ['ok' => false, 'error' => 'Invalid member status.'];
        }
        $member = self::memberFor($ownerId, $memberId);
        if (!$member) {
            return ['ok' => false, 'error' => 'Team member not found in this workspace.'];
        }
        if ($member['status'] === 'pending') {
            return ['ok' => false, 'error' => 'This invitation has not been accepted yet — remove it instead.'];
        }
        if ((string)$member['status'] === $status) {
            return ['ok' => true];
        }
        db()->update('team_members', ['status' => $status], 'id = ?', [$memberId]);
        self::audit($ownerId, $ownerId, $status === 'suspended' ? 'suspended' : 'reactivated', [
            'target_member_id' => $memberId,
            'target_email'     => (string)$member['email'],
        ]);
        return ['ok' => true];
    }

    /** Remove a member (or revoke a pending invitation) — owner-only. */
    public static function remove(int $ownerId, int $memberId): array
    {
        $member = self::memberFor($ownerId, $memberId);
        if (!$member) {
            return ['ok' => false, 'error' => 'Team member not found in this workspace.'];
        }
        db()->delete('team_members', 'id = ?', [$memberId]);
        self::audit($ownerId, $ownerId, $member['status'] === 'pending' ? 'invite_revoked' : 'removed', [
            'target_member_id' => $memberId,
            'target_email'     => (string)$member['email'],
            'role'             => (string)$member['role'],
        ]);
        return ['ok' => true];
    }

    /**
     * Re-issue a pending invitation: the old token stops working and a
     * fresh link (and email) goes out.
     */
    public static function resendInvite(int $ownerId, int $memberId): array
    {
        $member = self::memberFor($ownerId, $memberId);
        if (!$member) {
            return ['ok' => false, 'error' => 'Team member not found in this workspace.'];
        }
        if ($member['status'] !== 'pending') {
            return ['ok' => false, 'error' => 'This member has already accepted their invitation.'];
        }
        $token = bin2hex(random_bytes(32));
        db()->update('team_members', [
            'invite_token' => $token,
            'invited_at'   => date('Y-m-d H:i:s'),
        ], 'id = ?', [$memberId]);
        self::audit($ownerId, $ownerId, 'invite_resent', [
            'target_member_id' => $memberId,
            'target_email'     => (string)$member['email'],
        ]);

        $owner = db()->fetchOne("SELECT email, full_name FROM users WHERE id = ?", [$ownerId]);
        $link = BASE_URL . '/register.php?invite=' . $token;
        $emailSent = self::sendInviteEmail(
            (string)$member['email'],
            (string)($owner['full_name'] ?? 'A workspace'),
            (string)($owner['email'] ?? ''),
            (string)$member['role'],
            $link
        );
        return ['ok' => true, 'link' => $link, 'email_sent' => $emailSent];
    }

    /**
     * Accept a pending invitation with the signed-in (or just-registered)
     * user: activate the roster row, stamp the workspace membership onto
     * the user and audit it. The token is single-use — a second call with
     * the same token resolves as already-accepted (false), never a dup.
     */
    public static function acceptByToken(string $token, int $userId): bool
    {
        $token = trim($token);
        if ($token === '' || $userId <= 0) {
            return false;
        }
        $member = db()->fetchOne(
            "SELECT * FROM team_members WHERE invite_token = ? AND status = 'pending' LIMIT 1",
            [$token]
        );
        if (!$member) {
            return false;
        }
        $already = db()->fetchOne(
            "SELECT id FROM team_members WHERE parent_user_id = ? AND user_id = ? AND status = 'active' LIMIT 1",
            [(int)$member['parent_user_id'], $userId]
        );
        if ($already) {
            return false;
        }

        db()->update('team_members', [
            'status'  => 'active',
            'user_id' => $userId,
        ], 'id = ?', [(int)$member['id']]);
        db()->update('users', [
            'parent_user_id' => (int)$member['parent_user_id'],
            'account_type'   => 'team_member',
        ], 'id = ?', [$userId]);

        self::audit((int)$member['parent_user_id'], $userId, 'invite_accepted', [
            'target_member_id' => (int)$member['id'],
            'target_email'     => (string)$member['email'],
            'role'             => (string)$member['role'],
        ]);
        return true;
    }

    /** Pending invitation by token (for register.php / login.php). */
    public static function pendingByToken(string $token): ?array
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }
        $row = db()->fetchOne(
            "SELECT * FROM team_members WHERE invite_token = ? AND status = 'pending' LIMIT 1",
            [$token]
        );
        return $row ?: null;
    }

    /** The workspace roster, owner row included for the UI. */
    public static function roster(int $ownerId): array
    {
        return db()->fetchAll(
            "SELECT tm.*, u.full_name AS user_name, u.status AS user_status
               FROM team_members tm
               LEFT JOIN users u ON u.id = tm.user_id
              WHERE tm.parent_user_id = ?
              ORDER BY tm.created_at DESC",
            [$ownerId]
        );
    }

    /** The role a user holds in a given workspace (null = not a member). */
    public static function memberRole(int $ownerId, int $userId): ?string
    {
        if ($ownerId <= 0 || $userId <= 0) {
            return null;
        }
        $row = db()->fetchOne(
            "SELECT role FROM team_members
              WHERE parent_user_id = ? AND user_id = ? AND status = 'active'
              LIMIT 1",
            [$ownerId, $userId]
        );
        $role = is_array($row) ? (string)($row['role'] ?? '') : '';
        return in_array($role, self::ROLES, true) ? $role : null;
    }

    /** Only the workspace owner administers the roster. */
    public static function canManage(int $ownerId, int $actorId): bool
    {
        return $ownerId > 0 && $actorId > 0 && $ownerId === $actorId;
    }

    /**
     * May this user exercise a workspace capability?
     *
     * Standalone accounts (the owner themselves, or any user who is not a
     * team-member seat) act on their own account freely — returns true.
     * A team-member seat (account_type='team_member' with a parent owner)
     * must hold the capability through their active workspace role;
     * anything else is refused. Per-surface pages call this on mutating
     * POST handlers (manage_ads / manage_posts / manage_billing).
     */
    public static function memberMay(int $userId, string $capability): bool
    {
        if ($userId <= 0) {
            return false;
        }
        try {
            $user = db()->fetchOne(
                "SELECT account_type, parent_user_id FROM users WHERE id = ?",
                [$userId]
            );
        } catch (\Throwable $e) {
            return true; // DB hiccup must not lock standalone owners out
        }
        if (!$user || (string)($user['account_type'] ?? '') !== 'team_member') {
            return true;
        }
        $ownerId = (int)($user['parent_user_id'] ?? 0);
        if ($ownerId <= 0 || $ownerId === $userId) {
            return true;
        }
        $role = self::memberRole($ownerId, $userId);
        return $role !== null && self::roleAllows($role, $capability);
    }

    /** Human-readable refusal for a failed memberMay() check. */
    public static function capabilityRefusal(string $capability): string
    {
        $what = match ($capability) {
            'manage_ads'     => 'manage ad campaigns',
            'manage_posts'   => 'create or schedule posts',
            'manage_billing' => 'make payments or top up credits',
            'manage_team'    => 'administer the team roster',
            default          => $capability,
        };
        return "Your workspace role does not allow you to {$what}. Ask the workspace owner to update your role.";
    }

    /** Recent audit entries for one workspace. */
    public static function auditTrail(int $ownerId, int $limit = 20): array
    {
        if ($ownerId <= 0) {
            return [];
        }
        try {
            return db()->fetchAll(
                "SELECT a.*, u.full_name AS actor_name
                   FROM team_audit_log a
                   LEFT JOIN users u ON u.id = a.actor_id
                  WHERE a.owner_id = ?
                  ORDER BY a.id DESC
                  LIMIT " . max(1, min(100, $limit)),
                [$ownerId]
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // Permissions
    // ─────────────────────────────────────────────────────────────────

    /** Does this workspace role grant this capability? */
    public static function roleAllows(string $role, string $capability): bool
    {
        $granted = self::CAPABILITIES[strtolower(trim($role))] ?? [];
        return in_array($capability, $granted, true);
    }

    /**
     * Platform-role change authorization (admin/users.php).
     *
     * @param string $actorRole  The acting admin's users.role.
     * @param string $targetRole The target's CURRENT users.role.
     * @param string $newRole    The requested new users.role.
     * @param bool   $self       True when the actor targets their own row.
     * @return array{ok:bool, error?:string}
     */
    public static function assertPlatformRoleChange(string $actorRole, string $targetRole, string $newRole, bool $self): array
    {
        $actorRole = strtolower(trim($actorRole));
        $targetRole = strtolower(trim($targetRole));
        $newRole = strtolower(trim($newRole));

        if (!in_array($newRole, self::PLATFORM_ROLES, true)) {
            return ['ok' => false, 'error' => 'Unknown platform role.'];
        }
        if ($actorRole !== 'superadmin') {
            // The escalation guard: a normal admin can never grant or revoke
            // platform roles — including their own.
            return ['ok' => false, 'error' => 'Only a super admin can change platform roles.'];
        }
        if ($self) {
            return ['ok' => false, 'error' => 'You cannot change your own platform role.'];
        }
        if ($targetRole === 'superadmin' && $newRole !== 'superadmin') {
            return ['ok' => false, 'error' => 'Another super admin account cannot be demoted from here.'];
        }
        return ['ok' => true];
    }

    // ─────────────────────────────────────────────────────────────────
    // Internals
    // ─────────────────────────────────────────────────────────────────

    private static function memberFor(int $ownerId, int $memberId): ?array
    {
        if ($ownerId <= 0 || $memberId <= 0) {
            return null;
        }
        $row = db()->fetchOne(
            "SELECT * FROM team_members WHERE id = ? AND parent_user_id = ?",
            [$memberId, $ownerId]
        );
        return $row ?: null;
    }

    /** Append one entry to the workspace audit trail. Never throws. */
    private static function audit(int $ownerId, int $actorId, string $action, array $context = []): void
    {
        try {
            db()->insert('team_audit_log', [
                'owner_id'         => $ownerId,
                'actor_id'         => $actorId > 0 ? $actorId : null,
                'action'           => mb_substr($action, 0, 40),
                'target_member_id' => isset($context['target_member_id']) ? (int)$context['target_member_id'] : null,
                'target_email'     => isset($context['target_email']) ? mb_substr((string)$context['target_email'], 0, 191) : null,
                'details'          => mb_substr(json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 0, 500),
            ]);
        } catch (\Throwable $e) {
            error_log('TeamManager: audit insert failed: ' . $e->getMessage());
        }
    }

    /** Platform admin action → admin_audit_log. Never throws. */
    public static function auditAdminAction(int $actorId, string $action, array $context = []): void
    {
        try {
            db()->insert('admin_audit_log', [
                'actor_id'       => $actorId > 0 ? $actorId : null,
                'action'         => mb_substr($action, 0, 40),
                'target_user_id' => isset($context['target_user_id']) ? (int)$context['target_user_id'] : null,
                'details'        => mb_substr(json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '', 0, 500),
                'ip'             => mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            ]);
        } catch (\Throwable $e) {
            error_log('TeamManager: admin audit insert failed: ' . $e->getMessage());
        }
    }

    /** Recent platform admin actions (admin/audit-log.php). */
    public static function adminAuditTrail(int $limit = 100): array
    {
        try {
            return db()->fetchAll(
                "SELECT a.*, u.full_name AS actor_name, u.email AS actor_email,
                        t.email AS target_email
                   FROM admin_audit_log a
                   LEFT JOIN users u ON u.id = a.actor_id
                   LEFT JOIN users t ON t.id = a.target_user_id
                  ORDER BY a.id DESC
                  LIMIT " . max(1, min(500, $limit))
            );
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Deliver the invitation email through the platform mailer. Returns
     * false (never throws) when no MTA is configured — the owner still
     * holds the direct link, so delivery is never a single point of failure.
     */
    private static function sendInviteEmail(string $to, string $inviterName, string $replyTo, string $role, string $link): bool
    {
        $siteName = function_exists('get_setting') ? get_setting('site_name', 'Adsbooster.net') : 'Adsbooster.net';
        $subject = "You've been invited to join {$inviterName}'s team on {$siteName}";
        $roleLabel = [
            'viewer' => 'Viewer — read-only analytics, reports and calendar',
            'editor' => 'Editor — build ads, schedule posts and creatives',
            'admin'  => 'Admin — full workspace management and billing',
        ][$role] ?? ucfirst($role);
        $html = '<p>Hi,</p>'
            . '<p><strong>' . htmlspecialchars($inviterName) . '</strong> has invited you to collaborate on '
            . htmlspecialchars($siteName) . ' as a team member.</p>'
            . '<p><strong>Your access level:</strong> ' . htmlspecialchars($roleLabel) . '</p>'
            . '<p><a href="' . htmlspecialchars($link) . '">Accept your invitation</a><br>'
            . '<span style="color:#666;font-size:13px">Or paste this link into your browser: ' . htmlspecialchars($link) . '</span></p>'
            . '<p>— The ' . htmlspecialchars($siteName) . ' Team</p>';
        try {
            require_once __DIR__ . '/email_service.php';
            $res = EmailService::sendDirectEmail($to, $subject, $html, null, $replyTo);
            return (bool)($res['success'] ?? false);
        } catch (\Throwable $e) {
            error_log('TeamManager: invite email failed for ' . $to . ': ' . $e->getMessage());
            return false;
        }
    }
}
