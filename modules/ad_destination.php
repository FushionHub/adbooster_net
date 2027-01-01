<?php declare(strict_types=1);

/**
 * Meta ad destination contract (Zernio V2).
 *
 * One definition of where a Meta ad sends the viewer — Website, WhatsApp,
 * Messenger, Instagram Direct, a phone call, or an instant Lead Form — used
 * by the create-ad page (validation + storage) and mapped to the gateway's
 * `POST /v2/ad-accounts/{id}/ads` vs `…/messaging-ads` payloads by
 * ThirdPartyGateway::launchPaidCampaign().
 *
 * Pure functions only: no DB, no gateway calls, so unit tests can cover it.
 *
 * Zernio V2 facts this encodes (docs.zernio.com/platforms/meta-ads):
 *  - messaging-ads `destinations` accepts whatsapp | messenger | instagram | call
 *  - `call` requires phoneNumber (E.164) AND linkUrl (a real page, not tel:)
 *  - lead-form ads go on the plain ads endpoint with goal "lead_generation"
 *    and `leadGenFormId`; linkUrl is required
 *  - welcomeMessage = {text, prefillText}
 */
final class AdDestination
{
    /** Every destination type the UI offers. */
    public const TYPES = ['website', 'facebook_page', 'instagram_profile', 'whatsapp', 'messenger', 'instagram', 'call', 'lead_form'];

    /** Dispatch networks where a non-website destination is meaningful. */
    public const META_NETWORKS = ['meta', 'whatsapp'];

    /** Prefilled Meta question types a lead form may ask (V2 LeadFormRequest). */
    public const LEAD_QUESTIONS = ['FULL_NAME', 'EMAIL', 'PHONE'];

    /** CTA button types the ads endpoint accepts (callToAction enum). */
    public const CTAS = [
        'LEARN_MORE'  => 'Learn more',
        'SHOP_NOW'    => 'Shop now',
        'SIGN_UP'     => 'Sign up',
        'GET_QUOTE'   => 'Get quote',
        'CONTACT_US'  => 'Contact us',
        'CALL_NOW'    => 'Call now',
        'APPLY_NOW'   => 'Apply now',
        'BOOK_NOW'    => 'Book now',
        'DOWNLOAD'    => 'Download',
        'SUBSCRIBE'   => 'Subscribe',
        'SEND_MESSAGE' => 'Send message',
        'GET_OFFER'   => 'Get offer',
    ];

    /** Coerce an arbitrary CTA input to a known enum value (default LEARN_MORE). */
    public static function normalizeCta(string $cta): string
    {
        $c = strtoupper(trim($cta));
        return isset(self::CTAS[$c]) ? $c : 'LEARN_MORE';
    }

    /**
     * The UTM block from raw form fields (only non-empty, length-capped).
     *
     * @param array<string,mixed> $fields utm_source / utm_medium / utm_campaign
     * @return array<string,string>
     */
    public static function utmParams(array $fields): array
    {
        $out = [];
        foreach (['utm_source', 'utm_medium', 'utm_campaign'] as $key) {
            $v = trim((string)($fields[$key] ?? ''));
            if ($v !== '') {
                $out[$key] = mb_substr($v, 0, 100);
            }
        }
        return $out;
    }

    /**
     * Append UTM parameters to a URL for dispatch. Existing query values
     * win (never overwrite a hand-tagged URL); a #fragment stays last.
     * Invalid/empty URLs pass through untouched.
     *
     * @param array<string,string> $utm utmParams() output
     */
    public static function applyUtm(string $url, array $utm): string
    {
        $url = trim($url);
        if ($url === '' || $utm === [] || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return $url;
        }
        $fragment = '';
        $hashPos = strpos($url, '#');
        if ($hashPos !== false) {
            $fragment = substr($url, $hashPos);
            $url = substr($url, 0, $hashPos);
        }
        $existing = [];
        $qPos = strpos($url, '?');
        if ($qPos !== false) {
            parse_str(substr($url, $qPos + 1), $existing);
        }
        $add = [];
        foreach ($utm as $key => $value) {
            if (!isset($existing[$key]) && $value !== '') {
                $add[$key] = $value;
            }
        }
        if ($add === []) {
            return $url . $fragment;
        }
        $sep = $qPos === false ? '?' : '&';
        return $url . $sep . http_build_query($add) . $fragment;
    }

