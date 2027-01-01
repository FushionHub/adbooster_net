# Zernio Integration — Architecture Decision & Endpoint Map

Last updated: 2027-01-01 (reconciled with code; test counts live in [`docs/ENGINEERING_REPORT.md`](ENGINEERING_REPORT.md) §canonical state) · Hub: [`docs/PROJECT_TRANSFORMATION.md`](PROJECT_TRANSFORMATION.md)

## 1. Architecture decision: Zernio is the sole gateway

All three transformation specs (`prompts-md/writing-block*.md`) require Zernio as the
**only** external infrastructure provider. Bundle.social was therefore removed as a
provider (commit `b134180`, 2026-12):

- **Before:** dual gateway — Bundle.social for organic publishing/comments/calendar,
  Zernio for paid ads.
- **After:** single gateway — organic publishing, paid ads, calendar and conversion
  tracking all run on **Zernio V2** through `modules/ThirdPartyGateway.php`.

Rules that follow from this decision (also recorded in `CLAUDE.md`):

- No Bundle.social endpoint, constant, job type, column or team helper may be
  reintroduced. `getGatewayConfig('bundle_social')` throws `Unknown gateway
  provider`, and `database/smoke_simulated_guards.php` pins that behaviour.
- Customer data is **preserved, never deleted**: legacy
  `connected_accounts.gateway_provider='bundle_social'` rows remain as history and
  are marked `status='expired'` by `SchemaGuard::migrateBundleRemoval()` (runs on
  boot) and `database/migrate_async.php` (CLI). Users simply reconnect through
  Zernio.
- Renames carried by the same migration: `scheduled_posts.bundle_post_id` →
  `gateway_post_id`; queued `bundle_publish_post`/`bundle_cancel_post`/
  `bundle_promote_ad` → `organic_publish_post`/`organic_cancel_post`/
  `organic_promote_ad`; retired comment jobs (`bundle_reply_comment`,
  `bundle_moderate_comment`) deleted — no handler exists anymore.

## 2. Client & transport

| Item | Value |
|---|---|
| Package | `zernio-dev/zernio-php` (official SDK, `Zernio\V2\ZernioV2Client`) |
| V2 base | `https://api.zernio.com/v2`, `Authorization: Bearer <key>` |
| V1 base | `https://zernio.com/api` — **deprecated, no new features after 2027-03-07** |
| Dispatcher | `ThirdPartyGateway::makeV2Request($endpoint, $method, $body, $opts)` — the single chokepoint for every gateway call |
| Async jobs | HTTP 202 + job → `awaitV2Job($jobId)` polls `GET /v2/jobs/{id}` (bounded) |
| Sandbox | Placeholder API key ⇒ `simulateV2Response()` answers flagged `simulated: true` |
| Rate limits | 429s capture `Retry-After` (error `details` tree, 60s floor) into `ThirdPartyGateway::$lastRetryAfterSeconds`; `AsyncQueue::failJob()` honours it over generic backoff |
| Pagination | `fetchAllPages()` follows `cursor`/`limit` + `pagination.nextCursor`/`hasMore` (bounded page count); `listExternalPosts(['allPages' => true])` uses it |
| Service facades | `modules/ZernioServices.php` — `ZernioClient`, `ZernioProfileService`, `ZernioAccountService`, `ZernioPublishingService`, `ZernioSchedulingService`, `ZernioAdvertisingService`, `ZernioCampaignService`, `ZernioAdSetService`, `ZernioAdService`, `ZernioAudienceService`, `ZernioAnalyticsService`, `ZernioConversionService`, `ZernioWhatsAppService`, `ZernioGoogleBusinessService`, `ZernioInboxService`, `ZernioAutomationService`, `ZernioWebhookService` — thin 1:1 delegations over the gateway (single HTTP boundary) |

V2 conventions implemented: `id` (not `_id`), cursor pagination
(`pagination.nextCursor`/`hasMore`), single-resource responses, one error envelope
(`error.code/message/retryable/requestId` + `details` preserved),
explicit per-call-site `Idempotency-Key` on writes (`makeV2Request` adds
none of its own — it forwards `$opts['headers']` verbatim), 202+job polling.

## 3. V1-exception list

**None.** Every runtime call dispatches through `makeV2Request()`; grep confirms no
`/v1/` path reference remains in `modules/ThirdPartyGateway.php`. The only V1
mentions left are deprecation notes in comments. (Verified 2026-12-27; if a future
endpoint has no V2 equivalent, it must be added here with a reason **and** a
2027-03-07 sunset note.)

## 4. Endpoint map (as called by Adsbooster)

### Organic journey (`issueGatewayState('zernio_organic', …)`, callback `?action=social_connected`)

| Purpose | Call |
|---|---|
| Connect URL | `POST /v2/connections {platform, profileId, redirectUrl}` → `{authUrl, status}` |
| Per-user profile | `POST|GET /v2/profiles` with `externalId = adsbooster_user_{id}` (`ensureZernioProfileId($userId, 'organic')`). Agencies: dedicated per-client profiles via `ensureZernioClientProfileId($agencyUserId, $clientAccountId, $journey)` — scope column `zernio_profiles.client_id`, externalId suffix `_client_{id}` |
| Connected profiles | `GET /v2/accounts` (fail-closed when simulated) |
| Publish | `POST /v2/posts` (`createOrganicPost`) |
| Post analytics | `GET /v2/metrics/posts` (`getOrganicPostAnalytics`) |
| Delete post | `DELETE /v2/posts/{id}` (`deleteOrganicPost`) |
| Calendar | `POST|DELETE /v2/calendars/events` |
| Verify persisted account | `verifyOrganicAccount()` — **refuses** simulated payloads |

