<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

#[CoversClass(ThirdPartyGateway::class)]
#[CoversClass(AsyncQueue::class)]
final class GoogleBusinessTest extends TestCase
{
    // ── platformOptions builder (POST /v2/posts, platform googlebusiness) ──

    public function testStandardPostNeedsNoEventObject(): void
    {
        [$options, $error] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([]);
        self::assertSame('', $error);
        self::assertSame('STANDARD', $options['topicType']);
        self::assertArrayNotHasKey('event', $options);
    }

    public function testUnknownTopicTypeIsRefused(): void
    {
        [, $error] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions(['topic_type' => 'MEGAPROMO']);
        self::assertNotSame('', $error);
    }

    public function testEventPostCarriesTheDocumentedScheduleShape(): void
    {
        [$options, $error] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([
            'topic_type'       => 'EVENT',
            'event_title'      => 'Grand Opening Weekend',
            'event_start'      => '2027-05-15',
            'event_start_time' => '9:30',
            'event_end'        => '2027-05-16',
            'event_end_time'   => '17:00',
        ]);
        self::assertSame('', $error);
        self::assertSame('Grand Opening Weekend', $options['event']['title']);
        self::assertSame(['year' => 2027, 'month' => 5, 'day' => 15], $options['event']['schedule']['startDate'], 'dates must be {year,month,day} objects so no timezone shifts a business date');
        self::assertSame(['hours' => 9, 'minutes' => 30], $options['event']['schedule']['startTime']);
        self::assertSame(['hours' => 17, 'minutes' => 0], $options['event']['schedule']['endTime']);
    }

    public function testEventWithoutTitleOrDatesIsRefusedBeforeSubmission(): void
    {
        [, $noTitle] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions(['topic_type' => 'EVENT']);
        self::assertNotSame('', $noTitle);

        [, $noDates] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([
            'topic_type'  => 'EVENT',
            'event_title' => 'Launch',
        ]);
        self::assertNotSame('', $noDates);
    }

    public function testSameDayEventNeedsTimes(): void
    {
        [, $error] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([
            'topic_type'  => 'EVENT',
            'event_title' => 'Workshop',
            'event_start' => '2027-05-15',
            'event_end'   => '2027-05-15',
        ]);
        self::assertStringContainsString('same-day', $error);
    }

    public function testEndDateBeforeStartDateIsRefused(): void
    {
        [, $error] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([
            'topic_type'  => 'EVENT',
            'event_title' => 'Backwards',
            'event_start' => '2027-05-16',
            'event_end'   => '2027-05-15',
        ]);
        self::assertStringContainsString('cannot be before', $error);
    }

    public function testOfferCarriesOptionalDetailsAndValidatesTheRedeemUrl(): void
    {
        [$options, $error] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([
            'topic_type'   => 'OFFER',
            'event_title'  => 'Holiday Sale',
            'event_start'  => '2027-12-01',
            'event_end'    => '2027-12-31',
            'offer_coupon' => 'HOLIDAY20',
            'offer_url'    => 'https://shop.example/sale',
            'offer_terms'  => 'Valid in store and online.',
        ]);
        self::assertSame('', $error);
        self::assertSame('HOLIDAY20', $options['offer']['couponCode']);
        self::assertSame('https://shop.example/sale', $options['offer']['redeemOnlineUrl']);
        self::assertSame('Valid in store and online.', $options['offer']['termsConditions']);

        [, $badUrl] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([
            'topic_type'  => 'OFFER',
            'event_title' => 'Sale',
            'event_start' => '2027-12-01',
            'event_end'   => '2027-12-31',
            'offer_url'   => 'not-a-url',
        ]);
        self::assertStringContainsString('valid URL', $badUrl);
    }

