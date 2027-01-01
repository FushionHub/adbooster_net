<?php
declare(strict_types=1);

/**
 * Honest capability matrix — the single source for per-network status
 * labels on pricing/developer-docs pages (master prompt §6.1).
 *
 * Statuses are verified against the Zernio V2 OpenAPI spec
 * (zernio.com/openapi-v2.json) and zernio.com/ad-accounts-by-zernio:
 *   live                  — works today through the cited surface
 *   permission-dependent  — works once the connected account holds the
 *                           network's ads permission (rejection is
 *                           surfaced + launch fee refunded, never faked)
 *   coming_soon           — announced by Zernio, not yet open
 *   unavailable           — not offered on that surface
 * Pages render from THIS array so labels cannot drift per page.
 */
final class CapabilityMatrix
{
    /** status => [label, badge class] */
    public const STATUS_LABELS = [
        'live' => 'Live',
        'permission_dependent' => 'Permission-dependent',
        'coming_soon' => 'Coming soon',
        'unavailable' => 'Unavailable',
    ];

    /**
     * @return array<int,array{network:string,organic:string,own_ads:string,managed_ads:string,note:string}>
     */
    public static function networks(): array
    {
        return [
            ['network' => 'Meta (Facebook & Instagram)', 'organic' => 'live', 'own_ads' => 'permission_dependent', 'managed_ads' => 'coming_soon', 'note' => 'Managed Meta accounts are announced but not yet open (Zernio); run Meta ads from your own connected ad account today.'],
            ['network' => 'Google Ads', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'live', 'note' => 'Managed: application + approval, nothing extra to open the account. Organic posting is via YouTube only.'],
            ['network' => 'TikTok', 'organic' => 'live', 'own_ads' => 'permission_dependent', 'managed_ads' => 'live', 'note' => 'Managed: needs your TikTok account, approved once with a QR code.'],
            ['network' => 'LinkedIn', 'organic' => 'live', 'own_ads' => 'permission_dependent', 'managed_ads' => 'live', 'note' => 'Managed: needs your LinkedIn company Page connected first.'],
            ['network' => 'Pinterest', 'organic' => 'live', 'own_ads' => 'permission_dependent', 'managed_ads' => 'live', 'note' => 'Managed: needs an approved business; Zernio makes a public profile for it.'],
            ['network' => 'Microsoft Advertising', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'live', 'note' => 'Managed: needs the business street address. Search ads on Bing.'],
            ['network' => 'X (Twitter)', 'organic' => 'live', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'Ads run from your own connected ad account; no Zernio-managed offering.'],
            ['network' => 'Reddit', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'Ads run from your own connected ad account.'],
            ['network' => 'Snapchat', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'Snapchat Ads is a documented Zernio network (snapchatads) from your own ad account; organic Snapchat publishing is not in our supported set.'],
            ['network' => 'OpenAI / ChatGPT Ads', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'Ads run from your own connected ad account.'],
            ['network' => 'Amazon Ads', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'Ads run from your own connected ad account.'],
            ['network' => 'Apple Ads', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'Ads run from your own connected ad account.'],
            ['network' => 'The Trade Desk', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'Ads run from your own connected ad account.'],
            ['network' => 'WhatsApp (Click-to-WhatsApp)', 'organic' => 'unavailable', 'own_ads' => 'permission_dependent', 'managed_ads' => 'unavailable', 'note' => 'A Meta destination (not a standalone network): needs a connected Page + paired WhatsApp number.'],
        ];
    }

    public static function label(string $status): string
    {
        return self::STATUS_LABELS[$status] ?? $status;
    }
}
