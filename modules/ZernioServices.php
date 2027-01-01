<?php
declare(strict_types=1);

/**
 * Zernio V2 service layer — thin domain facades over the unified gateway.
 *
 * The gateway (modules/ThirdPartyGateway.php) stays the single HTTP
 * boundary: SDK client, cursor pagination, 202 job polling, unified
 * errors and sandbox simulation all live there (one credential, one
 * retry/rate-limit policy). These classes give callers a domain-shaped
 * API surface (publishing vs advertising vs WhatsApp vs inbox…) without
 * splitting the transport, so behaviour can never diverge between
 * services. Every method delegates 1:1 to ThirdPartyGateway.
 */
require_once __DIR__ . '/ThirdPartyGateway.php';

/** Low-level client surface: raw V2 requests, health, job polling. */
final class ZernioClient
{
    public static function request(string $endpoint, string $method = 'GET', array $body = [], array $opts = []): array
    {
        return ThirdPartyGateway::makeV2Request($endpoint, $method, $body, $opts);
    }

    public static function health(): array
    {
        return ThirdPartyGateway::connectionHealth();
    }

    public static function awaitJob(string $jobId, int $maxSeconds = 25): array
    {
        return ThirdPartyGateway::awaitV2Job($jobId, $maxSeconds);
    }

    /** Cursor-paginated list following (limit, cursor, nextCursor, hasMore). */
    public static function paginate(string $endpoint, array $query = [], int $maxPages = 10, int $limit = 100): array
    {
        return ThirdPartyGateway::fetchAllPages($endpoint, $query, $maxPages, $limit);
    }
}

/** Per-user Zernio profile provisioning (organic + ads journeys). */
final class ZernioProfileService
{
    public static function ensure(int $userId, string $journey = 'organic'): ?string
    {
        return ThirdPartyGateway::ensureZernioProfileId($userId, $journey);
    }

    /** Dedicated isolated profile for one agency client brand. */
    public static function ensureForClient(int $agencyUserId, int $clientAccountId, string $journey = 'organic'): string
    {
        return ThirdPartyGateway::ensureZernioClientProfileId($agencyUserId, $clientAccountId, $journey);
    }

    public static function cachedForClient(int $agencyUserId, int $clientAccountId, string $journey = 'organic'): ?string
    {
        return ThirdPartyGateway::cachedClientProfileId($agencyUserId, $clientAccountId, $journey);
    }
}

/** Connection + account discovery (organic profiles and ad accounts). */
final class ZernioAccountService
{
    public static function listAccounts(): array
    {
        return ThirdPartyGateway::zernioListAccounts();
    }

    public static function adAccounts(): array
    {
        return ThirdPartyGateway::getZernioAdAccounts();
    }

    public static function organicConnectUrl(int $userId, string $platform): string
    {
        return ThirdPartyGateway::getOrganicConnectUrl($userId, $platform);
    }

    public static function adConnectUrl(int $userId, string $network): string
    {
        return ThirdPartyGateway::getZernioAdConnectUrl($userId, $network);
    }
}

/** Organic publishing + post lifecycle. MUTATING calls are worker-only. */
final class ZernioPublishingService
{
    public static function createPost(array $payload): array
    {
        return ThirdPartyGateway::createOrganicPost($payload);
    }

    public static function listExternalPosts(array $opts = []): array
    {
        return ThirdPartyGateway::listExternalPosts($opts);
    }

    public static function postAnalytics(string $postId): array
    {
        return ThirdPartyGateway::getOrganicPostAnalytics($postId);
    }

    public static function postsMetrics(array $postIds): array
    {
        return ThirdPartyGateway::getOrganicPostsMetrics($postIds);
    }
}

/** Calendar events on the Zernio calendar. */
final class ZernioSchedulingService
{
    public static function createEvent(array $payload): array
    {
        return ThirdPartyGateway::createCalendarEvent($payload);
    }

    public static function deleteEvent(string $eventId): array
    {
        return ThirdPartyGateway::deleteCalendarEvent($eventId);
    }
}

/** Paid advertising: launch, lifecycle patches, boost. Worker-only writes. */
final class ZernioAdvertisingService
{
    public static function launch(array $adPayload): array
    {
        return ThirdPartyGateway::launchPaidCampaign($adPayload);
    }

    public static function boost(string $adAccountId, array $spec): array
    {
        return ThirdPartyGateway::createBoost($adAccountId, $spec);
    }
}

/** Campaign-level operations: status, budget, patch, targeting, delete. */
final class ZernioCampaignService
{
    public static function setStatus(string $campaignId, string $status, string $platform = ''): array
    {
        return ThirdPartyGateway::setAdCampaignStatus($campaignId, $status, $platform);
    }