    public function testCallToActionRequiresUrlExceptCall(): void
    {
        [$call, $callError] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions(['cta_type' => 'CALL']);
        self::assertSame('', $callError);
        self::assertSame('CALL', $call['callToAction']['type']);
        self::assertArrayNotHasKey('url', $call['callToAction']);

        [, $noUrl] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions(['cta_type' => 'LEARN_MORE']);
        self::assertStringContainsString('needs a link URL', $noUrl);

        [, $badUrl] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions(['cta_type' => 'SHOP', 'cta_url' => 'javascript:alert(1)']);
        self::assertNotSame('', $badUrl);

        [$shop, $shopError] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions(['cta_type' => 'SHOP', 'cta_url' => 'https://shop.example']);
        self::assertSame('', $shopError);
        self::assertSame('https://shop.example', $shop['callToAction']['url']);
    }

    public function testLocationLanguageAndDefaultsPassThrough(): void
    {
        [$options, $error] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions([
            'location_id'   => 'locations/12345678901234567890',
            'language_code' => 'de',
        ]);
        self::assertSame('', $error);
        self::assertSame('locations/12345678901234567890', $options['locationId']);
        self::assertSame('de', $options['languageCode']);

        // A garbage language code is dropped, not sent.
        [$clean,] = ThirdPartyGateway::buildGoogleBusinessPlatformOptions(['language_code' => 'not a lang!!']);
        self::assertArrayNotHasKey('languageCode', $clean);
    }

    // ── Reviews API refusals + sandbox behaviour ────────────────────────

    public function testReviewReplyRefusesEmptyOrOversizedText(): void
    {
        $noId = ThirdPartyGateway::replyToReview('', 'Thanks!');
        self::assertFalse($noId['success']);
        self::assertSame(400, $noId['status_code']);

        $noText = ThirdPartyGateway::replyToReview('acc:rev_1', '   ');
        self::assertFalse($noText['success']);

        $tooLong = ThirdPartyGateway::replyToReview('acc:rev_1', str_repeat('x', 4001));
        self::assertFalse($tooLong['success']);
        self::assertStringContainsString('4,000', (string)$tooLong['error']);
    }

    public function testListAccountDestinationsRequiresAnAccountId(): void
    {
        $res = ThirdPartyGateway::listAccountDestinations('');
        self::assertFalse($res['success']);
        self::assertSame(400, $res['status_code']);
    }

    public function testInsightsValidateAccountAndDateRange(): void
    {
        $this->assertFalse(ThirdPartyGateway::getLocationInsights('', '2026-01-01', '2026-01-31')['success']);
        $this->assertFalse(ThirdPartyGateway::listLocationKeywords('')['success']);

        $badFormat = ThirdPartyGateway::getLocationInsights('acc_1', '31-01-2026', '2026-01-31');
        $this->assertFalse($badFormat['success']);
        $this->assertSame(400, $badFormat['status_code']);

        $backwards = ThirdPartyGateway::getLocationInsights('acc_1', '2026-02-01', '2026-01-01');
        $this->assertFalse($backwards['success']);

        $tooOld = ThirdPartyGateway::getLocationInsights('acc_1', date('Y-m-d', strtotime('-24 months')), date('Y-m-d', strtotime('-23 months')));
        $this->assertFalse($tooOld['success'], 'insights go back at most 18 months');
        $this->assertStringContainsString('18 months', (string)$tooOld['error']);
    }

    public function testInsightsAreSimulatedInSandboxAndFlagged(): void
    {
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        try {
            $ins = ThirdPartyGateway::getLocationInsights('acc_1', '2026-01-01', '2026-01-31');
            $this->assertTrue($ins['success']);
            $this->assertTrue((bool)($ins['data']['simulated'] ?? false));
            $this->assertArrayHasKey('WEBSITE_CLICKS', $ins['data']['data'][0]['metrics'] ?? []);

            $_GET['groupBy'] = 'keyword';
            try {
                $kw = ThirdPartyGateway::listLocationKeywords('acc_1', '2026-01-01', '2026-01-31');
            } finally {
                unset($_GET['groupBy']);
            }
            $this->assertTrue($kw['success']);
            $this->assertTrue((bool)($kw['data']['simulated'] ?? false));
            $this->assertSame('keyword', $kw['data']['data'][0]['breakdown'] ?? null);
            $this->assertArrayHasKey('impressions', $kw['data']['data'][0]['metrics'] ?? []);
        } finally {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        }
    }