    /** UI labels, keyed by type. */
    public static function labels(): array
    {
        return [
            'website'         => 'Website',
            'facebook_page'   => 'Facebook Page',
            'instagram_profile' => 'Instagram Profile',
            'whatsapp'        => 'WhatsApp',
            'messenger'       => 'Messenger',
            'instagram'       => 'Instagram Direct',
            'call'            => 'Phone Call',
            'lead_form'       => 'Lead Form',
        ];
    }

    /**
     * Fixed V2 `goal` a destination dictates on POST …/ads (null = keep the
     * campaign objective). Page destinations force page_visits; instant
     * forms force lead_generation.
     */
    public static function goalFor(string $type): ?string
    {
        return match (self::normalize($type)) {
            'facebook_page', 'instagram_profile' => 'page_visits',
            'lead_form'                          => 'lead_generation',
            default                              => null,
        };
    }

    /**
     * V2 `destinationType` for page-landing ads (Meta only), else null.
     */
    public static function destinationTypeFor(string $type): ?string
    {
        return match (self::normalize($type)) {
            'facebook_page'   => 'FACEBOOK_PAGE',
            'instagram_profile' => 'INSTAGRAM_PROFILE',
            default           => null,
        };
    }

    /** Input aliases accepted from older payloads / API clients. */
    private const ALIASES = [
        'instagram_direct' => 'instagram',
        'ig_direct'        => 'instagram',
        'click_to_call'    => 'call',
        'phone'            => 'call',
        'ctwa'             => 'whatsapp',
        'leadgen'          => 'lead_form',
    ];

    /** Coerce an arbitrary input to a known type (default website). */
    public static function normalize(string $type): string
    {
        $t = strtolower(trim($type));
        $t = self::ALIASES[$t] ?? $t;
        return in_array($t, self::TYPES, true) ? $t : 'website';
    }

    /**
     * The messaging-ads destination token for a type, or null when the
     * campaign is not a messaging ad (website / lead_form use /ads).
     */
    public static function messagingDestination(string $type): ?string
    {
        return match (self::normalize($type)) {
            'whatsapp'  => 'whatsapp',
            'messenger' => 'messenger',
            'instagram' => 'instagram',
            'call'      => 'call',
            default     => null,
        };
    }

    /** True when the type opens a conversation / dialler (messaging-ads op). */
    public static function isMessaging(string $type): bool
    {
        return self::messagingDestination($type) !== null;
    }

