<?php declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use AdDestination;

/**
 * Meta destination contract (modules/ad_destination.php) — the validation
 * the create-ad page runs and the mapping the gateway dispatches on.
 */
final class AdDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/modules/ad_destination.php';
    }

    public function testNormalizeFallsBackToWebsite(): void
    {
        self::assertSame('website', AdDestination::normalize(''));
        self::assertSame('website', AdDestination::normalize('nonsense'));
        self::assertSame('lead_form', AdDestination::normalize(' LEAD_FORM '));
    }

    public function testMessagingDestinationMapping(): void
    {
        self::assertSame('whatsapp', AdDestination::messagingDestination('whatsapp'));
        self::assertSame('messenger', AdDestination::messagingDestination('messenger'));
        self::assertSame('instagram', AdDestination::messagingDestination('instagram'));
        self::assertSame('instagram', AdDestination::messagingDestination('instagram_direct'));
        self::assertSame('call', AdDestination::messagingDestination('call'));
        self::assertSame('call', AdDestination::messagingDestination('click_to_call'));
        self::assertNull(AdDestination::messagingDestination('website'));
        self::assertNull(AdDestination::messagingDestination('lead_form'));
        self::assertTrue(AdDestination::isMessaging('messenger'));
        self::assertFalse(AdDestination::isMessaging('website'));
    }

    public function testCtaNormalization(): void
    {
        self::assertSame('LEARN_MORE', AdDestination::normalizeCta(''));
        self::assertSame('LEARN_MORE', AdDestination::normalizeCta('nonsense'));
        self::assertSame('SHOP_NOW', AdDestination::normalizeCta(' shop_now '));
        self::assertSame('GET_QUOTE', AdDestination::normalizeCta('get_quote'));
        self::assertArrayHasKey('SIGN_UP', AdDestination::CTAS);
    }

    public function testApplyUtmAppendsAndPreservesFragment(): void
    {
        $utm = AdDestination::utmParams([
            'utm_source' => 'facebook', 'utm_medium' => 'cpc', 'utm_campaign' => 'summer launch',
        ]);
        self::assertSame(
            'https://x.co/offer?utm_source=facebook&utm_medium=cpc&utm_campaign=summer+launch',
            AdDestination::applyUtm('https://x.co/offer', $utm)
        );
        self::assertSame(
            'https://x.co/offer?a=1&utm_source=facebook#top',
            AdDestination::applyUtm('https://x.co/offer?a=1#top', ['utm_source' => 'facebook'])
        );
    }

    public function testApplyUtmNeverOverwritesExistingTags(): void
    {
        self::assertSame(
            'https://x.co/offer?utm_source=hand',
            AdDestination::applyUtm('https://x.co/offer?utm_source=hand', ['utm_source' => 'facebook'])
        );
        // No UTM, empty params, or an invalid URL pass through untouched.
        self::assertSame('https://x.co/offer', AdDestination::applyUtm('https://x.co/offer', []));
        self::assertSame('not-a-url', AdDestination::applyUtm('not-a-url', ['utm_source' => 'facebook']));
        self::assertSame([], AdDestination::utmParams(['utm_source' => '  ', 'utm_medium' => '']));
    }

    public function testWebsiteRequiresValidUrl(): void
    {
        $ok = AdDestination::validate('website', 'meta', ['destination_url' => 'https://adsbooster.net/offer']);
        self::assertSame([], $ok);

        $bad = AdDestination::validate('website', 'meta', ['destination_url' => 'not-a-url']);
        self::assertNotEmpty($bad);
    }

    public function testMessagingDestinationRejectedOffMeta(): void
    {
        foreach (['whatsapp', 'messenger', 'instagram', 'call', 'lead_form'] as $type) {
            $errors = AdDestination::validate($type, 'google', []);
            self::assertNotEmpty($errors, "expected {$type} to be rejected on google");
        }
        // Website is fine everywhere.
        self::assertSame([], AdDestination::validate('website', 'google', ['destination_url' => 'https://x.co']));
    }

    public function testWhatsAppNetworkForcesWhatsappDestination(): void
    {
        // 'website' on the WhatsApp network means CTWA (its only mode).
        self::assertSame([], AdDestination::validate('website', 'whatsapp', ['destination_url' => 'https://x.co']));
        self::assertSame([], AdDestination::validate('whatsapp', 'whatsapp', []));
        $errors = AdDestination::validate('messenger', 'whatsapp', []);
        self::assertNotEmpty($errors);
        $errors = AdDestination::validate('lead_form', 'whatsapp', []);
        self::assertNotEmpty($errors);
    }

    public function testCallRequiresE164PhoneAndLandingUrl(): void
    {
        $ok = AdDestination::validate('call', 'meta', [
            'phone_number'   => '+1 555 123 4567',
            'destination_url' => 'https://adsbooster.net/contact',
        ]);
        self::assertSame([], $ok);

        $noPhone = AdDestination::validate('call', 'meta', ['destination_url' => 'https://adsbooster.net']);
        self::assertNotEmpty($noPhone);

        $badPhone = AdDestination::validate('call', 'meta', [
            'phone_number'    => '12ab',
            'destination_url' => 'https://adsbooster.net',
        ]);
        self::assertNotEmpty($badPhone);

        $noUrl = AdDestination::validate('call', 'meta', ['phone_number' => '+15551234567']);
        self::assertNotEmpty($noUrl);
    }

    public function testLeadFormRequiresNamePrivacyQuestionsAndUrl(): void
    {
        $base = [
            'lead_form_name'       => 'Demo request',
            'lead_form_privacy_url' => 'https://adsbooster.net/privacy',
            'lead_form_questions'  => ['EMAIL', 'FULL_NAME'],
            'destination_url'      => 'https://adsbooster.net/demo',
        ];
        self::assertSame([], AdDestination::validate('lead_form', 'meta', $base));

        $noQuestions = $base;
        $noQuestions['lead_form_questions'] = ['BOGUS_TYPE'];
        self::assertNotEmpty(AdDestination::validate('lead_form', 'meta', $noQuestions));

        $noPrivacy = $base;
        $noPrivacy['lead_form_privacy_url'] = '';
        self::assertNotEmpty(AdDestination::validate('lead_form', 'meta', $noPrivacy));

        $noName = $base;
        $noName['lead_form_name'] = '';
        self::assertNotEmpty(AdDestination::validate('lead_form', 'meta', $noName));
    }

    public function testNormalizeQuestionsKeepsPrefilledTypesInStableOrder(): void
    {
        self::assertSame(
            ['FULL_NAME', 'EMAIL', 'PHONE'],
            AdDestination::normalizeQuestions(['phone', 'email', 'full_name', 'hacker'])
        );
        self::assertSame([], AdDestination::normalizeQuestions(['nope']));
        self::assertSame([], AdDestination::normalizeQuestions([]));
    }

    public function testSpecBlockStoresNothingForWebsite(): void
    {
        self::assertSame([], AdDestination::specBlock('website', ['destination_url' => 'https://x.co']));
    }

    public function testPageDestinationsForcePageVisitsGoalAndDestinationType(): void
    {
        self::assertSame('page_visits', AdDestination::goalFor('facebook_page'));
        self::assertSame('page_visits', AdDestination::goalFor('instagram_profile'));
        self::assertSame('FACEBOOK_PAGE', AdDestination::destinationTypeFor('facebook_page'));
        self::assertSame('INSTAGRAM_PROFILE', AdDestination::destinationTypeFor('instagram_profile'));
        self::assertNull(AdDestination::goalFor('website'));
        self::assertNull(AdDestination::destinationTypeFor('website'));
        self::assertNull(AdDestination::messagingDestination('facebook_page'));
        // Page destinations are Meta-only, like every non-website type.
        self::assertNotEmpty(AdDestination::validate('facebook_page', 'google', []));
        self::assertSame([], AdDestination::validate('facebook_page', 'meta', []));
        // …and they store the destination block for the worker.
        self::assertSame('facebook_page', AdDestination::specBlock('facebook_page', [])['destination_type']);
    }

    public function testLeadFormForcesLeadGenerationGoal(): void
    {
        self::assertSame('lead_generation', AdDestination::goalFor('lead_form'));
        self::assertNull(AdDestination::destinationTypeFor('lead_form'));
    }

    public function testEveryTypeHasALabelAndMessagingMapIsComplete(): void
    {
        $labels = AdDestination::labels();
        foreach (AdDestination::TYPES as $type) {
            self::assertArrayHasKey($type, $labels, "missing label for {$type}");
            self::assertNotSame('', $labels[$type]);
        }
        // Messaging destinations: exactly the four conversation/dial types.
        $messaging = array_values(array_filter(AdDestination::TYPES, 'AdDestination::isMessaging'));
        sort($messaging);
        self::assertSame(['call', 'instagram', 'messenger', 'whatsapp'], $messaging);
    }

    /** Valid lead-form inputs, per the V2 lead-forms doc (name ≤200,
     *  privacy URL, ≥1 prefilled question, landing link on the ad). */
    private static function leadFormFields(): array
    {
        return [
            'destination_url'       => 'https://example.test/offer',
            'lead_form_name'        => 'Demo request form',
            'lead_form_privacy_url' => 'https://example.test/privacy',
            'lead_form_questions'   => ['EMAIL'],
        ];
    }

    public function testLeadFormAllowedOnMetaAndLinkedIn(): void
    {
        // The V2 lead-forms endpoint serves platform 'meta' AND 'linkedin'
        // (doc: "The same endpoint serves LinkedIn Ads … platform must match
        // the network of accountId").
        self::assertSame([], AdDestination::validate('lead_form', 'meta', self::leadFormFields()));
        self::assertSame([], AdDestination::validate('lead_form', 'linkedin', self::leadFormFields()));
    }

    public function testLeadFormRejectedOnOtherNetworks(): void
    {
        foreach (['google', 'tiktok', 'pinterest', 'x', 'reddit', 'openai', 'microsoft_ads', 'amazon', 'apple', 'trade_desk', 'snapchat'] as $net) {
            $errors = AdDestination::validate('lead_form', $net, self::leadFormFields());
            self::assertNotSame([], $errors, "lead_form must be rejected on {$net}");
        }
        // The WhatsApp network is Click-to-WhatsApp by definition — its
        // early return refuses any foreign destination type.
        $waErrors = AdDestination::validate('lead_form', 'whatsapp', self::leadFormFields());
        self::assertNotSame([], $waErrors);
    }

    public function testMessagingStayMetaOnlyEvenOnLinkedIn(): void
    {
        // Lead forms are the ONLY non-website type LinkedIn may run; the
        // messaging destinations remain Meta-only (click-to-chat semantics).
        foreach (['messenger', 'instagram', 'call', 'facebook_page', 'instagram_profile'] as $type) {
            self::assertNotSame([], AdDestination::validate($type, 'linkedin', ['destination_url' => 'https://example.test']));
        }
        self::assertNotSame([], AdDestination::validate('messenger', 'google', ['destination_url' => 'https://example.test']));
    }

    public function testSpecBlockForMessagingCallAndLeadForm(): void
    {
        $msg = AdDestination::specBlock('messenger', ['welcome_message' => 'Hi there!']);
        self::assertSame('messenger', $msg['destination_type']);
        self::assertSame('Hi there!', $msg['welcome_message']);

        $call = AdDestination::specBlock('call', ['phone_number' => '+1 (555) 123-4567']);
        self::assertSame('+15551234567', $call['phone_number']);

        $lead = AdDestination::specBlock('lead_form', [
            'lead_form_name'       => 'Demo',
            'lead_form_privacy_url' => 'https://adsbooster.net/privacy',
            'lead_form_questions'  => ['EMAIL'],
        ]);
        self::assertSame('lead_form', $lead['destination_type']);
        self::assertSame('Demo', $lead['lead_form']['name']);
        self::assertSame(['EMAIL'], $lead['lead_form']['questions']);
    }
}
