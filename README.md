<div align="center">

# Adsbooster.net

**Run paid ads and organic publishing from one naira-denominated dashboard.**

Launch campaigns on Meta, TikTok and Google through the Zernio ad engine —
publish to Facebook, Instagram, TikTok, X and LinkedIn through the
Zernio gateway — and let the background worker do the waiting.

[![PHP](https://img.shields.io/badge/PHP-8.3+-777BB4?style=flat-square&logo=php&logoColor=white)](https://php.net)
[![MySQL](https://img.shields.io/badge/MySQL-8.0%2B%20%7C%20MariaDB-4479A1?style=flat-square&logo=mysql&logoColor=white)](https://mysql.com)
[![Currency](https://img.shields.io/badge/Currency-NGN%20%F0%9F%87%B3%F0%9F%87%AC-16a34a?style=flat-square)](#pricing--wallet)
[![Timezone](https://img.shields.io/badge/Timezone-Africa%2FLagos-0ea5e9?style=flat-square)](#timezone)
[![License](https://img.shields.io/badge/License-MIT-green?style=flat-square)](LICENSE)

</div>

---

## What it does

| | |
|---|---|
| **Launch ads** | Pick the network, budget (₦), audience and creative. Zernio launches it out-of-band and Adsbooster only flips the status when the network confirms. |
| **Cross-post automatically** | The moment a campaign is live, its creative and copy are posted to your connected social channels on the same networks — through the Zernio gateway. |
| **Publish organically** | Write once, publish or schedule to every connected profile. Per-user profiles mean your accounts never mix with anyone else's. |
| **Optimize** | Opt-in AI Autopilot in the queue worker (SCALE/HOLD/REWORK/KILL per campaign, approve-first Copilot mode available, plain-English audit log with 1-click Undo, proof-of-savings card), A/B testing with hourly winner declaration, AI Media Buyer kill-switch rules (naira thresholds), campaign health checks, and live Zernio status sync. |
| **Track conversions** | Server-side CAPI/TikTok events routed through the gateway — no platform tokens ever stored locally. |
| **Get paid** | Naira wallet, Paystack + Flutterwave, invoices, referrals with automatic rewards, escrow-backed creator bounties. |

## The architecture in one picture

```
                    ┌──────────────────────────────┐
  visitors ────────►│  PHP 8.3 monolith (no fw)    │
  members  ────────►│  server-rendered + vanilla JS│
                    └──────────────┬───────────────┘
                                   │ enqueue (async_job_queue)
                                   ▼
                    ┌──────────────────────────────┐
                    │  cron/queue_worker.php       │   ← the ONLY gateway caller
                    │  claim → backoff → confirm   │
                    └───────┬──────────────┬───────┘
                            │              │
              ┌─────────────────────────────────────┐
              │ Zernio — the sole gateway           │
              │ ads: launch/pause/budget/metrics ·  │
              │ organic: posts · uploads · calendar │
              └───────────────┬─────────────────────┘
                              │ confirmed answers only
                              ▼
              local rows update ◄──── simulated payloads refused
```

**The one rule that keeps it honest:** request handlers never call a gateway.
They persist a local row and enqueue a job; the worker calls the network; only
a confirmed, non-simulated answer ever updates your data.

## Feature map

### Publishing engine
| Feature | What it does |
|---|---|
| Social Connect | OAuth through the gateway — sign in at the network's own site; the connection is verified before it is stored. |
| Per-user profiles | Each user owns a dedicated Zernio profile (created on first connect). Accounts from older installs are migrated automatically — accounts never mix between users. |
| Post Creator | Attach your image/video (click or drag, live phone preview), publish now or schedule. |
| Content Calendar | Month view, drag to reschedule, per-day notes, up to five email reminders per post. |
| Ad → organic cross-posting | Live campaigns are promoted organically on the channels they target — only after gateway confirmation. |
| Comments & results | Read, reply and moderate comments; pull likes, views and reach per post. |

### Ads engine
| Feature | What it does |
|---|---|
| Ad Launcher | Budget in ₦ with the network minimum enforced in naira, targeting (age/geo/interests), Meta destinations (website/WhatsApp/Messenger/IG Direct/call/lead forms), CTA + UTM, bidding/placements/flight dates, headline + copy AI assistance, pre-flight policy scan before any debit. |
| Campaign Manager | One-click pause/resume, duplicate, delete, live name/bidding/targeting patch — all async via the queue, gateway-first; budget scaling, spend pulled hourly. |
| Zernio status sync | A paused or completed campaign on the network becomes paused/completed locally — with an email, automatically. |
| A/B Test Studio | Split variants; the winner is declared and the budget moves by itself. |
| AI Media Buyer / Autopilot | Per-workspace and per-campaign (Autopilot vs approve-first Copilot) modes, +25%-max steps with 24h per-campaign cooldown, 7-day fatigue detector, audited decisions with Undo. Analytics shows true revenue/ROAS/profit (revenue ÷ spend), never vanity conversions-per-dollar. |
| WhatsApp & Google Business | WhatsApp templates created/queued from Channel Connections, CTWA attribution into conversion tracking; GBP multi-location posts, reviews with AI-drafted replies, per-location insights. |
| AI Growth Copilot | Chat over your real metrics; mutations are proposed and need your 1-click confirmation, everything in `audit_logs`. URL-to-Campaign onboarding drafts a plan + 30-day calendar from your site/PDF for review. |
| Capability matrix | Honest per-network availability (Permission-Dependent / Beta) from one shared source — rendered on Pricing; refused launches are refunded, never faked. |
| Ad Spy | Competitive briefs from proven ad templates. |
| Audience Builder | Segments and lookalike audiences from your best customers. |

### Business side
| Feature | What it does |
|---|---|
| Plans & wallet | NGN-native pricing; Paystack + Flutterwave with signature-verified webhooks. |
| Invoices & receipts | Generated per successful transaction and emailed branded. |
| Admin messaging | Email everyone, paid members only, free members only, or one user — chunked delivery, every send logged. |
| Referrals | Automatic rewards when a referred user tops up. |
| Developer API | REST v1 with a master key, rate limits, signed webhooks, and a JS SDK. |

## Pricing & wallet

Everything is **NGN-native** — prices are never converted from USD, so the
amount you see is the amount you pay. Wallet credits, plan fees, campaign
budgets and the AI Media Buyer thresholds are all in naira. The admin plan
builder edits ₦ prices with a mirrored `price_ngn` column so every surface
agrees.

## Timezone

The product runs on **Africa/Lagos (WAT, UTC+1)** — set once in the bootstrap
and inherited everywhere: PHP renders, MySQL session `time_zone` pinning
(`date('P')` → `+01:00`), cron schedules, post scheduling and billing cycles.

## Installation

> Full guide with troubleshooting and cPanel specifics:
> [`docs/installation.md`](docs/installation.md).

**You need:** PHP 8.3.38+ or 8.4.29+ (with `curl`, `pdo_mysql`, `mbstring`), MySQL 8 / MariaDB,
and a once-per-minute cron.

```bash
# 1. Point a vhost at the project (or drop it in htdocs)
# 2. Create an empty database named `adsbooster`
# 3. Open the site — the schema installs itself on first load
# 4. Composer (required for PHPMailer):
composer install
# 5. Credentials — NEVER edit committed files:
cp config/keys.local.php.example config/keys.local.php   # then fill it in
```

Add the cron (cPanel → Cron Jobs, every minute):

```
/usr/local/bin/ea-php83/root/usr/bin/php /home/YOURUSER/public_html/cron/queue_worker.php --once
```

Useful worker flags:

```bash
php cron/queue_worker.php --once              # one batch, exit (scheduler mode)
php cron/queue_worker.php                     # daemon (holds a flock single-instance lock)
php cron/queue_worker.php --retry-failed      # re-queue sandbox-held jobs
```

## Credentials policy (read before deploying)

**Never commit live keys.** Resolution order: `config/keys.local.php`
(git-ignored, .htaccess-blocked) → environment variables → `site_settings`.
The admin panel shows gateway/payment health read-only and **cannot** edit
keys — that is deliberate: the admin panel must never be a way to read or
replace live credentials.

> December 2026: live keys were found committed in `config/apikeys.php`.
> They have been removed from source and quarantined in
> `config/keys.local.php` — treat them as compromised and rotate every one
> of them at the provider before going live.

## Project structure

```
adsbooster/
├── *.php                    ← page controllers + views (public, member)
├── admin/                   ← the admin suite (users, messaging, plans, health…)
├── includes/                ← shared chrome: headers, footers, guards, SEO meta
├── modules/                 ← the brain: gateways, queue, engines, payments
│   ├── ThirdPartyGateway.php    ← the ONLY outbound surface (Zernio only)
│   ├── AsyncQueue.php           ← claim / backoff / supersede job runner
│   ├── admin_messaging.php      ← paid/free/single audience email engine
│   └── …                        ← one file per ability
├── cron/                    ← CLI-only scheduled tasks (queue_worker is the key one)
├── api/v1/                  ← REST API v1 (+ served UMD SDK)
├── config/                  ← bootstrap, db, keys (keys.local.php = real secrets)
├── database/                ← master schema (adsbooster_complete.sql) + migrations
├── assets/                  ← css/js (incl. the shared adsbooster-ui layer)
└── docs/                    ← installation, features, payments, referrals
```

## Documentation

| Document | Contents |
|---|---|
| [`docs/installation.md`](docs/installation.md) | Local + cPanel install, cron jobs, troubleshooting |
| [`docs/architecture.md`](docs/architecture.md) | Wireframed system architecture: request paths, async boundary, data domains, money path |
| [`docs/features.md`](docs/features.md) | Every feature, step by step |
| [`docs/payments-webhooks.md`](docs/payments-webhooks.md) | Payment verification & webhook URLs |
| [`docs/referrals.md`](docs/referrals.md) | The referral programme |
| [`DEPLOYMENT.md`](DEPLOYMENT.md) | Apache/Nginx, SSL, key provisioning (canonical cron schedule) |
| [`docs/openapi-v1.yaml`](docs/openapi-v1.yaml) | OpenAPI 3.1 description of REST API v1 |
| [`CLAUDE.md`](CLAUDE.md) | Agent/project invariants: async boundary, money path, gateway rules |
| [`error-found-prompt.txt`](error-found-prompt.txt) | Full audit: errors found + solutions |
| [`llms.txt`](llms.txt) | Answer-engine (AEO/GEO) index of the product |

## SEO / AEO / GEO

- **SEO**: per-page title/description overrides (Admin → SEO), canonical URLs,
  OpenGraph + Twitter cards, a live `sitemap.xml` built from real content,
  and a crawler policy (`robots.txt`) that indexes the marketing surface and
  blocks every private one.
- **AEO**: the FAQ page's visible Q&A is mirrored into schema.org `FAQPage`
  JSON-LD, so answer engines quote exactly what users see.
- **GEO**: `llms.txt` + `llms-full.md` describe the product for generative
  engines, and JSON-LD (`Organization`, `WebSite`, `SoftwareApplication`,
  ₦ offers, Lagos address) is emitted on every public page.

## Repository & SDK

| Resource | URL |
|---|---|
| Project repository | <https://github.com/FushionHub/adbooster_net> |
| JS/TS SDK | <https://github.com/FushionHub/adsbooster-js-sdk> |
| SDK on npm | <https://www.npmjs.com/package/adsbooster-js-sdk> |
| UMD build served by the app | `/api/v1/sdk/adsbooster.js` |

```bash
npm install adsbooster-js-sdk
```

```js
import { Adsbooster } from 'adsbooster-js-sdk';

const client = new Adsbooster({ apiKey: process.env.ADSBOOSTER_API_KEY });
const balance = await client.credits.balance();
const camp = await client.campaigns.create({ name: 'Q1 Drop', platform: 'meta', budget_amount: 25000 });
await client.posts.create({ platform: 'tiktok', caption: 'New drop 🚀 #ad', media_url: 'https://cdn.example.com/drop.mp4' });
```

## Security posture

Prepared statements everywhere · CSRF on every mutation · `e()` escaping ·
upload validation with MIME + size ceilings · SSRF guards before outbound
HTTP · HMAC-signed single-use OAuth states · hashed reset codes and remember
tokens · rate limiting on auth · 2FA (TOTP + email + backup codes) enforced
for admins · simulated gateway payloads never persisted · CLI-only cron ·
`config/` + `database/` + `uploads/` execution blocked by `.htaccess`.

---

*© 2026 Jamachi Mauricennadi · Adsbooster.net. Built in Lagos, Nigeria.*

## License

Released under the [MIT License](LICENSE) — the source code is open; the
Adsbooster.net name, hosted service and operational credentials remain with
the project owner (see the notice at the end of the LICENSE file).
