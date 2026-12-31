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

    public function testAllThirteenAdNetworksMapToDocumentedConnectionPlatforms(): void
    {
        // The V2 connections platform universe (OpenAPI, POST /connections)
        // carries one '*ads' connection platform per supported ad network —
        // every create-ad chip must resolve to one of them.
        $expected = [
            'meta'          => 'metaads',
            'google'        => 'googleads',
            'linkedin'      => 'linkedinads',
            'tiktok'        => 'tiktokads',
            'pinterest'     => 'pinterestads',
            'x'             => 'xads',
            'openai'        => 'openaiads',
            'reddit'        => 'redditads',
            'microsoft_ads' => 'microsoftads',
            'amazon'        => 'amazonads',
            'trade_desk'    => 'tradedeskads',
            'snapchat'      => 'snapchatads',
            'apple'         => 'appleads',
        ];
        foreach ($expected as $chip => $connectionPlatform) {
            self::assertSame(
                $connectionPlatform,
                ThirdPartyGateway::zernioAdsConnectionPlatform($chip),
                "create-ad chip '{$chip}' must connect as '{$connectionPlatform}'"
            );
        }
        // Aliases the UI and API also use.
        self::assertSame('xads', ThirdPartyGateway::zernioAdsConnectionPlatform('twitter'));
        self::assertSame('tradedeskads', ThirdPartyGateway::zernioAdsConnectionPlatform('tradedesk'));
        self::assertSame('metaads', ThirdPartyGateway::zernioAdsConnectionPlatform('whatsapp'));
    }

    public function testTradeDeskAccountSegmentMatchesTheDocumentedPlatformName(): void
    {
        // GET /ad-accounts platform enum uses the plain 'tradedesk' name —
        // the account-matching segment must resolve to exactly that (the old
        // default passed the raw 'trade_desk' through and never matched).
        self::assertSame('tradedesk', ThirdPartyGateway::zernioPlatformSegment('trade_desk'));
        self::assertSame('tradedesk', ThirdPartyGateway::zernioPlatformSegment('tradedesk'));
        // Plain-name segments for the networks the enum spells plainly.
        self::assertSame('twitter', ThirdPartyGateway::zernioPlatformSegment('x'));
        self::assertSame('redditads', ThirdPartyGateway::zernioPlatformSegment('reddit'));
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

    public function testGatewayConfigUsesTheDocumentedV2Root(): void
    {
        // The config base_url is informational (makeV2Request pins
        // api.zernio.com/v2), but it must not advertise the deprecated
        // V1 root — pin the documented V2 root here.
        self::assertSame('https://api.zernio.com/v2', ThirdPartyGateway::getGatewayConfig('zernio')['base_url']);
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