    /**
     * Validate the destination block of a campaign form.
     *
     * @param string $type     Raw destination_type from the request.
     * @param string $platform Selected dispatch network key (meta, google, …).
     * @param array  $fields   destination_url, phone_number, welcome_message,
     *                         lead_form_name, lead_form_privacy_url,
     *                         lead_form_questions (string[]).
     * @return string[] Human-readable errors; empty when valid.
     */
    public static function validate(string $type, string $platform, array $fields): array
    {
        $type     = self::normalize($type);
        $platform = strtolower(trim($platform));
        $errors   = [];

        // The dedicated WhatsApp network is always Click-to-WhatsApp: an
        // unset/website destination simply means CTWA (the only mode it
        // has) — only a foreign destination type is an error.
        if ($platform === 'whatsapp') {
            if (!in_array($type, ['website', 'whatsapp'], true)) {
                $errors[] = 'WhatsApp campaigns open a WhatsApp conversation — set the destination to WhatsApp.';
            }
            return $errors;
        }

        if ($type === 'lead_form') {
            // Instant forms serve Meta AND LinkedIn (the V2 lead-forms
            // endpoint takes platform 'meta' | 'linkedin' — the form must
            // match the network of the ad account).
            if (!in_array($platform, ['meta', 'linkedin'], true)) {
                $errors[] = 'Lead-form ads are available on Meta and LinkedIn campaigns — other networks always link to a website.';
                return $errors;
            }
        } elseif ($type !== 'website' && !in_array($platform, self::META_NETWORKS, true)) {
            $errors[] = 'Messaging and call destinations are only available on Meta campaigns — other networks always link to a website.';
            return $errors;
        }

        $url = trim((string)($fields['destination_url'] ?? ''));

        switch ($type) {
            case 'website':
                if (!filter_var($url, FILTER_VALIDATE_URL)) {
                    $errors[] = 'Please enter a valid destination URL.';
                }
                break;

            case 'whatsapp':
            case 'messenger':
            case 'instagram':
                $welcome = trim((string)($fields['welcome_message'] ?? ''));
                if (mb_strlen($welcome) > 500) {
                    $errors[] = 'The welcome message must be 500 characters or fewer.';
                }
                break;

            case 'call':
                $digits = (string)preg_replace('/[\s\-().]/', '', (string)($fields['phone_number'] ?? ''));
                if (!preg_match('/^\+?[1-9][0-9]{6,14}$/', $digits)) {
                    $errors[] = 'Enter a valid phone number in international format (e.g. +15551234567).';
                }
                if (!filter_var($url, FILTER_VALIDATE_URL)) {
                    $errors[] = 'A landing page URL is required alongside the phone number (the call button dials, the link still needs a page).';
                }
                break;

            case 'lead_form':
                $name = trim((string)($fields['lead_form_name'] ?? ''));
                if ($name === '' || mb_strlen($name) > 200) {
                    $errors[] = 'Give the lead form a name (200 characters or fewer).';
                }
                if (!filter_var((string)($fields['lead_form_privacy_url'] ?? ''), FILTER_VALIDATE_URL)) {
                    $errors[] = 'A privacy policy URL is required on the lead form.';
                }
                $questions = self::normalizeQuestions((array)($fields['lead_form_questions'] ?? []));
                if ($questions === []) {
                    $errors[] = 'Choose at least one question for the lead form.';
                }
                if (!filter_var($url, FILTER_VALIDATE_URL)) {
                    $errors[] = 'A landing page URL is required with lead-form ads.';
                }
                break;
        }

        return $errors;
    }

    /** Keep only known prefilled question types, de-duplicated, stable order. */
    public static function normalizeQuestions(array $questions): array
    {
        $keep = array_values(array_intersect(
            array_map(static fn ($q): string => strtoupper(trim((string)$q)), $questions),
            self::LEAD_QUESTIONS
        ));
        // Stable order regardless of checkbox order.
        return array_values(array_intersect(self::LEAD_QUESTIONS, $keep));
    }

    /**
     * The storage block written into ad_campaigns.targeting_spec for a
     * non-website destination (empty array for website → nothing stored).
     *
     * @return array<string, mixed>
     */
    public static function specBlock(string $type, array $fields): array
    {
        $type = self::normalize($type);
        if ($type === 'website') {
            return [];
        }
        $block = ['destination_type' => $type];
        $welcome = trim((string)($fields['welcome_message'] ?? ''));
        if ($welcome !== '' && self::isMessaging($type)) {
            $block['welcome_message'] = $welcome;
        }
        $phone = (string)preg_replace('/[\s\-().]/', '', (string)($fields['phone_number'] ?? ''));
        if ($type === 'call' && $phone !== '') {
            $block['phone_number'] = $phone;
        }
        if ($type === 'lead_form') {
            $block['lead_form'] = [
                'name'              => trim((string)($fields['lead_form_name'] ?? '')),
                'privacy_policy_url' => trim((string)($fields['lead_form_privacy_url'] ?? '')),
                'questions'         => self::normalizeQuestions((array)($fields['lead_form_questions'] ?? [])),
            ];
        }
        return $block;
    }
}
