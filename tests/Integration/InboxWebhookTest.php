<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * §7F inbox ingestion: a documented comment.received envelope must store
 * exactly one social_inbox_messages row (owned via connected_accounts),
 * enqueue exactly one subject-deduped comment-to-DM job when a keyword
 * rule matches, and dedupe on redelivery. comment.deleted closes the row.
 */
#[CoversClass(AsyncQueue::class)]
#[RequiresPhpExtension('pdo_mysql')]
final class InboxWebhookTest extends TestCase
{
    private int $userId;
    private int $accountRowId;
    private string $accountId = 'inbox_acct_1';
    private string $commentExternalId = 'inbox_acct_1:17900000000000001:17800000000000001';

    protected function setUp(): void
    {
        $this->userId = (int)db()->insert('users', [
            'email'      => 'inbox_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name'  => 'Inbox Tester',
            'status'     => 'active',
            'ad_credits' => 0,
            'ai_credits' => 0,
        ]);
        $this->accountRowId = (int)db()->insert('connected_accounts', [
            'user_id'             => $this->userId,
            'gateway_provider'    => 'zernio',
            'account_type'        => 'organic_profile',
            'platform_name'       => 'instagram',
            'external_account_id' => $this->accountId,
            'display_name'        => 'Inbox Brand',
            'status'              => 'connected',
        ]);
        db()->insert('social_inbox_rules', [
            'user_id'            => $this->userId,
            'trigger_keywords'   => 'price, how to buy',
            'platforms'          => 'instagram,facebook',
            'auto_dm_enabled'    => 1,
            'promo_discount_code' => 'TEST10',
            'product_link'       => 'https://example.test/p',
            'reply_template'     => 'Hi {username}, it is {code} at {link}',
            'is_active'          => 1,
        ]);
    }

    protected function tearDown(): void
    {
        // inbox rows reference external ids containing the account id segment
        db()->delete('social_inbox_messages', 'user_id = ?', [$this->userId]);
        db()->delete('async_job_queue', 'user_id = ?', [$this->userId]);
        db()->delete('zernio_webhook_events', "event_id LIKE 'evt_inbox_%'");
        db()->delete('social_inbox_rules', 'user_id = ?', [$this->userId]);
        db()->delete('connected_accounts', 'id = ?', [$this->accountRowId]);
        db()->delete('users', 'id = ?', [$this->userId]);
    }

    private function storeEvent(string $type, array $object, ?string $eventId = null, ?string $accountId = null): string
    {
        $eventId ??= 'evt_inbox_' . bin2hex(random_bytes(6));
        $envelope = [
            'id' => $eventId,
            'type' => $type,
            'apiVersion' => 2,
            'data' => [
                'profile' => ['id' => 'profile_1', 'externalId' => 'adsbooster_user_' . $this->userId],
                'account' => ['id' => $accountId ?? $this->accountId, 'platform' => 'instagram', 'username' => 'sample_brand'],
                'object' => $object,
            ],
        ];
        db()->insert('zernio_webhook_events', [
            'event_id' => $eventId,
            'type' => $type,
            'payload' => json_encode($envelope),
            'status' => 'received',
        ]);
        return $eventId;
    }

    private function applyEvent(string $eventId): void
    {
        $m = new \ReflectionMethod(AsyncQueue::class, 'handleZernioWebhookEvent'); // accessible by default since PHP 8.1
        $m->invoke(null, ['event_id' => $eventId], static function (): void {});
    }

    private function baseObject(array $over = []): array
    {
        return array_merge([
            'id' => $this->commentExternalId,
            'platformCommentId' => '17800000000000001',
            'message' => 'What is the price please?',
            'createdTime' => '2026-01-15T10:00:00.000Z',
            'from' => ['id' => '17841400000000001', 'username' => 'sample_customer'],
            'platform' => 'instagram',
        ], $over);
    }

    public function testCommentReceivedStoresRowAndEnqueuesOneDm(): void
    {
        $eventId = $this->storeEvent('comment.received', $this->baseObject());
        $this->applyEvent($eventId);

        $row = db()->fetchOne(
            'SELECT * FROM social_inbox_messages WHERE external_id = ?',
            [$this->commentExternalId]
        );
        $this->assertNotNull($row);
        $this->assertSame($this->userId, (int)$row['user_id']);
        $this->assertSame('comment', $row['message_type']);
        $this->assertSame('17900000000000001', (string)$row['post_context_id']);
        $this->assertSame(1, (int)$row['ai_auto_replied']);

        $job = db()->fetchOne(
            "SELECT * FROM async_job_queue WHERE user_id = ? AND job_type = 'zernio_comment_private_reply'",
            [$this->userId]
        );
        $this->assertNotNull($job, 'keyword match must enqueue the comment-to-DM job');
        $payload = json_decode((string)$job['payload'], true);
        $this->assertSame('Hi sample_customer, it is TEST10 at https://example.test/p', $payload['text'] ?? null);

        $event = db()->fetchOne('SELECT status FROM zernio_webhook_events WHERE event_id = ?', [$eventId]);
        $this->assertSame('processed', $event['status']);
    }

    public function testRedeliveryDedupesStoreAndDm(): void
    {
        $this->applyEvent($this->storeEvent('comment.received', $this->baseObject()));
        $this->applyEvent($this->storeEvent('comment.received', $this->baseObject()));

        $count = (int)(db()->fetchOne(
            'SELECT COUNT(*) AS c FROM social_inbox_messages WHERE external_id = ?',
            [$this->commentExternalId]
        )['c'] ?? 0);
        $this->assertSame(1, $count);

        $jobs = (int)(db()->fetchOne(
            "SELECT COUNT(*) AS c FROM async_job_queue WHERE user_id = ? AND job_type = 'zernio_comment_private_reply'",
            [$this->userId]
        )['c'] ?? 0);
        $this->assertSame(1, $jobs);
    }

    public function testCommentDeletedClosesRow(): void
    {
        $this->applyEvent($this->storeEvent('comment.received', $this->baseObject()));
        $this->applyEvent($this->storeEvent('comment.deleted', $this->baseObject()));

        $row = db()->fetchOne(
            'SELECT status FROM social_inbox_messages WHERE external_id = ?',
            [$this->commentExternalId]
        );
        $this->assertSame('closed', $row['status']);
    }

    public function testUnknownAccountStoresNothing(): void
    {
        $object = $this->baseObject(['id' => 'unknown_acct:1:2', 'platformCommentId' => '2']);
        $this->applyEvent($this->storeEvent('comment.received', $object, null, 'unknown_acct'));

        $row = db()->fetchOne(
            'SELECT id FROM social_inbox_messages WHERE external_id = ?',
            ['unknown_acct:1:2']
        );
        $this->assertNull($row);
    }
}