    public function testReadsAreSimulatedInSandboxAndFlagged(): void
    {
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        try {
            $dest = ThirdPartyGateway::listAccountDestinations('acc_1');
            self::assertTrue($dest['success']);
            self::assertTrue((bool)($dest['data']['simulated'] ?? false));
            self::assertArrayHasKey('data', $dest['data']);

            $reviews = ThirdPartyGateway::listReviews(['account_id' => 'acc_1']);
            self::assertTrue($reviews['success']);
            self::assertTrue((bool)($reviews['data']['simulated'] ?? false));

            $reply = ThirdPartyGateway::replyToReview('acc_1:rev_1', 'Thank you!');
            self::assertTrue($reply['success']);
            self::assertTrue((bool)($reply['data']['simulated'] ?? false), 'a sandbox reply must be flagged, never reported as posted');
        } finally {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        }
    }

    /** A real user id (async_job_queue has an FK on users.id). */
    private static function aUserId(): int
    {
        $row = db()->fetchOne('SELECT id FROM users ORDER BY id ASC LIMIT 1');
        if (is_array($row) && !empty($row['id'])) {
            return (int)$row['id'];
        }
        return (int)db()->insert('users', [
            'full_name' => 'GBP unit-test user',
            'email'     => 'gbp-unit-' . bin2hex(random_bytes(4)) . '@example.test',
            'password'  => password_hash('unit-test-only', PASSWORD_DEFAULT),
        ]);
    }

    public function testReviewReplyJobIsHeldInSandboxAndNeverPosted(): void
    {
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $userId = self::aUserId();
        $accountId = 'gbp_test_' . bin2hex(random_bytes(4));
        $connId = db()->insert('connected_accounts', [
            'user_id'             => $userId,
            'gateway_provider'    => 'zernio',
            'account_type'        => 'organic_profile',
            'platform_name'       => 'google_business',
            'external_account_id' => $accountId,
            'display_name'        => 'GBP unit-test account',
            'status'              => 'connected',
        ]);

        try {
            $jobId = AsyncQueue::push($userId, 'zernio_review_reply', [
                'account_id' => $accountId,
                'review_id'  => $accountId . ':rev_1',
                'reply_text' => 'Thanks for the kind words!',
            ], null, 'test-review-reply:' . bin2hex(random_bytes(4)));
            self::assertGreaterThan(0, $jobId);

            AsyncQueue::processBatch(5, static function (string $l): void {});
            $job = db()->fetchOne('SELECT status, error_log FROM async_job_queue WHERE id = ?', [$jobId]);
            self::assertSame('failed', (string)$job['status']);
            self::assertStringStartsWith('SIMULATED:', (string)$job['error_log'], 'a sandbox reply must hold, not post');
        } finally {
            putenv('ADBOOSTER_FORCE_SANDBOX');
            db()->query("DELETE FROM async_job_queue WHERE job_type = 'zernio_review_reply' AND payload LIKE ?", ['%' . $accountId . '%']);
            db()->delete('connected_accounts', 'id = ?', [$connId]);
        }
    }

    public function testReviewReplyJobRefusesAccountsNotConnectedToTheUser(): void
    {
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        $userId = self::aUserId();
        try {
            // No connected_accounts row for this account id — ownership must fail first.
            $jobId = AsyncQueue::push($userId, 'zernio_review_reply', [
                'account_id' => 'not_connected_' . bin2hex(random_bytes(4)),
                'review_id'  => 'x:rev_9',
                'reply_text' => 'hi',
            ], null, 'test-review-reply-orphan:' . bin2hex(random_bytes(4)));

            AsyncQueue::processBatch(5, static function (string $l): void {});
            $job = db()->fetchOne('SELECT status, error_log FROM async_job_queue WHERE id = ?', [$jobId]);
            self::assertSame('failed', (string)$job['status']);
            self::assertStringContainsString('no longer connected', (string)$job['error_log']);
        } finally {
            putenv('ADBOOSTER_FORCE_SANDBOX');
            db()->query("DELETE FROM async_job_queue WHERE job_type = 'zernio_review_reply'");
        }
    }
}
