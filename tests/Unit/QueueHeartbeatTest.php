<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * Worker heartbeat + failure pile-up alerting (modules/AsyncQueue).
 * The heartbeat is the liveness signal the status page reads; the alert
 * fires once per hour when terminal failures cross the threshold.
 */
#[CoversClass(AsyncQueue::class)]
final class QueueHeartbeatTest extends TestCase
{
    private function aSuperadminId(): int
    {
        $row = db()->fetchOne("SELECT id FROM users WHERE role = 'superadmin' ORDER BY id ASC LIMIT 1");
        if (is_array($row) && !empty($row['id'])) {
            return (int)$row['id'];
        }
        return (int)db()->insert('users', [
            'full_name' => 'Heartbeat unit-test admin',
            'email'     => 'hb-admin-' . bin2hex(random_bytes(4)) . '@example.test',
            'password'  => password_hash('unit-test-only', PASSWORD_DEFAULT),
            'role'      => 'superadmin',
        ]);
    }

    public function testHeartbeatRoundTripsThroughSiteSettings(): void
    {
        AsyncQueue::heartbeat(['claimed' => 3, 'completed' => 2, 'failed' => 1]);
        $hb = AsyncQueue::lastHeartbeat();
        $this->assertIsArray($hb);
        $this->assertSame(3, (int)$hb['claimed']);
        $this->assertSame(2, (int)$hb['completed']);
        $this->assertSame(1, (int)$hb['failed']);
        $this->assertGreaterThanOrEqual(time() - 5, (int)$hb['ts']);

        // Second write upserts, never duplicates the setting row.
        AsyncQueue::heartbeat(['claimed' => 0, 'completed' => 0, 'failed' => 0]);
        $rows = db()->fetchOne("SELECT COUNT(*) AS c FROM site_settings WHERE setting_key = 'queue_worker_heartbeat'");
        $this->assertSame(1, (int)$rows['c']);
    }

    public function testFailurePileUpAlertFiresOnceAndDedupes(): void
    {
        $adminId = $this->aSuperadminId();

        // Seed 25 terminal failures in the last 24h under a synthetic type.
        $jobIds = [];
        for ($i = 0; $i < 25; $i++) {
            $jobIds[] = db()->insert('async_job_queue', [
                'user_id'      => $adminId,
                'job_type'     => 'zernio_send_conversion',
                'subject_key'  => 'hb-test-' . bin2hex(random_bytes(6)),
                'payload'      => '{}',
                'status'       => 'failed',
                'processed_at' => date('Y-m-d H:i:s', time() - 600),
            ]);
        }

        try {
            db()->query("DELETE FROM notifications WHERE user_id = ? AND title = 'Background job failure pile-up'", [$adminId]);
            db()->query("DELETE FROM site_settings WHERE setting_key = 'job_failure_alert_sent_at'");

            AsyncQueue::maybeAlertFailurePileUp();
            $notes = db()->fetchAll(
                "SELECT id FROM notifications WHERE user_id = ? AND title = 'Background job failure pile-up'",
                [$adminId]
            );
            $this->assertCount(1, $notes, 'crossing the threshold must notify each admin once');

            // Immediate second call: deduped by the hourly marker.
            AsyncQueue::maybeAlertFailurePileUp();
            $notes2 = db()->fetchAll(
                "SELECT id FROM notifications WHERE user_id = ? AND title = 'Background job failure pile-up'",
                [$adminId]
            );
            $this->assertCount(1, $notes2, 'a second call within the hour must not re-notify');
        } finally {
            foreach ($jobIds as $jid) {
                db()->delete('async_job_queue', 'id = ?', [$jid]);
            }
            db()->query("DELETE FROM notifications WHERE user_id = ? AND title = 'Background job failure pile-up'", [$adminId]);
            db()->query("DELETE FROM site_settings WHERE setting_key IN ('job_failure_alert_sent_at', 'queue_worker_heartbeat')");
        }
    }

    public function testNoAlertBelowThreshold(): void
    {
        db()->query("DELETE FROM site_settings WHERE setting_key = 'job_failure_alert_sent_at'");
        $before = db()->fetchOne(
            "SELECT COUNT(*) AS c FROM async_job_queue WHERE status = 'failed' AND processed_at >= (NOW() - INTERVAL 24 HOUR)"
        );
        if ((int)$before['c'] >= 25) {
            $this->markTestSkipped('Pre-existing failures already exceed the threshold.');
        }
        AsyncQueue::maybeAlertFailurePileUp();
        $marker = db()->fetchOne("SELECT setting_value FROM site_settings WHERE setting_key = 'job_failure_alert_sent_at'");
        $this->assertNull($marker, 'below threshold the alert must not fire or stamp the marker');
    }
}
