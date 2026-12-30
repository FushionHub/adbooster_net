<?php declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ProductUpdates;

require_once __DIR__ . '/../../modules/product_updates.php';

/**
 * Platform announcements (modules/product_updates.php): kinds, audience
 * targeting, visibility windows, read state, and the one-time bell fan-out.
 */
#[CoversClass(ProductUpdates::class)]
#[RequiresPhpExtension('pdo_mysql')]
final class AnnouncementsTest extends TestCase
{
    private int $userId;
    private int $adminId;
    private int $superId;
    private int $planUserId;
    /** @var int[] */
    private array $updateIds = [];
    private int $planId;

    protected function setUp(): void
    {
        $mk = function (string $role, ?int $planId = null): int {
            return (int)db()->insert('users', [
                'email'      => 'ann_' . bin2hex(random_bytes(6)) . '@test.local',
                'full_name'  => 'Ann Tester',
                'status'     => 'active',
                'role'       => $role,
                'plan_id'    => $planId,
                'ad_credits' => 0,
                'ai_credits' => 0,
            ]);
        };
        $this->userId = $mk('user');
        $this->adminId = $mk('admin');
        $this->superId = $mk('superadmin');

        $plan = db()->fetchOne("SELECT id FROM pricing_plans ORDER BY id ASC LIMIT 1");
        $this->planId = (int)($plan['id'] ?? 0);
        $this->planUserId = $mk('user', $this->planId > 0 ? $this->planId : null);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->updateIds as $id) {
                ProductUpdates::deleteUpdate($id);
            }
            $ids = [$this->userId, $this->adminId, $this->superId, $this->planUserId];
            $ph = implode(',', array_fill(0, count($ids), '?'));
            db()->query("DELETE FROM notifications WHERE user_id IN ($ph)", $ids);
            db()->query("DELETE FROM announcement_reads WHERE user_id IN ($ph)", $ids);
            db()->query("DELETE FROM users WHERE id IN ($ph)", $ids);
        } catch (\Throwable $e) {
            // best-effort cleanup
        }
    }

    private function save(array $data): int
    {
        $id = ProductUpdates::saveUpdate(0, $data);
        $this->updateIds[] = $id;
        return $id;
    }

    /** @return int[] ids visible to the user */
    private function visibleIds(int $userId): array
    {
        return array_map('intval', array_column(ProductUpdates::timeline($userId), 'id'));
    }

    public function testLegacyRowsDefaultToProductUpdateKind(): void
    {
        $id = (int)db()->insert('product_updates', [
            'title'  => 'Legacy changelog row',
            'status' => 'shipped',
        ]);
        $this->updateIds[] = $id;
        $row = db()->fetchOne("SELECT * FROM product_updates WHERE id = ?", [$id]);
        self::assertSame('product_update', (string)$row['kind']);
        self::assertSame('all', (string)$row['audience']);
        self::assertFalse(ProductUpdates::isAnnouncement($row));
        self::assertContains($id, $this->visibleIds($this->userId));
        self::assertContains($id, $this->visibleIds(0), 'guests see all-audience rows');
    }

    public function testAudienceTargetingFiltersTheTimeline(): void
    {
        $all = $this->save(['title' => 'For everyone', 'kind' => 'announcement', 'audience' => 'all', 'status' => 'shipped']);
        $admins = $this->save(['title' => 'Admins only', 'kind' => 'announcement', 'audience' => 'admins', 'status' => 'shipped']);
        $supers = $this->save(['title' => 'Super only', 'kind' => 'security_notice', 'audience' => 'superadmins', 'status' => 'shipped']);

        self::assertContains($all, $this->visibleIds($this->userId));
        self::assertNotContains($admins, $this->visibleIds($this->userId));
        self::assertNotContains($supers, $this->visibleIds($this->userId));

        self::assertContains($admins, $this->visibleIds($this->adminId));
        self::assertNotContains($supers, $this->visibleIds($this->adminId));

        self::assertContains($supers, $this->visibleIds($this->superId));
        self::assertContains($admins, $this->visibleIds($this->superId));

        self::assertNotContains($admins, $this->visibleIds(0), 'guests never see targeted rows');
    }

    public function testPlanTargetingFiltersByPlanId(): void
    {
        if ($this->planId <= 0) {
            self::markTestSkipped('no pricing plan seeded');
        }
        $id = $this->save([
            'title' => 'Plan perk', 'kind' => 'feature_release', 'audience' => 'plan',
            'audience_plan_id' => $this->planId, 'status' => 'shipped',
        ]);
        self::assertContains($id, $this->visibleIds($this->planUserId));
        self::assertNotContains($id, $this->visibleIds($this->userId));
    }

    public function testVisibilityWindowHidesScheduledAndExpired(): void
    {
        $future = $this->save([
            'title' => 'Coming soon', 'kind' => 'maintenance', 'status' => 'planned',
            'starts_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $past = $this->save([
            'title' => 'Expired notice', 'kind' => 'announcement', 'status' => 'shipped',
            'ends_at' => date('Y-m-d H:i:s', time() - 3600),
        ]);
        self::assertNotContains($future, $this->visibleIds($this->userId));
        self::assertNotContains($past, $this->visibleIds($this->userId));
        self::assertFalse(ProductUpdates::isVisibleNow(
            db()->fetchOne("SELECT * FROM product_updates WHERE id = ?", [$future])
        ));
    }

    public function testSaveUpdateValidatesWindowAndPlan(): void
    {
        try {
            $this->save([
                'title' => 'Broken window', 'kind' => 'announcement',
                'starts_at' => '2030-01-02 10:00', 'ends_at' => '2030-01-01 10:00',
            ]);
            self::fail('expected InvalidArgumentException for inverted window');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('after its start', $e->getMessage());
        }

        try {
            $this->save(['title' => 'No plan', 'kind' => 'announcement', 'audience' => 'plan']);
            self::fail('expected InvalidArgumentException for missing plan');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('pricing plan', $e->getMessage());
        }
    }

    public function testReadStateAndUnreadCount(): void
    {
        $id = $this->save(['title' => 'Unread me', 'kind' => 'announcement', 'status' => 'shipped']);
        self::assertSame(1, ProductUpdates::unreadAnnouncementCount($this->userId));

        ProductUpdates::markRead($id, $this->userId);
        ProductUpdates::markRead($id, $this->userId); // idempotent
        self::assertSame(0, ProductUpdates::unreadAnnouncementCount($this->userId));

        self::assertContains($id, $this->visibleIds($this->userId));

        // Other users are unaffected.
        self::assertSame(1, ProductUpdates::unreadAnnouncementCount($this->adminId));
    }

    public function testNotifyAudienceFansOutOnceToTheAudience(): void
    {
        $id = $this->save(['title' => 'Admin heads-up', 'kind' => 'maintenance', 'audience' => 'admins', 'status' => 'shipped']);
        // saveUpdate already notified (visible now). Re-running must not duplicate.
        $row = db()->fetchOne("SELECT * FROM product_updates WHERE id = ?", [$id]);
        self::assertNotEmpty($row['notified_at']);
        self::assertSame(0, ProductUpdates::notifyAudience($row));

        $adminNotes = (int)(db()->fetchOne(
            "SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND type = 'maintenance'",
            [$this->adminId]
        )['c'] ?? 0);
        $superNotes = (int)(db()->fetchOne(
            "SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND type = 'maintenance'",
            [$this->superId]
        )['c'] ?? 0);
        $userNotes = (int)(db()->fetchOne(
            "SELECT COUNT(*) AS c FROM notifications WHERE user_id = ? AND type = 'maintenance'",
            [$this->userId]
        )['c'] ?? 0);
        self::assertSame(1, $adminNotes);
        self::assertSame(1, $superNotes, 'admins audience includes superadmins');
        self::assertSame(0, $userNotes);
    }

    public function testScheduledAnnouncementDoesNotNotifyEarly(): void
    {
        $id = $this->save([
            'title' => 'Future maintenance', 'kind' => 'maintenance', 'status' => 'planned',
            'starts_at' => date('Y-m-d H:i:s', time() + 86400),
        ]);
        $row = db()->fetchOne("SELECT * FROM product_updates WHERE id = ?", [$id]);
        self::assertEmpty($row['notified_at']);
        self::assertSame(0, ProductUpdates::notifyAudience($row));
    }

    public function testChangelogKindsDoNotNotify(): void
    {
        $id = $this->save(['title' => 'Changelog entry', 'kind' => 'product_update', 'status' => 'shipped']);
        $row = db()->fetchOne("SELECT * FROM product_updates WHERE id = ?", [$id]);
        self::assertSame(0, ProductUpdates::notifyAudience($row));
        self::assertEmpty($row['notified_at']);
    }
}
