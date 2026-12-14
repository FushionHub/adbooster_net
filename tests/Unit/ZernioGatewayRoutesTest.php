<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

#[CoversClass(ThirdPartyGateway::class)]
final class ZernioGatewayRoutesTest extends TestCase
{
    public function testPaidPlatformAliasesUseZernioAccountSlugs(): void
    {
        self::assertSame('snapchatads', ThirdPartyGateway::zernioPlatformSegment('snapchat'));
        self::assertSame('microsoftads', ThirdPartyGateway::zernioPlatformSegment('microsoft_ads'));
        self::assertSame('facebook', ThirdPartyGateway::zernioPlatformSegment('whatsapp'));
        self::assertSame('googlebusiness', ThirdPartyGateway::zernioPlatformSegment('google_business'));
        self::assertSame('googleads', ThirdPartyGateway::zernioPlatformSegment('google_ads'));
    }

    public function testConversionRequiresVerifiedAccountAndDestinationIds(): void
    {
        $withoutAccount = ThirdPartyGateway::sendConversionEvent([
            'pixel_id' => 'pixel-123',
            'event' => 'Purchase',
        ]);
        self::assertFalse($withoutAccount['success']);
        self::assertSame(400, $withoutAccount['status_code']);

        $withoutDestination = ThirdPartyGateway::sendConversionEvent([
            'account_id' => 'verified-zernio-account',
            'event' => 'Purchase',
        ]);
        self::assertFalse($withoutDestination['success']);
        self::assertSame(400, $withoutDestination['status_code']);
    }

    public function testLegacyGatewayUsesTheDocumentedV1Root(): void
    {
        self::assertSame('https://zernio.com/api', ThirdPartyGateway::getGatewayConfig('zernio')['base_url']);
    }

    public function testOfficialSdkBuildsTheV2TrackingRouteAndPayload(): void
    {
        $event = new \Zernio\V2\Model\CreateConversionsRequestEventsInner([
            'event_name' => 'Purchase',
            'event_time' => 1700000000,
            'source_url' => 'https://example.test/checkout',
        ]);
        $payload = new \Zernio\V2\Model\CreateConversionsRequest([
            'account_id' => 'zernio-account',
            'destination_id' => 'pixel-123',
            'events' => [$event],
        ]);
        $client = new \Zernio\V2\Client\ZernioV2Client(['apiKey' => 'unit-test-key']);
        $api = $client->api(\Zernio\V2\Api\TrackingApi::class);
        $request = $api->createConversionsRequest($payload);

        self::assertSame('https://api.zernio.com/v2/tracking/conversions', (string)$request->getUri());
        $body = (string)$request->getBody();
        self::assertStringContainsString('"accountId":"zernio-account"', $body);
        self::assertStringContainsString('"destinationId":"pixel-123"', $body);
        self::assertStringContainsString('"eventName":"Purchase"', $body);
    }
}
