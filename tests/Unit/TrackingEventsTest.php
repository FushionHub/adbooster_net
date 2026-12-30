<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';
require_once __DIR__ . '/../../modules/server_tracking.php';

#[CoversClass(ServerTrackingEngine::class)]
#[CoversClass(ThirdPartyGateway::class)]
final class TrackingEventsTest extends TestCase
{
    // ── Click-id capture (landing URL → user.clickIds) ──────────────────

    public function testLandingUrlClickIdsMapToDocumentedKeys(): void
    {
        $ids = ServerTrackingEngine::extractClickIds(
            'https://shop.example/offer?fbclid=abc123&gclid=g1&ttclid=t1&msclkid=m1&twclid=x1&li_fat_id=l1&epik=e1&rdt_cid=r1&ScCid=s1&utm_source=meta'
        );

        self::assertSame('g1', $ids['gclid']);
        self::assertSame('t1', $ids['ttclid']);
        self::assertSame('m1', $ids['msclkid']);
        self::assertSame('x1', $ids['twclid']);
        self::assertSame('l1', $ids['li_fat_id']);
        self::assertSame('e1', $ids['epik']);
        self::assertSame('r1', $ids['rdt_cid']);
        // ScCid is matched case-insensitively to the documented sccid key.
        self::assertSame('s1', $ids['sccid']);
        // fbclid is converted to Meta's documented fbc shape.
        self::assertMatchesRegularExpression('/^fb\.\d+\.abc123$/', $ids['fbc']);
        // Unknown parameters (utm_*) are never forwarded as click ids.
        self::assertArrayNotHasKey('utm_source', $ids);
    }

    public function testWhatsAppCtwaClidIsCapturedAndForwarded(): void
    {
        $ids = ServerTrackingEngine::extractClickIds('https://shop.example/wa?ctwa_clid=CAIZ2elB');
        self::assertSame('CAIZ2elB', $ids['ctwa_clid']);

        // An already-formatted fbc is not re-wrapped.
        $formatted = ServerTrackingEngine::extractClickIds('https://shop.example/?fbclid=fb.1700000000.xyz');
        self::assertSame('fb.1700000000.xyz', $formatted['fbc']);

        // Explicit extras win over the URL and are length-capped.
        $merged = ServerTrackingEngine::extractClickIds(
            'https://shop.example/?gclid=from-url',
            ['gclid' => 'from-client', str_repeat('k', 40) => str_repeat('v', 400), 'bad' => []]
        );
        self::assertSame('from-client', $merged['gclid']);
        self::assertSame(32, strlen((string)array_key_last($merged)));
        self::assertLessThanOrEqual(256, strlen((string)end($merged)));
    }

    public function testExtractClickIdsIsSafeOnGarbageInput(): void
    {
        self::assertSame([], ServerTrackingEngine::extractClickIds(''));
        self::assertSame([], ServerTrackingEngine::extractClickIds('not a url at all'));
        self::assertSame([], ServerTrackingEngine::extractClickIds('https://x.test/?gclid='));
        self::assertSame([], ServerTrackingEngine::extractClickIds('https://x.test/', ['nested' => ['a' => 1]]));
    }

    // ── Event builder (POST /v2/tracking/events contract) ───────────────

    public function testBuildTrackingEventNormalisesTimeAndRequiredFields(): void
    {
        $event = ThirdPartyGateway::buildTrackingEvent([
            'event_name'  => '  Purchase  ',
            'event_time'  => 1766000000000, // milliseconds
            'event_id'    => 'ord_1',
            'value'       => '49.9',
            'currency'    => 'eur',
            'source_url'  => 'https://shop.example/checkout',
            'action_source' => 'browser', // not in the documented enum
        ]);

        self::assertSame('Purchase', $event['eventName']);
        self::assertSame(1766000000, $event['eventTime'], 'millisecond timestamps must be converted to unix seconds');
        self::assertSame('ord_1', $event['eventId']);
        self::assertSame(49.9, $event['value']);
        self::assertSame('EUR', $event['currency']);
        self::assertSame('web', $event['actionSource'], 'unknown action sources fall back to web');
        self::assertSame('https://shop.example/checkout', $event['sourceUrl']);
        self::assertSame([], array_diff(['eventName', 'eventTime', 'eventId', 'user'], array_keys($event)));
    }

