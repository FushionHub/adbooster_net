<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/team.php';

#[CoversClass(TeamManager::class)]
final class TeamManagementTest extends TestCase
{
    private int $ownerId;
    private string $suffix;

    protected function setUp(): void
    {
        $this->suffix = bin2hex(random_bytes(4));
        $this->ownerId = (int)db()->insert('users', [
            'full_name' => 'Team unit-test owner ' . $this->suffix,
            'email'     => 'team-owner-' . $this->suffix . '@example.test',
            'password'  => password_hash('unit-test-only', PASSWORD_DEFAULT),
            'role'      => 'user',
        ]);
    }

    protected function tearDown(): void
    {
        db()->query("DELETE FROM team_audit_log WHERE owner_id = ? OR actor_id = ?", [$this->ownerId, $this->ownerId]);
        db()->query("DELETE FROM team_members WHERE parent_user_id = ?", [$this->ownerId]);
        db()->query("DELETE FROM users WHERE id = ?", [$this->ownerId]);
    }

    private function makeUser(string $email, string $role = 'user'): int
    {
        return (int)db()->insert('users', [
            'full_name' => 'Team unit-test member',
            'email'     => $email,
            'password'  => password_hash('unit-test-only', PASSWORD_DEFAULT),
            'role'      => $role,
        ]);
    }

    // ── Invitations ──────────────────────────────────────────────────────

    public function testInviteCreatesPendingMemberAndAudits(): void
    {
        $res = TeamManager::invite($this->ownerId, 'New-Candidate@Example.test ', 'editor');
        $this->assertTrue($res['ok'], (string)($res['error'] ?? ''));
        $this->assertSame('pending', $res['status']);
        $this->assertNotFalse(filter_var($res['link'] ?? '', FILTER_VALIDATE_URL));

        $member = db()->fetchOne(
            "SELECT * FROM team_members WHERE parent_user_id = ? AND email = ?",
            [$this->ownerId, 'new-candidate@example.test']
        );
        $this->assertIsArray($member);
        $this->assertSame('pending', $member['status']);
        $this->assertSame('editor', $member['role']);
        $this->assertNull($member['user_id']);
        $this->assertSame(64, strlen((string)$member['invite_token']), 'invite tokens must be 32 random bytes');

        $audit = db()->fetchOne(
            "SELECT * FROM team_audit_log WHERE owner_id = ? AND action = 'invited'",
            [$this->ownerId]
        );
        $this->assertIsArray($audit, 'an invite must be audited');
        $this->assertSame('new-candidate@example.test', $audit['target_email']);
    }

    public function testInviteOfAnExistingAccountActivatesImmediately(): void
    {
        $uid = $this->makeUser('existing-' . $this->suffix . '@example.test');
        try {
            $res = TeamManager::invite($this->ownerId, 'existing-' . $this->suffix . '@example.test', 'viewer');
            $this->assertTrue($res['ok']);
            $this->assertSame('active', $res['status']);

            $member = db()->fetchOne(
                "SELECT * FROM team_members WHERE parent_user_id = ? AND email = ?",
                [$this->ownerId, 'existing-' . $this->suffix . '@example.test']
            );
            $this->assertSame('active', $member['status']);
            $this->assertSame($uid, (int)$member['user_id']);
        } finally {
            db()->delete('users', 'id = ?', [$uid]);
        }
    }

    public function testInviteValidationRefusesGarbage(): void
    {
        $this->assertFalse(TeamManager::invite($this->ownerId, '', 'editor')['ok']);
        $this->assertFalse(TeamManager::invite($this->ownerId, 'not-an-email', 'editor')['ok']);
        $this->assertFalse(TeamManager::invite($this->ownerId, 'x-' . $this->suffix . '@example.test', 'boss')['ok'], 'unknown roles are refused');
        $this->assertFalse(TeamManager::invite(0, 'x-' . $this->suffix . '@example.test', 'viewer')['ok']);

        $ownerEmail = (string)db()->fetchOne('SELECT email FROM users WHERE id = ?', [$this->ownerId])['email'];
        $self = TeamManager::invite($this->ownerId, $ownerEmail, 'admin');
        $this->assertFalse($self['ok'], 'the owner cannot invite themselves');
    }