    public static function setBudget(string $campaignId, float $amount, string $type): array
    {
        return ThirdPartyGateway::setCampaignBudget($campaignId, $amount, $type);
    }

    public static function update(string $campaignId, array $fields): array
    {
        return ThirdPartyGateway::updateCampaign($campaignId, $fields);
    }

    public static function patchTargeting(string $campaignId, array $targeting): array
    {
        return ThirdPartyGateway::patchCampaignTargeting($campaignId, $targeting);
    }

    public static function delete(string $campaignId): array
    {
        return ThirdPartyGateway::deleteAdCampaign($campaignId);
    }

    public static function detail(string $campaignId): array
    {
        return ThirdPartyGateway::getCampaignDetail($campaignId);
    }
}

/** Ad-set level surface (Zernio folds ad-set state into campaign reads). */
final class ZernioAdSetService
{
    public static function listForAccount(string $adAccountId): array
    {
        return ZernioClient::request('ad-accounts/' . rawurlencode($adAccountId) . '/ad-sets', 'GET');
    }
}

/** Ad-level surface (reads; creation rides ZernioAdvertisingService). */
final class ZernioAdService
{
    public static function listForAccount(string $adAccountId): array
    {
        return ZernioClient::request('ad-accounts/' . rawurlencode($adAccountId) . '/ads', 'GET');
    }
}

/** Audience targeting search/validation (read-only discovery). */
final class ZernioAudienceService
{
    public static function normalizeTargeting(array $raw, string $adAccountId): array
    {
        return ThirdPartyGateway::zernioNormalizeTargeting($raw, $adAccountId);
    }
}

/** Performance metrics reads (campaign + post scope). */
final class ZernioAnalyticsService
{
    public static function campaignMetrics(array $query = []): array
    {
        return ThirdPartyGateway::getCampaignMetrics($query);
    }

    public static function postsMetrics(array $postIds): array
    {
        return ThirdPartyGateway::getOrganicPostsMetrics($postIds);
    }
}

/** Server-side conversion events + forwarding rules (CAPI via Zernio). */
final class ZernioConversionService
{
    public static function sendEvent(array $event): array
    {
        return ThirdPartyGateway::sendConversionEvent($event);
    }
}

/** WhatsApp Business channel: templates, business profile, flows. */
final class ZernioWhatsAppService
{
    public static function templates(string $accountId): array
    {
        return ThirdPartyGateway::listWhatsAppTemplates($accountId);
    }

    public static function createTemplate(string $accountId, array $spec): array
    {
        return ThirdPartyGateway::createWhatsAppTemplate($accountId, $spec);
    }

    public static function businessProfile(string $accountId): array
    {
        return ThirdPartyGateway::getWhatsAppBusinessProfile($accountId);
    }

    public static function flows(string $accountId): array
    {
        return ThirdPartyGateway::listWhatsAppFlows($accountId);
    }
}

/** Google Business Profile: locations, posts, reviews, insights. */
final class ZernioGoogleBusinessService
{
    public static function location(string $accountId): array
    {
        return ThirdPartyGateway::getGoogleBusinessLocation($accountId);
    }

    public static function createPost(string $accountId, array $payload): array
    {
        return ThirdPartyGateway::createGoogleBusinessPost($accountId, $payload);
    }
}

/** Unified inbox reads + DM/comment sends (worker-only writes). */
final class ZernioInboxService
{
    public static function conversations(array $opts = []): array
    {
        return ThirdPartyGateway::listInboxConversations($opts);
    }

    public static function sendMessage(array $payload): array
    {
        return ThirdPartyGateway::sendInboxMessage($payload);
    }

    public static function replyToCommentPrivately(string $commentId, array $payload): array
    {
        return ThirdPartyGateway::replyToCommentPrivate($commentId, $payload);
    }
}

/** Automation surface: comment-to-DM keyword rules are stored locally;
 *  execution rides the queue (zernio_comment_private_reply). This facade
 *  exposes the send leg. */
final class ZernioAutomationService
{
    public static function commentPrivateReply(string $commentId, array $payload): array
    {
        return ThirdPartyGateway::replyToCommentPrivate($commentId, $payload);
    }
}

/** Webhook subscription management (receiver lives in api/v1/zernio-webhook.php). */
final class ZernioWebhookService
{
    public static function create(array $payload): array
    {
        return ThirdPartyGateway::createZernioWebhook($payload);
    }

    public static function list(): array
    {
        return ThirdPartyGateway::listZernioWebhooks();
    }

    public static function delete(string $webhookId): array
    {
        return ThirdPartyGateway::deleteZernioWebhook($webhookId);
    }
}