### Ads journey (`issueGatewayState('zernio', …)`, callback `?action=zernio_connected`)

| Purpose | Call |
|---|---|
| Connect URL | `POST /v2/connections {platform, profileId, redirectUrl}` |
| Per-user profile | `ensureZernioProfileId($userId, 'ads')` |
| Platform ad accounts | `GET /v2/ad-accounts` |
| Launch campaign | `POST /v2/ad-accounts/{id}/ads` (or `…/messaging-ads`) + `Idempotency-Key`, then await `GET /v2/jobs/{id}` |
| Detail / status / budget / delete | `GET|PATCH|DELETE /v2/campaigns/{id}` |
| Telemetry | `GET /v2/metrics/campaigns` |
| Targeting suggestions | `GET /v2/ad-accounts/{id}/targeting/search` |
| Conversions (Meta CAPI / TikTok Events) | `POST /v2/tracking/events` (`sendTrackingEvent`, owner's profileId + `Idempotency-Key: {eventId}-{eventTime}`) — the production path behind `modules/server_tracking.php`. `sendConversionEvent()` (`tracking/conversions`, account+destination) is the legacy helper and is not on the hot path |
| Campaign patch (name/bidding) | `PATCH /v2/campaigns/{id}` (`updateCampaign`) — worker job `zernio_update_campaign`, local row syncs only on confirmation |
| Campaign targeting patch | `PATCH /v2/campaigns/{id}/targeting` (`patchCampaignTargeting`, structured fields only) |
| Bidding / placements / flight | `bidStrategy`/`bidAmount`/`roasAverageFloor`, `placements{publisherPlatforms,facebookPositions,…}`, `startDate`/`endDate` whitelists in `launchPaidCampaign` (create-ad UI + worker spec) |
| WhatsApp channel | `GET|POST /v2/channels/whatsapp/{accountId}/templates`, `GET …/business-profile`, `GET …/flows` (`listWhatsAppTemplates`/`createWhatsAppTemplate`/`getWhatsAppBusinessProfile`/`listWhatsAppFlows`); creation is worker job `zernio_wa_template` |

### Data model

- Organic rows: `connected_accounts.gateway_provider='zernio'` +
  `account_type='organic_profile'`. Ad rows: same provider,
  `account_type='ad_account'`.
- External ids written only by `cron/queue_worker.php` from confirmed answers:
  `ad_campaigns.zernio_campaign_id`, `scheduled_posts.gateway_post_id`.
- Queue job types (`AsyncQueue::JOB_TYPES`): `organic_publish_post`,
  `organic_cancel_post`, `organic_promote_ad`, `zernio_launch_ad`,
  `zernio_toggle_status`, `zernio_set_budget`, `zernio_delete_campaign`,
  `zernio_update_campaign`, `zernio_send_conversion`,
  `zernio_google_business_post`, `zernio_review_reply`, `zernio_poll_leads`,
  `zernio_webhook_event`, `zernio_comment_private_reply`, `zernio_inbox_reply`,
  `zernio_boost_post`, `zernio_wa_template`.
- Worker piggybacks (same `cron/queue_worker.php`, throttled via
  `site_settings` stamps): AI Autopilot evaluation (~20 min,
  `AiAutopilot::evaluateUser()` — jobs only, never direct gateway calls),
  A/B winner declaration (hourly, local-DB pass), post reminders (per cycle).

## 5. Honesty guards (simulated data)

- Placeholder keys ⇒ every answer carries `simulated: true`.
- `verifyOrganicAccount()` / `zernioListAccounts()` **refuse** simulated payloads
  (fail-closed) so callbacks never persist sandbox ids as real connections.
- `cron/pull_campaign_metrics.php` never writes simulated metrics and never
  resurrects terminal campaign states.
- The queue terminal-fails simulated holds with a `SIMULATED:` prefix;
  `php cron/queue_worker.php --retry-failed` re-queues them once a live key exists.

## 6. Verification

```bash
# Test DB on the default port (3306) or any isolated mysqld via DB_PORT:
php vendor/bin/phpunit                                            # full suite (Unit + Integration, DB-backed)
DB_NAME=adsbooster php database/smoke_gateways.php                # 40 executed checks
DB_NAME=adsbooster php database/smoke_simulated_guards.php        # 5 checks
DB_PORT=3307 DB_NAME=adsbooster_test php vendor/bin/phpunit       # same, against an isolated instance
```

Current counts are maintained in `docs/ENGINEERING_REPORT.md` (§ canonical
state) — this file intentionally carries no test totals, so the two can
never drift apart again.

Journey separation is asserted: an ad-account state can never be consumed by the
organic journey and vice versa (`zernio_organic` vs `zernio` provider labels).
