# Adsbooster.net — System Architecture

Wireframed graphs of every layer: the request path, the async boundary, the
data model domains, and the money path. Each diagram is ASCII so it renders
in GitHub, editor previews and terminal `cat` alike.

---

## 1. The 30-second overview

```
 ┌─────────────────────────────────────────────────────────────────────────┐
 │                            VISITORS & MEMBERS                           │
 │      public site · dashboard · post creator · ad launcher · admin       │
 └───────────────┬─────────────────────────────────────────┬───────────────┘
                 │ server-rendered PHP 8.3 (no framework)  │ REST API v1
                 ▼                                         ▼
 ┌───────────────────────────────────┐   ┌────────────────────────────────┐
 │  PAGE CONTROLLERS (root *.php)    │   │  api/v1/*.php                  │
 │  admin/* · includes/* (chrome)    │   │  master-key auth · rate limits │
 └───────────────┬───────────────────┘   └───────────────┬────────────────┘
                 │                                       │
                 │  ┌────────────────────────────────────┘
                 ▼  ▼
 ┌─────────────────────────────────────────────────────────────────────────┐
 │                     config/site_setting_and_config.php                  │
 │  session hardening · CSRF · auth helpers · money/timezone · schema      │
 └───────────────┬─────────────────────────────────┬───────────────────────┘
                 ▼                                 ▼
 ┌──────────────────────────┐        ┌────────────────────────────────────┐
 │ modules/ (domain engines)│        │ MySQL 8 (InnoDB, utf8mb4)          │
 │  · SocialPostEngine      │        │  adsbooster_complete.sql = schema  │
 │  · PaymentGateways       │        │  upgrade_live_to_v6.sql = live DB  │
 │  · AsyncQueue            │        │  upgrade path (additive only)      │
 └──────────────────────────┘        └────────────────────────────────────┘
```

---

## 2. The async boundary — how external calls actually happen

**The rule:** request handlers NEVER call a gateway. They persist a local row
and enqueue a job. Only `cron/queue_worker.php` dials out, and only a
confirmed, non-simulated answer ever updates your data.

```
 YOU CLICK "Launch Campaign" (create-ad.php)
        │
        ├─ 1. wallet debited (atomic UPDATE ... WHERE balance >= cost)
        ├─ 2. ad_campaigns row: status = 'pending'
        └─ 3. AsyncQueue::push('zernio_launch_ad')  ──►  async_job_queue
                                                              │
                 ┌────────────────────────────────────────────┘
                 ▼
 ┌─────────────────────────────────────────────────────────────────────────┐
 │ cron/queue_worker.php  (CLI-only, flock single-instance)                │
 │   claim → run handler → exponential backoff on failure                  │
 └───┬──────────────────────┬─────────────────────┬────────────────────────┘
     ▼                      ▼                     ▼
 ┌───────────────┐  ┌────────────────┐  ┌────────────────────┐
 │ zernio_launch │  │ bundle_publish │  │ bundle_promote_ad  │
 │      _ad      │  │      _post     │  │ (ad → organic)     │
 └───┬──────────┘  └───┬────────────┘  └─────────┬──────────┘
     │                 │                         │
     ▼                 ▼                         ▼
 ┌─────────────────────────────────────────────────────────────────────────┐
 │                 modules/ThirdPartyGateway.php                           │
 │         the ONLY outbound surface — both providers, one chokepoint      │
 └──────┬──────────────────────────────────────────────────┬───────────────┘
        │                                                  │
        ▼                                                  ▼
 ┌──────────────────────┐                    ┌────────────────────────────┐
 │ ZERNIO  /api/v2      │                    │ BUNDLE.SOCIAL  /api/v1     │
 │  ads engine          │                    │  organic engine            │
 │  launch/pause/budget │                    │  PER-USER teams (isolated) │
 │  metrics/conversions │                    │  posts·uploads·comments    │
 └──────┬───────────────┘                    └──────┬─────────────────────┘
        │                                           │
        │  confirmed answer (HTTP 2xx, no simulated flag)
        ▼                                           ▼
 ┌─────────────────────────────────────────────────────────────────────────┐
 │  LOCAL ROWS UPDATE ONLY NOW:                                            │
 │   ad_campaigns.status='active' · zernio_campaign_id · spec markers      │
 │   scheduled_posts.status='published' · bundle_post_id                   │
 │   + bundle_promote_ad enqueued → creative posted to user's channels     │
 └─────────────────────────────────────────────────────────────────────────┘

 simulated / failed answer  →  job FAILS, local rows untouched, retry w/ backoff
 (sandbox placeholder keys return simulated:true — the no-fabrication rule)
```

---

## 3. Zernio status sync (live state reconciliation)

```
 cron/pull_campaign_metrics.php   (every run)
        │
        ├─ for EVERY mapped campaign (any local status):
        │     GET https://zernio.com/api/v2/ads/campaigns/{id}
        │
        ├─ remote 'paused'  ──► local 'paused'     ──► email: "Campaign paused"
        ├─ remote 'ended'   ──► local 'completed'  ──► email: "Campaign finished"
        ├─ remote 'active'  ──► local 'active'     ──► email: "Running again"
        ├─ simulated/failed ──► SKIP (nothing invented)
        └─ terminal states   ──► NEVER resurrected ('failed' refunded stays)
        │
        └─ then: per-day metrics → campaign_metrics_daily
                 (real numbers only — no rand(), ever)
```