    public function testBuildTrackingEventCarriesClickIdsAndVisitorId(): void
    {
        $event = ThirdPartyGateway::buildTrackingEvent([
            'event_id'   => 'lead_1',
            'visitor_id' => 'v123',
            'click_ids'  => ['ctwa_clid' => 'CAIZ2elB', 'gclid' => 'g1'],
            'user'       => ['email' => 'a@b.test', 'ipAddress' => '203.0.113.7', 'em' => 'not-a-user-field'],
        ]);

        self::assertSame('v123', $event['user']['visitorId']);
        self::assertSame(['ctwa_clid' => 'CAIZ2elB', 'gclid' => 'g1'], $event['user']['clickIds']);
        self::assertSame('a@b.test', $event['user']['email']);
        self::assertArrayNotHasKey('em', $event['user'], 'only documented user fields are sent');
    }

    public function testMessagingContextRequiresAChannelAndSetsBusinessMessaging(): void
    {
        $withoutChannel = ThirdPartyGateway::buildTrackingEvent([
            'event_id'  => 'm1',
            'messaging' => ['pageId' => '123'],
        ]);
        self::assertArrayNotHasKey('messaging', $withoutChannel, 'a messaging object without channel must not be attached (400 on the API)');

        $withChannel = ThirdPartyGateway::buildTrackingEvent([
            'event_id'  => 'm2',
            'messaging' => ['channel' => 'whatsapp', 'pageId' => '123', 'ctwaClid' => 'CAIZ2elB', 'evil' => 'dropped'],
        ]);
        self::assertSame('business_messaging', $withChannel['actionSource']);
        self::assertSame('whatsapp', $withChannel['messaging']['channel']);
        self::assertSame('CAIZ2elB', $withChannel['messaging']['ctwaClid']);
        self::assertArrayNotHasKey('evil', $withChannel['messaging'], 'only documented messaging fields pass through');
    }

    // ── sendTrackingEvent refusals + sandbox hold ───────────────────────

    public function testSendTrackingEventRefusesWithoutProfileOrEvents(): void
    {
        $noProfile = ThirdPartyGateway::sendTrackingEvent(['event' => ['event_name' => 'Lead']]);
        self::assertFalse($noProfile['success']);
        self::assertSame(400, $noProfile['status_code']);
        self::assertStringContainsString('profileId', (string)$noProfile['error']);

        $noEvents = ThirdPartyGateway::sendTrackingEvent(['profile_id' => 'prof_1']);
        self::assertFalse($noEvents['success']);
        self::assertSame(400, $noEvents['status_code']);

        $wrongShape = ThirdPartyGateway::sendTrackingEvent(['profile_id' => 'prof_1', 'events' => ['not-an-object']]);
        self::assertFalse($wrongShape['success']);
    }

    public function testSendTrackingEventIsSimulatedInSandboxAndNeverReal(): void
    {
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        try {
            $res = ThirdPartyGateway::sendTrackingEvent([
                'profile_id' => 'prof_sandbox',
                'event'      => ['event_name' => 'Purchase', 'event_id' => 'ord_9', 'value' => 10, 'currency' => 'USD'],
            ]);
            self::assertTrue($res['success']);
            self::assertTrue((bool)($res['data']['simulated'] ?? false), 'a sandbox answer must be flagged simulated');
            self::assertSame(202, $res['status_code']);
        } finally {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        }
    }

    public function testRoutingSetupRefusesCleanlyWithoutAProfile(): void
    {
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        try {
            $report = ServerTrackingEngine::enableAdAccountRouting(0);
            self::assertFalse($report['success']);
            self::assertNotSame([], $report['errors']);
        } finally {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        }
    }

    public function testRoutingSetupInSandboxPersistsNothingAndSaysSo(): void
    {
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
        try {
            $before = (int)(db()->fetchOne('SELECT COUNT(*) AS c FROM tracking_forwarding_rules WHERE user_id = ?', [1])['c'] ?? 0);
            $report = ServerTrackingEngine::enableAdAccountRouting(1);
            $after = (int)(db()->fetchOne('SELECT COUNT(*) AS c FROM tracking_forwarding_rules WHERE user_id = ?', [1])['c'] ?? 0);

            self::assertTrue($report['success']);
            self::assertTrue($report['simulated'], 'a sandbox turn-on must be reported as simulated');
            self::assertArrayHasKey('message', $report);
            self::assertSame($before, $after, 'simulated routing must never be persisted as real');
        } finally {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        }
    }

    // ── KPI summary (§8.4 dashboard figures) ────────────────────────────