    public function testDuplicateInviteIsRefused(): void
    {
        $this->assertTrue(TeamManager::invite($this->ownerId, 'dup-' . $this->suffix . '@example.test', 'viewer')['ok']);
        $again = TeamManager::invite($this->ownerId, 'dup-' . $this->suffix . '@example.test', 'editor');
        $this->assertFalse($again['ok']);
        $this->assertStringContainsString('already part', (string)$again['error']);
    }

    // ── Role changes, suspension, removal ────────────────────────────────

    private function activeMember(string $local): int
    {
        $res = TeamManager::invite($this->ownerId, $local . '-' . $this->suffix . '@example.test', 'viewer');
        $this->assertTrue($res['ok']);
        $member = db()->fetchOne(
            "SELECT * FROM team_members WHERE parent_user_id = ? AND email = ?",
            [$this->ownerId, $local . '-' . $this->suffix . '@example.test']
        );
        return (int)$member['id'];
    }

    public function testRoleChangeIsAuditedWithFromAndTo(): void
    {
        $memberId = $this->activeMember('rolechange');
        $this->assertTrue(TeamManager::setRole($this->ownerId, $memberId, 'admin')['ok']);

        $member = db()->fetchOne('SELECT role FROM team_members WHERE id = ?', [$memberId]);
        $this->assertSame('admin', $member['role']);

        $audit = db()->fetchOne(
            "SELECT * FROM team_audit_log WHERE owner_id = ? AND action = 'role_changed' AND target_member_id = ?",
            [$this->ownerId, $memberId]
        );
        $this->assertIsArray($audit);
        $this->assertSame('viewer', json_decode((string)$audit['details'], true)['from_role'] ?? null);
        $this->assertSame('admin', json_decode((string)$audit['details'], true)['to_role'] ?? null);

        $this->assertFalse(TeamManager::setRole($this->ownerId, $memberId, 'owner')['ok'], 'unknown roles refused');
    }

    /** Invite a pending member, then create + attach a real account (accepted). */
    private function acceptedMember(string $local): array
    {
        $email = $local . '-' . $this->suffix . '@example.test';
        $res = TeamManager::invite($this->ownerId, $email, 'viewer');
        $this->assertTrue($res['ok'], (string)($res['error'] ?? ''));
        $memberId = (int)db()->fetchOne(
            "SELECT id FROM team_members WHERE parent_user_id = ? AND email = ?",
            [$this->ownerId, $email]
        )['id'];
        $token = (string)db()->fetchOne('SELECT invite_token FROM team_members WHERE id = ?', [$memberId])['invite_token'];
        $uid = $this->makeUser($email);
        $this->assertTrue(TeamManager::acceptByToken($token, $uid));
        return [$memberId, $uid, $email];
    }

    public function testSuspendReactivateAndRemoveAreAudited(): void
    {
        [$memberId, $uid, $email] = $this->acceptedMember('suspendme');
        try {
            $this->assertTrue(TeamManager::setStatus($this->ownerId, $memberId, 'suspended')['ok']);
            $this->assertSame('suspended', db()->fetchOne('SELECT status FROM team_members WHERE id = ?', [$memberId])['status']);

            $this->assertTrue(TeamManager::setStatus($this->ownerId, $memberId, 'active')['ok']);
            $this->assertSame('active', db()->fetchOne('SELECT status FROM team_members WHERE id = ?', [$memberId])['status']);

            $this->assertTrue(TeamManager::remove($this->ownerId, $memberId)['ok']);
            $this->assertNull(db()->fetchOne('SELECT id FROM team_members WHERE id = ?', [$memberId]));

            $actions = array_column(
                db()->fetchAll("SELECT action FROM team_audit_log WHERE owner_id = ? ORDER BY id", [$this->ownerId]),
                'action'
            );
            $this->assertContains('suspended', $actions);
            $this->assertContains('reactivated', $actions);
            $this->assertContains('removed', $actions);
        } finally {
            db()->delete('users', 'id = ?', [$uid]);
        }
    }

