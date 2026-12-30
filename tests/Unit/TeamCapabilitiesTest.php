<?php declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Per-surface workspace-role enforcement (TeamManager::memberMay) — the
 * gate the mutating pages (create-ad, post-creator, dashboard toggle,
 * billing) call. Standalone owners always pass; team-member seats must
 * hold the capability through their active workspace role.
 */
#[CoversClass(\TeamManager::class)]
final class TeamCapabilitiesTest extends TestCase
{
    private int $ownerId;
    private string $suffix;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/team.php';
        $this->suffix = bin2hex(random_bytes(4));
        $this->ownerId = (int)db()->insert('users', [
            'full_name' => 'Capability owner ' . $this->suffix,
            'email'     => 'cap-owner-' . $this->suffix . '@example.test',
            'password'  => password_hash('unit-test-only', PASSWORD_DEFAULT),
            'role'      => 'user',
        ]);
    }

    protected function tearDown(): void
    {
        db()->query("DELETE FROM team_members WHERE parent_user_id = ?", [$this->ownerId]);
        db()->query("DELETE FROM users WHERE parent_user_id = ? OR id = ?", [$this->ownerId, $this->ownerId]);
    }

    private function memberSeat(string $role, string $status = 'active'): int
    {
        $id = (int)db()->insert('users', [
            'full_name'      => 'Capability member',
            'email'          => 'cap-' . $role . '-' . bin2hex(random_bytes(3)) . '@example.test',
            'password'       => password_hash('unit-test-only', PASSWORD_DEFAULT),
            'role'           => 'user',
            'account_type'   => 'team_member',
            'parent_user_id' => $this->ownerId,
        ]);
        db()->insert('team_members', [
            'parent_user_id' => $this->ownerId,
            'user_id'        => $id,
            'email'          => db()->fetchOne("SELECT email FROM users WHERE id = ?", [$id])['email'],
            'role'           => $role,
            'status'         => $status,
        ]);
        return $id;
    }

    public function testStandaloneOwnerAlwaysPasses(): void
    {
        foreach (['manage_ads', 'manage_posts', 'manage_billing', 'manage_team'] as $cap) {
            self::assertTrue(\TeamManager::memberMay($this->ownerId, $cap), $cap);
        }
    }

    public function testViewerSeatIsReadOnly(): void
    {
        $viewer = $this->memberSeat('viewer');
        self::assertTrue(\TeamManager::memberMay($viewer, 'view_analytics'));
        self::assertFalse(\TeamManager::memberMay($viewer, 'manage_ads'));
        self::assertFalse(\TeamManager::memberMay($viewer, 'manage_posts'));
        self::assertFalse(\TeamManager::memberMay($viewer, 'manage_billing'));
        self::assertFalse(\TeamManager::memberMay($viewer, 'manage_team'));
    }

    public function testEditorSeatManagesAdsAndPostsButNotBilling(): void
    {
        $editor = $this->memberSeat('editor');
        self::assertTrue(\TeamManager::memberMay($editor, 'manage_ads'));
        self::assertTrue(\TeamManager::memberMay($editor, 'manage_posts'));
        self::assertFalse(\TeamManager::memberMay($editor, 'manage_billing'));
        self::assertFalse(\TeamManager::memberMay($editor, 'manage_team'));
    }

    public function testAdminSeatHasEveryCapability(): void
    {
        $admin = $this->memberSeat('admin');
        foreach (['view_analytics', 'manage_ads', 'manage_posts', 'manage_creatives', 'manage_team', 'manage_billing'] as $cap) {
            self::assertTrue(\TeamManager::memberMay($admin, $cap), $cap);
        }
    }

    public function testSuspendedSeatLosesEverything(): void
    {
        $suspended = $this->memberSeat('admin', 'suspended');
        self::assertFalse(\TeamManager::memberMay($suspended, 'manage_ads'));
        self::assertFalse(\TeamManager::memberMay($suspended, 'view_analytics'));
    }

    public function testRefusalMessageNamesTheRole(): void
    {
        self::assertStringContainsString('workspace role', \TeamManager::capabilityRefusal('manage_ads'));
        self::assertStringContainsString('manage ad campaigns', \TeamManager::capabilityRefusal('manage_ads'));
    }
}