    public function testKpiSummaryBucketsStatusesValuesAndNamesHonestly(): void
    {
        $token = 'px_kpi_' . bin2hex(random_bytes(8));
        $pixelId = db()->insert('server_tracking_pixels', [
            'user_id'     => 1,
            'pixel_token' => $token,
            'name'        => 'KPI unit-test pixel',
            'is_active'   => 1,
        ]);
        $ids = [];
        try {
            $fixtures = [
                ['Purchase', 'gateway_dispatched (202)', ['value' => 50, 'currency' => 'USD']],
                ['Purchase', 'gateway_dispatched (202) [stored, no routing yet]', ['value' => 25, 'currency' => 'USD']],
                ['Lead', 'queued', []],
                ['Lead', 'simulated', []],
                ['Lead', 'error (HTTP 500): provider', []],
                ['ViewContent', '', ['value' => 10, 'currency' => 'eur']],
            ];
            foreach ($fixtures as [$name, $status, $custom]) {
                $ids[] = db()->insert('server_tracking_events', [
                    'pixel_id'            => $pixelId,
                    'user_id'             => 1,
                    'event_name'          => $name,
                    'event_id'            => 'evt_kpi_' . bin2hex(random_bytes(4)),
                    'user_data_hashed'    => '{}',
                    'custom_data'         => json_encode($custom),
                    'meta_capi_status'    => $status !== '' ? $status : 'queued',
                    'tiktok_events_status' => 'queued',
                    'delivery_status'     => $status !== '' ? $status : null,
                ]);
            }

            $k = ServerTrackingEngine::kpiSummary(1);
            self::assertSame(6, $k['total']);
            self::assertSame(2, $k['accepted'], 'gateway_dispatched rows count as accepted');
            self::assertSame(1, $k['unrouted'], 'the accepted-but-unrouted row is surfaced separately');
            self::assertSame(2, $k['queued'], 'explicit queued + empty-status (falls back to queued legacy status)');
            self::assertSame(1, $k['simulated']);
            self::assertSame(1, $k['errors']);
            self::assertSame(75.0, $k['value_totals']['USD'] ?? null);
            self::assertSame(10.0, $k['value_totals']['EUR'] ?? null, 'currencies are bucketed separately');
            self::assertSame(3, $k['by_name']['Lead'] ?? null);
            self::assertSame(2, $k['by_name']['Purchase'] ?? null);
        } finally {
            db()->query('DELETE FROM server_tracking_events WHERE pixel_id = ?', [$pixelId]);
            db()->query('DELETE FROM server_tracking_pixels WHERE id = ?', [$pixelId]);
        }
    }

    public function testKpiSummaryForUnknownUserIsZeroedNotNegative(): void
    {
        $k = ServerTrackingEngine::kpiSummary(-42);
        self::assertSame(0, $k['total']);
        self::assertSame([], $k['by_name']);
    }

    // ── Event-row persistence of attribution ────────────────────────────

    public function testTrackEventPersistsClickIdsVisitorAndConsent(): void
    {
        $token = 'px_track_' . bin2hex(random_bytes(8));
        $pixelId = db()->insert('server_tracking_pixels', [
            'user_id'     => 1,
            'pixel_token' => $token,
            'name'        => 'Attribution unit-test pixel',
            'is_active'   => 1,
        ]);

        try {
            $res = ServerTrackingEngine::trackEvent(
                $token,
                'Lead',
                ['email' => 'attr@example.test'],
                ['value' => 5, 'currency' => 'USD'],
                'https://shop.example/landing?ctwa_clid=CAIZ999&gclid=g99',
                [
                    'click_ids'     => ['fbclid' => 'extra-fb'],
                    'visitor_id'    => 'v-attr-1',
                    'consent'       => ['adUserData' => 'GRANTED', 'adStorage' => 'DENIED'],
                    'action_source' => 'web',
                ]
            );

            self::assertTrue((bool)($res['success'] ?? false), (string)($res['error'] ?? ''));
            $row = db()->fetchOne('SELECT * FROM server_tracking_events WHERE id = ?', [(int)$res['log_id']]);
            self::assertIsArray($row);

            $clickIds = json_decode((string)$row['click_ids_json'], true) ?: [];
            self::assertSame('CAIZ999', $clickIds['ctwa_clid'], 'ctwa_clid must be read from the landing URL');
            self::assertSame('g99', $clickIds['gclid']);
            self::assertStringStartsWith('fb.', $clickIds['fbc'], 'the client fbclid must be converted to fbc shape');
            self::assertSame('v-attr-1', $row['visitor_id']);
            self::assertSame('GRANTED', (json_decode((string)$row['consent_json'], true) ?: [])['adUserData'] ?? null);
            self::assertSame('queued', $row['delivery_status'], 'a queued event must never read as sent');
            self::assertSame('queued', $row['meta_capi_status']);
        } finally {
            db()->query('DELETE FROM server_tracking_events WHERE pixel_id = ?', [$pixelId]);
            db()->query('DELETE FROM server_tracking_pixels WHERE id = ?', [$pixelId]);
        }
    }
}