    public function testSuspendRefusesPendingInvitations(): void
    {
        $memberId = $this->activeMember('pendingonly');
        $res = TeamManager::setStatus($this->ownerId, $memberId, 'suspended');
        $this->assertFalse($res['ok']);
        $this->assertStringContainsString('not been accepted', (string)$res['error']);

        // Cleanup: revoke the pending invitation.
        TeamManager::remove($this->ownerId, $memberId);
    }

    public function testActionsAreScopedToTheOwningWorkspace(): void
    {
        $memberId = $this->activeMember('scoped');
        $otherOwner = (int)db()->insert('users', [
            'full_name' => 'Other owner',
            'email'     => 'other-owner-' . $this->suffix . '@example.test',
            'password'  => password_hash('unit-test-only', PASSWORD_DEFAULT),
        ]);
        try {
            $this->assertFalse(TeamManager::setRole($otherOwner, $memberId, 'admin')['ok'], 'a foreign workspace owner cannot change the member');
            $this->assertFalse(TeamManager::remove($otherOwner, $memberId)['ok']);
            $this->assertFalse(TeamManager::setStatus($otherOwner, $memberId, 'suspended')['ok']);
            $this->assertNotNull(db()->fetchOne('SELECT id FROM team_members WHERE id = ?', [$memberId]), 'the member must be untouched');
        } finally {
            db()->delete('users', 'id = ?', [$otherOwner]);
        }
    }

    // ── Token acceptance ─────────────────────────────────────────────────

    public function testAcceptByTokenActivatesAndStampsTheWorkspace(): void
    {
        // Invite FIRST (the account does not exist yet → pending member with
        // a live token), then create the account and accept the invitation.
        $email = 'accept-' . $this->suffix . '@example.test';
        $inviteRes = TeamManager::invite($this->ownerId, $email, 'editor');
        $this->assertTrue($inviteRes['ok'], (string)($inviteRes['error'] ?? ''));
        $uid = $this->makeUser($email);
        try {
            $token = (string)db()->fetchOne(
                "SELECT invite_token FROM team_members WHERE parent_user_id = ? AND email = ?",
                [$this->ownerId, $email]
            )['invite_token'];

            $this->assertTrue(TeamManager::acceptByToken($token, $uid));

            $user = db()->fetchOne('SELECT parent_user_id, account_type FROM users WHERE id = ?', [$uid]);
            $this->assertSame($this->ownerId, (int)$user['parent_user_id']);
            $this->assertSame('team_member', $user['account_type']);

            $member = db()->fetchOne('SELECT status, user_id FROM team_members WHERE parent_user_id = ? AND email = ?', [$this->ownerId, 'accept-' . $this->suffix . '@example.test']);
            $this->assertSame('active', $member['status']);
            $this->assertSame($uid, (int)$member['user_id']);

            // Single-use token: the second accept resolves as false (no
            // pending row left) and must not duplicate the membership.
            $this->assertFalse(TeamManager::acceptByToken($token, $uid));
            $count = (int)db()->fetchOne(
                "SELECT COUNT(*) AS c FROM team_members WHERE parent_user_id = ? AND user_id = ?",
                [$this->ownerId, $uid]
            )['c'];
            $this->assertSame(1, $count, 'a replayed token must never create a second membership');

            $audit = db()->fetchOne("SELECT * FROM team_audit_log WHERE owner_id = ? AND action = 'invite_accepted'", [$this->ownerId]);
            $this->assertIsArray($audit, 'acceptance must be audited');
        } finally {
            db()->delete('users', 'id = ?', [$uid]);
        }
    }

