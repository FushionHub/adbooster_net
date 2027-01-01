# Adsbooster Codebase Map

## Overview

Adsbooster is a broad, framework-free PHP SaaS monolith for AI creative generation, paid advertising, organic social publishing, business/talent marketplaces, community collaboration, billing, and administration. The repository contains roughly 50,000 lines across about 190 PHP files, with most pages combining request handling, database access, HTML, CSS, and JavaScript in one script.

## Technology

| Layer | Current implementation |
|---|---|
| Backend | PHP 8.3, procedural page controllers plus static service classes |
| Database | MySQL/MariaDB through a custom PDO singleton |
| Frontend | Server-rendered HTML, Bootstrap 5, custom CSS/Sass, vanilla JS, some jQuery/GSAP/Swiper |
| AI | Groq/NVIDIA NIM text (copywriting, audits, chat). Image/video generation studios were RETIRED December 2026 — creatives are attached by direct upload. |
| Payments | Paystack and Flutterwave |
| Email | PHPMailer when installed, native `mail()` fallback |
| APIs | Direct REST-style PHP endpoints under `api/v1/`, HMAC webhooks, UMD JavaScript SDK |
| Scheduling | CLI-only PHP jobs under `cron/` |

## Architecture

```text
Browser / API client
        |
Apache + .htaccess clean URLs
        |
Root page or api/v1/*.php endpoint
        |
site_setting_and_config.php / auth guard / API bootstrap
        |
Page controller + modules/* static service
        |
Custom PDO Database helper
        |
MySQL + external AI/social/payment/email services
```

There is no framework router, dependency injection container, ORM, template engine, or frontend bundler. A root PHP page is normally both controller and view. Modules encapsulate reusable operations but still call the global `db()`, settings, URL, and security helpers directly.

## Asynchronous Single-Gateway Architecture (v6.0 — Zernio only)

All external platform traffic flows through one gateway — Zernio (organic + ads) — and every user-facing request is **asynchronous**:

**Feature split (comprehensive gateway surface):**
- **Zernio — organic:** PER-USER profiles (one Zernio profile per Adsbooster user per journey — `ensureZernioProfileId($userId, 'organic')`), post scheduling, multi-account connections, organic publishing (`POST /v2/posts`), automated postings, connected-account listing, per-post analytics, Google Calendar sync.
- **Zernio — paid ads:** campaign launching, tracking, ROAS monitoring, budget viewing & scaling (`setCampaignBudget`), pause/resume, ad-account listing, campaign detail, and **server-side conversion-event delivery** (`sendConversionEvent`) for Meta CAPI + TikTok Events. NO direct platform API remnant exists: `graph.facebook.com` / `business-api.tiktok.com` used to be contacted by `modules/server_tracking.php` — that module now routes everything through Zernio, holds no platform tokens (pixel IDs are routing labels only), and the platform-token columns are dropped by `database/migrate_async.php`. `pixel_token` remains (Adsbooster's own bridge credential for `api/v1/capi-bridge.php`).

1. **Producers** (`create-ad.php`, `post-creator.php`, `dashboard.php`, `edit-campaign.php`, `admin/campaigns.php`, `admin/social-media.php` — including comment replies/moderation, `server-tracking.php` test events, `api/v1/capi-bridge.php`, `api/v1/campaigns.php`, `api/v1/posts.php`, `modules/social_post_engine.php`, `modules/server_tracking.php`, `modules/auto_buyer_engine.php`, `cron/publish_scheduled_posts.php`) never make external HTTP calls. They persist a local row (campaign `pending`, post `scheduled`, event `queued`) and call `AsyncQueue::push()` with a dedupe `subject_key` (`post:{id}` / `campaign:{id}` / `event:{eventId}`), then answer instantly.
2. **Queue** — the `async_job_queue` MySQL table (pending → processing → completed/failed/cancelled) with exponential backoff (30s, 60s, 120s… capped 1h), stale-lock reclaim (`last_attempt_at`, 15 min), terminal `failed` jobs carrying an honest error, and `retryFailed()` re-queueing.
3. **Worker** — `cron/queue_worker.php` is the ONLY synchronous mutating gateway caller: `--once` (Task Scheduler batch), daemon loop, or `--retry-failed [--type=…]`. Job types (`AsyncQueue::JOB_TYPES`): `organic_publish_post`, `organic_cancel_post`, `organic_promote_ad`, `zernio_launch_ad`, `zernio_toggle_status`, `zernio_set_budget`, `zernio_delete_campaign`, `zernio_update_campaign`, `zernio_send_conversion`, `zernio_google_business_post`, `zernio_review_reply`, `zernio_poll_leads`, `zernio_webhook_event`, `zernio_comment_private_reply`, `zernio_inbox_reply`, `zernio_boost_post`, `zernio_wa_template`. Throttled piggybacks in the same worker: AI Autopilot evaluation (~20 min), A/B winner declaration (hourly), post reminders (every cycle).
4. **Persistence honesty** — simulated payloads (`simulated: true`, placeholder API keys) never update rows as real outcomes: no fabricated `gateway_post_id` / `zernio_campaign_id`, statuses flip only on gateway confirmation, conversion events read explicit states (`queued` → `gateway_dispatched (HTTP…)` / `simulated` / `skipped` / `error: …`). Simulated holds terminal-fail with `SIMULATED: …` and re-run via `--retry-failed` once a live key is configured.

Schema: `database/async_gateway_migration.sql` (canonical artifact); `database/migrate_async.php` (idempotent guarded migrator incl. legacy-token purge, also invoked by the bootstrap). Verification: `database/smoke_gateways.php` (40 executed checks in a passing run; more conditional callsites exist in the file), `database/smoke_simulated_guards.php` (5), `database/smoke_http.php` (21).

## Key Entry Points

- `config/site_setting_and_config.php`: central bootstrap and global helpers.
- `config/db.php`: `Database` PDO wrapper and `db()`/`pdo()` accessors.
- `config/apikeys.php`: credential resolution + gateway-centric integration status.
- `includes/security.php`: escaping, HTML sanitization, upload checks, SSRF/TLS helpers.
- `includes/app_header.php`: authenticated app guard, shared shell, complete user navigation.
- `includes/admin_guard.php`: role and admin-2FA gate.
- `.htaccess`: clean routes, parameterized routes, internal-directory blocking, headers, caching.
- `api/v1/bootstrap.php`: API-key authentication and 60-request/minute rate limiting.
- `modules/ai_engine.php` (text-only AI), `modules/social_post_engine.php`, `modules/payments.php`, `modules/ThirdPartyGateway.php` (+ `modules/ZernioServices.php` facades): central product engines. (`modules/ai_video_engine.php` was deleted with the UGC retirement.)

## Main Product Flows

### Authentication
`register.php` creates a user, assigns starter AI credits, optionally records a referral/team link, logs in, and redirects to onboarding. `login.php` verifies password/status, rate-limits attempts, branches through `two-factor-verify.php` when enabled, issues optional remember-me tokens, and sends a login alert. Admin access mirrors the user session and is additionally gated by `admin/totp-verify.php`.

### AI image and video
UGC / AI image & video generation was RETIRED (December 2026): the generator pages and engines were deleted; `api/v1/ugc.php` remains as a 410 GONE shim. Media is attached by direct upload with live preview (`post-creator.php`, `create-ad.php` — blob-object-URL previews, drag & drop). AI continues as text-only (copywriting, copilot, autopilot classification support).

### Ads and social publishing
`create-ad.php` validates campaign/targeting/budget/media (incl. CTA, UTM, bidding, placements, flight dates, Meta destinations), debits ad credits, stores a `pending` campaign plus ledger entry, and enqueues `zernio_launch_ad` in the same transaction; the worker launches through Zernio. `post-creator.php` writes auto-generated captions, publishes immediately to multiple connected networks via `SocialPostEngine`, or writes a scheduled row. `cron/publish_scheduled_posts.php` is only a safety-net producer (enqueues due rows the UI missed) — the queue worker performs the dispatch.

### Metrics and automation
`cron/pull_campaign_metrics.php` (Zernio Ad Gateway edition) pulls metrics for active/paused/completed campaigns and reconciles every mapped campaign's local status against `GET /v2/campaigns/{id}`, refusing simulated payloads. Campaign Doctor, A/B winner selection (manual + hourly worker pass), AI Media Buyer rules and the AI Autopilot (SCALE/HOLD/REWORK/KILL inside `queue_worker.php`) consume `campaign_metrics_daily` and enqueue gateway-confirmed mutations only.

### Billing
Billing/checkout creates pending transactions through `PaymentProcessor`; `payment-verify.php` verifies the provider response and `completeTransaction()` updates the appropriate wallet or plan, applies referral rewards, emits notifications, and generates an invoice.

### Marketplace and collaboration
The app includes business/product/service listings, jobs, creator bounties, agency client approvals, ecommerce imports/auto-packs, public portfolios with AI resume import, P2P chat with an AI consultant and deal proposals, support tickets, referrals/payouts, team workspaces, and a dating/connection directory.

### Admin and developer platform
The admin area manages users, credits/plans, listings/jobs/reviews/blog/CMS, campaigns, AI/social/tracking, payouts/transactions, tickets/chat, SEO/policies/translations, settings, and operational logs. The developer surface exposes campaign, post, credit, directory, review, and CAPI endpoints plus API keys, rate limits, webhooks, and a browser/Node UMD SDK.

## Data Domains

- Accounts: `users`, `connected_accounts`, `team_members`, `team_invitations`, `notifications`.
- Ads: `ad_campaigns`, `ad_campaign_variants`, `campaign_metrics_daily`, `campaign_recommendations`, `campaign_run_logs`, `audience_segments`.
- AI: `ai_creatives` (legacy), `ai_video_creatives` (legacy — feature deleted), `ai_media_buyer_rules`, `ai_media_buyer_logs`, `ai_autopilot_configs`, `audit_logs`, `competitor_ad_analyses`.
- Social/chat: `scheduled_posts`, `p2p_conversations`, `p2p_messages`, `p2p_deals`, social inbox tables.
- Commerce: `pricing_plans`, `transactions`, `invoices`, `referrals`, `referral_rewards`, `payout_requests`.
- Marketplace: `marketplace_items`, `jobs`, creator bounty tables, agency tables, ecommerce tables.
- Public profiles: `user_portfolios`, dating profile/pair/block/report tables.
- CMS/ops: `site_settings`, `dynamic_content`, `blog_posts`, `site_reviews`, translations, tickets/messages, fraud/visitor/cookie/cron/email/service logs.
- Developer/tracking: `api_keys`, `api_rate_limits`, `webhooks`, server tracking tables.

## Current Readiness Caveats

1. The gateway conversion is complete: `connected_accounts` is gateway-shaped (`gateway_provider`, `account_type`, `platform_name`, `external_account_id`) and all platform traffic routes through `modules/ThirdPartyGateway.php`. Connect auth is journey-separated: HMAC-signed, single-use `issueGatewayState()`/`validateGatewayState()` states bind each callback to its journey (`zernio_organic` vs `zernio`). The migration drops and rebuilds the table and can be auto-invoked from the main bootstrap — back up before running on existing data.
2. The canonical dump `database/adsbooster_complete.sql` ships in-repo (80 tables) and the guarded installer executes it on first load; SchemaGuard then guarantees declared tables/columns/indexes on every boot. `database/build_cpanel_sql.php` / `export_comprehensive_sql.php` can regenerate a dump from a live DB if ever needed.
3. Resolved duplicate concepts: `marketplace_listings` was migrated into `marketplace_items` and dropped (`database/upgrade_live_to_v6.sql`); `team_members`/`team_invitations` are distinct lifecycle tables (members vs pending invites), not duplicates.
4. Resolved: the `Database` wrapper implements `beginTransaction`/`commit`/`rollBack`/`inTransaction` (`config/db.php`).
5. Resolved: the orphaned `modules/google_calendar.php` (which called an undefined `GoogleAuth::refreshAccessToken()`) was deleted; calendar sync delegates to the Zernio gateway (`ThirdPartyGateway::createCalendarEvent()` / `deleteCalendarEvent()`, V2 `/v2/calendars/events`).
6. Automated tests and CI exist: PHPUnit Unit + Integration suites (`phpunit.xml`, DB-backed test database) and GitHub Actions (`.github/workflows/test.yml`). Canonical counts live in `docs/ENGINEERING_REPORT.md`. `database/migrate_features.php` remains a manual utility for lagging schemas.
7. Composer dependencies are installed in a normal checkout (`vendor/phpmailer`, `vendor/phpunit`, `vendor/zernio-dev/zernio-php`); `zip` is not a runtime requirement. The JS SDK source lives in `FushionHub/adsbooster-js-sdk` (npm `adsbooster-js-sdk`); this repo carries the identical served build at `api/v1/sdk/adsbooster.js` plus the publish staging copy in `sdk-publish/`.
8. Runtime verification runs against an isolated MySQL (gateway smoke 40 executed checks, simulated guards 5/5, HTTP smoke 21/21 — all fail-closed in sandbox). Live mutating Zernio flows still need a live key + connected accounts; nothing here spends real budget in tests.

## Where to Change Things

| Goal | Primary locations |
|---|---|
| Add an authenticated page | Root `*.php`, `includes/app_header.php`, `includes/app_footer.php` |
| Add reusable business logic | `modules/` static class following existing patterns |
| Add an API operation | `api/v1/bootstrap.php`, direct `api/v1/<resource>.php`, SDK, developer docs |
| Change auth/security | `config/site_setting_and_config.php`, guards, `includes/security.php` |
| Change schema | A reviewed idempotent migration plus regenerated master SQL dump |
| Add background behavior | CLI-only script under `cron/`, log to `cron_run_logs` |
| Change public UI | `includes/header.php`, `includes/footer.php`, page, `assets/` |
| Change admin behavior | `admin/<feature>.php`, `admin/sidebar.php`, admin guard |

## Verification Baseline

- PHP syntax: all current PHP files pass `php -l` (floor PHP 8.3.38+ / 8.4.29+ per `composer.json`).
- Tests: PHPUnit Unit + Integration suites plus CLI smokes (`smoke_gateways` 40 executed checks, `smoke_simulated_guards` 5, `smoke_http` 21). Canonical totals: `docs/ENGINEERING_REPORT.md`.
- Runtime: gateway migration and gateway/cron behavior verified against an isolated MySQL 8.4 instance; live-provider mutating flows require real credentials (sandbox remains fail-closed).
- Database schema: canonical dump `database/adsbooster_complete.sql` (in-repo) executed by the guarded installer, then kept complete by SchemaGuard (`config/schema_guard.php`).