---

## 4. Data model domains

```
 IDENTITY                 PUBLISHING                ADVERTISING
 ┌─────────────────┐     ┌──────────────────────┐  ┌──────────────────────┐
 │ users            │     │ scheduled_posts      │  │ ad_campaigns         │
 │  role: user/     │     │  status→published    │  │  status: pending→    │
 │   team_member/   │     │  bundle_post_id      │  │   active/paused/     │
 │   admin/         │     └──────────┬───────────┘  │   completed/failed   │
 │   superadmin     │                │              │  zernio_campaign_id  │
 │  ad_credits (₦)  │     ┌──────────▼───────────┐  │  targeting_spec (JSON│
 │  ai_credits      │     │ connected_accounts   │  │   commitment/budget) │
 │  plan_id ────────┼──┐  │  per-user teams      │  └──────────┬───────────┘
 │  google_id       │  │  │  (Bundle.social)     │             │
 └────────┬─────────┘  │  └──────────────────────┘  ┌──────────▼───────────┐
          │            │                            │ ad_campaign_variants │
 ┌────────▼─────────┐  │  ┌──────────────────────┐  │  A/B: is_winner +    │
 │ transactions      │  │  │ product_updates     │  │  traffic_split_pct   │
 │  NGN ledger       │  │  │ update_votes        │  └──────────────────────┘
 │  plan_subscription│  │  │ update_feedback     │
 │  invoice_path     │  │  │  + attachments      │  ┌──────────────────────┐
 └────────┬──────────┘  │  └─────────────────────┘  │ campaign_metrics_    │
          │             │                            │ daily (real numbers) │
 ┌────────▼─────────┐  │  ┌──────────────────────┐  └──────────────────────┘
 │ referrals        │  │  │ server_tracking_*    │
 │ payout_requests  │  │  │  CAPI/TikTok via     │   ┌────────────────────┐
 └──────────────────┘  │  │  Zernio routing      │   │ creator_bounties + │
                       │  └──────────────────────┘   │ escrow (₦, tx-wrapped)│
 COMMERCE              │                             └────────────────────┘
 ┌──────────────────┐  │
 │ pricing_plans    │  │  ┌──────────────────────┐   ┌────────────────────┐
 │  price_ngn (₦)   │  └─►│ support_tickets      │   │ marketplace_items  │
 │  plans admin UI  │     │ ticket_messages      │   │ (listings canonical)│
 └──────────────────┘     └──────────────────────┘   └────────────────────┘
```

---

## 5. The money path (why the currency is safe)

```
 DISPLAY                             STORAGE                          GATEWAY
 ───────                             ───────                          ───────
 price_ngn_fmt(₦)  ◄───  users.ad_credits  (NAIRA — 1 credit = ₦1)
 price_fmt($)      ◄───  legacy USD-canonical units
                         (referral rewards, bounties, listing fees)
                                │
                                │  credit_units_to_ngn() — converts
                                │  EXACTLY ONCE, at the wallet boundary
                                ▼
                         transactions (NGN ledger, invoice_path, webhook-verified)
                                │
                                ▼
                         Paystack / Flutterwave (signature-verified webhooks)

 RULE: price_fmt() NEVER formats a naira amount. price_ngn_fmt() NEVER
 formats a USD-canonical amount. Crossing happens only in
 credit_units_to_ngn() — audited, one call site per flow.
```

---

## 6. Timezone & localization

```
 config/site_setting_and_config.php
        date_default_timezone_set('Africa/Lagos')   ← ONE constant
                       │
        ┌──────────────┼───────────────────┐
        ▼              ▼                   ▼
   PHP date()    MySQL session       cron schedules
   (WAT, UTC+1)  time_zone pinned    (worker runs in WAT)
                 via date('P')
```

Everything agrees: scheduled posts fire at their Lagos wall-clock time,
billing cycles roll over at Lagos midnight, the calendar shows Lagos dates.

---

## 7. Roles & permissions

```
 ┌────────────────────────────────────────────────────────┐
 │ superadmin   everything an admin has, PLUS:            │
 │              · /admin/product-updates (changelog CRUD, │
 │                feedback queue, status transitions)     │
 │              · the only role that manages the catalog  │
 ├────────────────────────────────────────────────────────┤
 │ admin        full admin suite EXCEPT product updates   │
 │              (page returns to dashboard with a notice) │
 │              2FA enforced (guard redirects to enroll)  │
 ├────────────────────────────────────────────────────────┤
 │ user         member surfaces only                      │
 │ team_member  member surfaces + team context            │
 └────────────────────────────────────────────────────────┘
```

---

## 8. CI / delivery

```
 push / PR ──► GitHub Actions (.github/workflows/test.yml)
                  ├─ php -l on every file
                  ├─ composer install
                  ├─ vendor/bin/phpunit --testsuite Unit (140 tests, DB-free)
                  └─ node --check on served JS
 deploy   ──► upload → composer install → run upgrade_live_to_v6.sql (once)
                  → delete installsql-now.php → SchemaGuard verifies on boot
```