    public function testResendRotatesTheToken(): void
    {
        $memberId = $this->activeMember('resend');
        $before = db()->fetchOne('SELECT invite_token, invited_at FROM team_members WHERE id = ?', [$memberId]);

        $res = TeamManager::resendInvite($this->ownerId, $memberId);
        $this->assertTrue($res['ok']);
        $after = db()->fetchOne('SELECT invite_token FROM team_members WHERE id = ?', [$memberId]);
        $this->assertNotSame($before['invite_token'], $after['invite_token'], 'the old link must stop working');

        $this->assertNull(TeamManager::pendingByToken((string)$before['invite_token']));
        $this->assertIsArray(TeamManager::pendingByToken((string)$after['invite_token']));

        $actions = array_column(db()->fetchAll("SELECT action FROM team_audit_log WHERE owner_id = ?", [$this->ownerId]), 'action');
        $this->assertContains('invite_resent', $actions);
    }

    public function testMemberRoleResolution(): void
    {
        [$memberId, $uid] = $this->acceptedMember('rolemember');
        try {
            $this->assertSame('viewer', TeamManager::memberRole($this->ownerId, $uid));
            $this->assertNull(TeamManager::memberRole($this->ownerId, $this->ownerId), 'the owner row is not a member row');
            $this->assertTrue(TeamManager::roleAllows('viewer', 'view_analytics'));
            $this->assertFalse(TeamManager::roleAllows('viewer', 'manage_ads'));
            $this->assertTrue(TeamManager::roleAllows('editor', 'manage_ads'));
            $this->assertFalse(TeamManager::roleAllows('editor', 'manage_billing'));
            $this->assertTrue(TeamManager::roleAllows('admin', 'manage_billing'));
            $this->assertFalse(TeamManager::roleAllows('nonexistent-role', 'view_analytics'));
        } finally {
            db()->delete('users', 'id = ?', [$uid]);
        }
    }

    // ── Platform roles (admin side) ──────────────────────────────────────

    public function testPlatformRoleChangeAuthorization(): void
    {
        // A normal admin can never grant or revoke platform roles.
        $this->assertFalse(TeamManager::assertPlatformRoleChange('admin', 'user', 'admin', false)['ok']);
        $this->assertFalse(TeamManager::assertPlatformRoleChange('admin', 'user', 'superadmin', false)['ok']);
        // Self-change is refused for everyone.
        $this->assertFalse(TeamManager::assertPlatformRoleChange('superadmin', 'superadmin', 'user', true)['ok']);
        // Another super admin cannot be demoted.
        $this->assertFalse(TeamManager::assertPlatformRoleChange('superadmin', 'superadmin', 'user', false)['ok']);
        // Super admin may promote a normal user to admin and back.
        $this->assertTrue(TeamManager::assertPlatformRoleChange('superadmin', 'user', 'admin', false)['ok']);
        $this->assertTrue(TeamManager::assertPlatformRoleChange('superadmin', 'admin', 'user', false)['ok']);
        // Unknown roles refused.
        $this->assertFalse(TeamManager::assertPlatformRoleChange('superadmin', 'user', 'wizard', false)['ok']);
    }

    public function testAdminAuditTrailRecordsActions(): void
    {
        TeamManager::auditAdminAction($this->ownerId, 'user_suspended', [
            'target_user_id' => $this->ownerId,
            'target_email'   => 'someone@example.test',
        ]);
        $row = db()->fetchOne(
            "SELECT * FROM admin_audit_log WHERE actor_id = ? AND action = 'user_suspended' ORDER BY id DESC LIMIT 1",
            [$this->ownerId]
        );
        $this->assertIsArray($row);
        $this->assertSame($this->ownerId, (int)$row['target_user_id']);
        $this->assertSame('someone@example.test', json_decode((string)$row['details'], true)['target_email'] ?? null);
        db()->delete('admin_audit_log', 'id = ?', [$row['id']]);
    }
}
