# Adsbooster.net — Professional Deployment & Developer Guide

This document provides a comprehensive, production-grade guide for deploying, configuring, and maintaining the **Adsbooster.net** platform on Linux (Ubuntu/Debian, RHEL/Rocky), Windows (Laragon/IIS/XAMPP), or Dockerized cloud environments.

---

## Table of Contents

1. [System Architecture](#1-system-architecture)
2. [Prerequisites & Requirements](#2-prerequisites--requirements)
3. [Step-by-Step Installation](#3-step-by-step-installation)
   - [Step 1: Clone Repository & Set Permissions](#step-1-clone-repository--set-permissions)
   - [Step 2: Database Creation & Migration](#step-2-database-creation--migration)
   - [Step 3: Application Configuration](#step-3-application-configuration)
   - [Step 4: Web Server Configuration (Apache & Nginx)](#step-4-web-server-configuration-apache--nginx)
   - [Step 5: PHP-FPM Configuration & Performance Tuning](#step-5-php-fpm-configuration--performance-tuning)
4. [Third-Party Services & API Keys](#4-third-party-services--api-keys)
   - [Groq Cloud AI Engine](#groq-cloud-ai-engine)
   - [SMTP Email Delivery (PHPMailer)](#smtp-email-delivery-phpmailer)
   - [Payment Gateways (Paystack & Flutterwave)](#payment-gateways-paystack--flutterwave)
5. [Core Subsystems Verification](#5-core-subsystems-verification)
   - [Two-Factor Authentication (2FA)](#two-factor-authentication-2fa)
   - [Blog & CKEditor 5 CMS](#blog--ckeditor-5-cms)
   - [Custom HTTP Error Pages](#custom-http-error-pages)
6. [Automated Scheduled Tasks (Cron Jobs)](#6-automated-scheduled-tasks-cron-jobs)
7. [Production Security & Hardening Checklist](#7-production-security--hardening-checklist)
8. [Troubleshooting & FAQ](#8-troubleshooting--faq)

---

## 1. System Architecture

Adsbooster.net is engineered as a high-performance, low-latency, modular PHP platform without heavyweight framework bloat:

```
┌─────────────────────────────────────────────────────────────┐
│                      Client Browsers                        │
└──────────────────────────────┬──────────────────────────────┘
                               │ HTTPS (TLS 1.3)
┌──────────────────────────────▼──────────────────────────────┐
│            Reverse Proxy / Web Server (Apache / Nginx)      │
│  - URL Rewriting & Clean Routing                            │
│  - Custom Error Routing (400, 401, 403, 404, 500, 503)       │
│  - Gzip / Brotli Compression & Cache Headers                │
└──────────────────────────────┬──────────────────────────────┘
                               │ FastCGI / mod_php
┌──────────────────────────────▼──────────────────────────────┐
│        PHP 8.3.38+ / 8.4.29+ Application Engine        │
│  ├── Modules: AI Engine, Email Service, Two-Factor (RFC6238) │
│  ├── Auth Guard & Role-Based Access Control (Admin/User)    │
│  └── CKEditor 5 Classic + HTML Email Delivery Engine        │
└──────────────┬──────────────────────────────┬───────────────┘
               │                              │
┌──────────────▼─────────────┐ ┌──────────────▼───────────────┐
│     MySQL 8.0+ / MariaDB   │ │  External Cloud Services     │
│   80 Tables (InnoDB, UTF8) │ │  - Groq AI (LLM text)        │
│   Database: `adsbooster`   │ │  - Groq AI (text) + rules AI │
│                            │ │  - SMTP Email Gateways       │
└────────────────────────────┘ └──────────────────────────────┘
```
---

## 2. Prerequisites & Requirements

### Server Requirements
| Component            | Minimum Specification                         | Recommended Specification     |
| :------------------- | :-------------------------------------------- | :---------------------------- |
| **Operating System** | Ubuntu 22.04 LTS / Debian 12 / Windows Server | Ubuntu 24.04 LTS              |
| **CPU**              | 2 vCPU Cores                                  | 4+ vCPU Cores                 |
| **RAM**              | 2 GB                                          | 4 GB - 8 GB                   |
| **Storage**          | 20 GB SSD                                     | 50 GB NVMe                    |
| **PHP**              | PHP 8.3.38+ or 8.4.29+ (8.2 and older are EOL) | Latest PHP 8.4.x          |
| **Database**         | MySQL 8.0+ or MariaDB 10.3+                   | MySQL 8.0.36+ or MariaDB 11.x |

### Required PHP Extensions
Ensure the following extensions are compiled and enabled in `php.ini`:
```ini
extension=pdo_mysql
extension=curl
extension=openssl
extension=mbstring
extension=fileinfo
extension=gd
extension=intl
```
(`zip` is **not** required — no application code path uses `ZipArchive`.)

---

## 3. Step-by-Step Installation

### Step 1: Clone Repository & Set Permissions

#### On Linux / Ubuntu:
```bash
# Navigate to web root
cd /var/www

# Clone repository
git clone https://github.com/FushionHub/adbooster_net.git adsbooster
cd adsbooster

# Own the code as your deploy user (root or your shell user) — never
# www-data. The web server only needs read access to source files and
# write access to the upload/cache directories below.
sudo chown -R root:www-data /var/www/adsbooster

# Set secure directory and file permissions
sudo find /var/www/adsbooster -type d -exec chmod 755 {} \;
sudo find /var/www/adsbooster -type f -exec chmod 644 {} \;

# Grant the web user write access ONLY where the app writes files
sudo chown -R www-data:www-data /var/www/adsbooster/assets/uploads /var/www/adsbooster/cache
sudo chmod -R 775 /var/www/adsbooster/assets/uploads /var/www/adsbooster/cache
```

#### On Windows (Laragon / XAMPP):
- Place project in `C:\laragon\www\adsbooster` or `C:\xampp\htdocs\adsbooster`.
- Ensure directory `assets\uploads` exists and is writable.

---

### Step 2: Database Creation & Migration

1. Connect to MySQL server via CLI or phpMyAdmin:
```bash
mysql -u root -p
```

2. Create the production database with the utf8mb4 character set:
```sql
CREATE DATABASE `adsbooster` 
  CHARACTER SET utf8mb4 
  COLLATE utf8mb4_general_ci;
```

3. Configure database credentials (Step 3 below), then open the site once in
   a browser: the guarded self-installer executes the bundled
   `database/adsbooster_complete.sql` (the canonical schema dump — 80
   tables) and then guarantees every missing table, seed setting and the
   gateway configuration via SchemaGuard. You do **not** import SQL by
   hand — this is the canonical bootstrap (see `docs/installation.md`).
   Manual phpMyAdmin import of the same dump is equivalent.

4. (Optional, legacy/manual installs only) Re-run the gateway migration if
   you imported a pre-Zernio-only dump:
```bash
php /var/www/adsbooster/database/migrate_gateways.php
```
   ⚠️ **Destructive:** this script `DROP`s and rebuilds `connected_accounts`.
   Back up the database first; never run it against a live production DB
   without a verified restore point.

---

### Step 3: Application Configuration

#### 1. Database Connection (`config/db.php`)
Credentials resolve in this order (`config/db.php` — class properties, no
`define()`s to edit): class defaults → `config/db.local.php` → environment
variables (env wins, per-field override) → localhost defaults (refused on
non-local hosts). Either create `config/db.local.php` (git-ignored, blocked
from web access) or set the env vars:

```php
<?php
return [
    'host'     => '127.0.0.1',
    'port'     => '3306',
    'dbname'   => 'adsbooster',
    'username' => 'adsbooster',
    'password' => 'YOUR-PASSWORD',
];
```

…or set `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` in the
web-server environment. Every PDO connection uses `charset=utf8mb4`.

#### 2. Site URL & Environment Settings (`config/site_setting_and_config.php`)
`BASE_URL` is **derived automatically** from the request host (scheme +
host allow-list; the bootstrap early-returns if `BASE_URL` is already
defined, so a stray `define()` wins silently — do not add one). To serve
multiple hostnames, extend the allow-list via the `ADSBOOSTER_ALLOWED_HOSTS`
env var (comma-separated); unknown hosts fall back to `adsbooster.net`.
For local development just browse to your vhost (e.g.
`http://localhost/adsbooster`) — nothing to configure.

#### 3. API Keys & Third-Party Gateways (`config/apikeys.php`)
`config/apikeys.php` defines **constants** (`ZERNIO_API_KEY`,
`PAYSTACK_SECRET_KEY`, `FLUTTERWAVE_SECRET_KEY`, `GROQ_API_KEY`,
`GEMINI_API_KEY`, `NVIDIA_API_KEY`, `SMTP_HOST`/`SMTP_USER`/`SMTP_PASS`/…)
— it is **not** a `return [...]` array, and example keys in that shape are
silently ignored. Provision live keys via, in resolution order:
environment variables → `config/keys.local.php` (git-ignored) →
encrypted `site_settings` (admin panel shows gateway/payment keys
**read-only**; the save loop silently drops `zernio_*`, `paystack_*` and
`flutterwave_*` keys by deliberate policy — see "Admin Key Policy" below).
Never commit live keys into `config/apikeys.php`.

---

### Step 4: Web Server Configuration (Apache & Nginx)

#### Option A: Apache 2.4 Configuration
Ensure `mod_rewrite` and `mod_headers` are enabled:
```bash
sudo a2enmod rewrite headers deflate
```

Create a VirtualHost configuration (`/etc/apache2/sites-available/adsbooster.conf`):
```apache
<VirtualHost *:80>
    ServerName adsbooster.net
    ServerAlias www.adsbooster.net
    DocumentRoot /var/www/adsbooster

    <Directory /var/www/adsbooster>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    ErrorLog ${APACHE_LOG_DIR}/adsbooster_error.log
    CustomLog ${APACHE_LOG_DIR}/adsbooster_access.log combined
</VirtualHost>
```

Enable site and restart Apache:
```bash
sudo a2ensite adsbooster.conf
sudo systemctl reload apache2
```

The repository includes a ready-to-use `.htaccess` file with preconfigured directives:
- RewriteEngine enabled for clean URLs.
- Custom ErrorDocuments:
  - `ErrorDocument 400 /400.php`
  - `ErrorDocument 401 /401.php`
  - `ErrorDocument 403 /403.php`
  - `ErrorDocument 404 /404.php`
  - `ErrorDocument 500 /500.php`
  - `ErrorDocument 503 /503.php`
- Security header enforcement (`X-Frame-Options`, `X-Content-Type-Options`).

---

#### Option B: Nginx + PHP-FPM Configuration
Create `/etc/nginx/sites-available/adsbooster`:
```nginx
server {
    listen 80;
    server_name adsbooster.net www.adsbooster.net;
    root /var/www/adsbooster;
    index index.php index.html;

    # Security Headers
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header X-XSS-Protection "1; mode=block" always;

    # Custom Error Pages
    error_page 400 /400.php;
    error_page 401 /401.php;
    error_page 403 /403.php;
    error_page 404 /404.php;
    error_page 500 /500.php;
    error_page 503 /503.php;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # Pass PHP scripts to FastCGI
    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/var/run/php/php8.3-fpm.sock;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        include fastcgi_params;
    }

    # Deny access to sensitive files
    location ~ /\.(ht|git) {
        deny all;
    }

    location ~ ^/(config|database|cron)/ {
        deny all;
        return 403;
    }
}
```

Enable site and test configuration:
```bash
sudo ln -s /etc/nginx/sites-available/adsbooster /etc/nginx/sites-enabled/
sudo nginx -t
sudo systemctl reload nginx
```

---

### Step 5: PHP-FPM Configuration & Performance Tuning

In `/etc/php/8.3/fpm/php.ini` or `/etc/php/8.3/apache2/php.ini`:
```ini
upload_max_filesize = 50M
post_max_size = 64M
memory_limit = 256M
max_execution_time = 120
date.timezone = Africa/Lagos
session.cookie_httponly = 1
session.cookie_samesite = "Lax"
expose_php = Off
```

---

## 4. Third-Party Services & API Keys

### Groq Cloud LPU (text) + NVIDIA NIM fallback
Adsbooster utilizes Groq's high-speed LPUs for ultra-fast ad copy generation, campaign audits, and P2P AI chat (text only). (Image and video generation engines were retired in December 2026 — creatives are attached by direct upload; the AI now focuses on ads optimization, A/B testing and competitive briefs. Portfolio/resume features were also retired and must not be re-added.)
1. Obtain a Groq API key from [Groq Console](https://console.groq.com/keys); NVIDIA NIM is the automatic text fallback.
2. The system automatically handles model failovers in priority order:
   - Text (Groq): `llama-3.3-70b-versatile` (first — established model), `openai/gpt-oss-120b`, `qwen/qwen3.8-27b`, `openai/gpt-oss-20b`
   - Text (NVIDIA NIM fallback): `mistralai/mistral-large-4-1t-a52b`, `deepseek-ai/deepseek-v4.1-flash`
3. Enter keys via `config/keys.local.php` or the `GROQ_API_KEY` / `NVIDIA_API_KEY` / `GEMINI_API_KEY` environment variables (Admin → Settings stores AI-provider keys in the encrypted settings layer; gateway/payment keys remain env/file-only by policy).
4. If every provider fails, generation fails honestly and the credit is refunded — there is intentionally **no** heuristic/template fallback pretending to be AI.

### Single-Gateway Integration: Zernio V2
Adsbooster routes **100% of external platform traffic exclusively through one unified third-party gateway** — Zernio — eliminating the need to register and maintain individual direct platform developer applications (direct Meta Graph, TikTok Marketing, Google Ads API, Snapchat Marketing API). Bundle.social was retired as a provider in 2026: organic publishing, ad campaigns, calendar and conversion tracking all run on Zernio. See `docs/ZERNIO_INTEGRATION.md` for the full endpoint map and the V1-exception list.

#### What the gateway covers:
1. **Organic engine (`https://api.zernio.com/v2`, Bearer key, official SDK `Zernio\\V2\\ZernioV2Client`)**:
   - Connection provisioning: `POST /v2/connections` (the browser lands on the returned authorization URL); connected profiles listed via `GET /v2/accounts`; per-user isolation via dedicated Zernio profiles (`POST|GET /v2/profiles`, `externalId = adsbooster_user_{id}`).
   - Publishing: `POST /v2/posts` (immediate or scheduled), per-post analytics `GET /v2/metrics/posts`, deletion `DELETE /v2/posts/{id}` — all dispatched from the owner's own Zernio profile.
   - Google Calendar: `POST|DELETE /v2/calendars/events`.
   - Connect URLs generated via `ThirdPartyGateway::getOrganicConnectUrl($userId, $platform)` (route `dashboard.php?action=connect_organic&platform=…`).
   - **OAuth Landing Callback URL**:
     ```text
     https://yourdomain.com/dashboard.php?action=social_connected
     ```
     (Zernio redirects the browser back to `redirectUrl` as-is, or with `?error=` appended.)
   - Rows persist in `connected_accounts` with `gateway_provider = 'zernio'` and `account_type = 'organic_profile'`. Legacy `bundle_social` rows are preserved as history and marked `expired`.

2. **Ads engine (same V2 client, `https://api.zernio.com/v2`)**:
   - Campaign creation: `POST /v2/ad-accounts/{id}/ads` (or `…/messaging-ads` for messaging CTAs) with an `Idempotency-Key` header; Zernio answers HTTP 202 + a job which the gateway awaits (`GET /v2/jobs/{id}`) so callers receive a settled campaign id, never a bare ticket.
   - Campaign lifecycle: detail `GET /v2/campaigns/{id}`, status/budget writes `PATCH /v2/campaigns/{id}`, delete `DELETE /v2/campaigns/{id}`, telemetry `GET /v2/metrics/campaigns`, targeting suggestions `GET /v2/ad-accounts/{id}/targeting/search`, connected platform ad accounts `GET /v2/ad-accounts` — feeding the anti-burn kill switches across Meta, TikTok, Google, LinkedIn, Pinterest, X and Reddit Ads.
   - Ad-account connect flow (documented, no completion step on your side): ensure profile `POST /v2/profiles {externalId}` (HTTP 409 conflict → `GET /v2/profiles?externalId=…`), then `POST /v2/connections {platform, profileId, redirectUrl}` → `{authUrl, status}` (or an already-connected answer). Zernio completes OAuth on its own callback and redirects the browser to `redirectUrl` as-is.
   - Server-side conversion delivery (Meta CAPI & TikTok Events through Zernio's unified endpoint): `POST /v2/tracking/conversions` via `ThirdPartyGateway::sendConversionEvent()` — V2 requires a Zernio SocialAccount id plus its configured destination id.
   - The deprecated V1 surface (`https://zernio.com/api`, frozen after 2027-03-07) is no longer called at runtime — every dispatch goes through `makeV2Request()`; see `docs/ZERNIO_INTEGRATION.md`.
   - Generates ad account connection URLs via `ThirdPartyGateway::getZernioAdConnectUrl($userId, $network)` (dashboard route `dashboard.php?action=connect_zernio&platform=…`).
   - **OAuth Landing Callback URL**:
     ```text
     https://yourdomain.com/dashboard.php?action=zernio_connected
     ```
   - Stores `zernio_campaign_id` and `zernio_ad_account_id` in `ad_campaigns` table.

#### Credential Configuration:
Gateway credentials are provisioned via `config/keys.local.php` or the environment (never committed). They are **not editable** from `/admin/settings.php` — that page shows read-only health only:
```php
'zernio_api_key' => 'zrn_live_your_actual_api_key',
```
The base URLs are canonical constants inside `modules/ThirdPartyGateway.php` (`https://api.zernio.com/v2` for V2, `https://zernio.com/api` for the deprecated V1 surface) and are forced on every request, so stale rows in `third_party_gateways.base_url` can never mis-route traffic.

*Sandbox Resilience*: If the key remains at the placeholder default (`YOUR_ZERNIO_API_KEY`), the platform automatically activates mock sandbox simulation (`simulated: true` in every payload), allowing local staging, UI testing, and smoke testing without live third-party network accounts. Simulated answers are never persisted as real outcomes — the async queue terminal-fails them with a `SIMULATED:` log prefix and the retry loop re-opens them for live-key runs (`mysql> SELECT … FROM async_job_queue WHERE error_log LIKE 'SIMULATED:%'` shows every held job).


### Public REST API v1, Rate Limiting & Webhooks
1. **Unified Master API Key**: Single key granting access to all resources (`read`, `write`, `ads`, `ai`, `social`, `directory`, `wallet`, `reviews`). Generate keys in `api-settings.php`.
2. **Rate Limiting**: Monitored via the `api_rate_limits` table with a sliding 60-second window (60 requests/minute). Requests exceeding quota receive HTTP 429 with standard headers:
   - `X-RateLimit-Limit: 60`
   - `X-RateLimit-Remaining: 0`
   - `X-RateLimit-Reset: <timestamp>`
3. **Webhooks**: Outbound notifications are signed with `HMAC-SHA256` in the `X-Adsbooster-Signature` header. Developers can test endpoints using the "Ping Test" button in `api-settings.php`.

### SMTP Email Delivery (PHPMailer)
Adsbooster is an **email-first** platform. All major interactions (signups, password resets, 2FA OTP codes, ad status updates, marketplace inquiries) dispatch responsive HTML emails.
- Bundled PHPMailer is loaded from `vendor/autoload.php`.
- Set SMTP credentials in `config/apikeys.php`.
- Test outbound email delivery by navigating to `https://your-domain.com/send-email.php`.

---

## 5. Core Subsystems Verification

After deployment, test the following endpoints to verify all components:

| Endpoint                   | Purpose                                                                  | Expected Status  |
| :------------------------- | :----------------------------------------------------------------------- | :--------------- |
| `/index.php`               | Homepage with dynamic Verified Directory & Reviews showcase              | HTTP 200         |
| `/marketplace.php`         | Business & Product Directory with WhatsApp/Phone filters                 | HTTP 200         |
| `/post-creator.php`        | Direct media upload with live preview → multi-network publish            | HTTP 200 (login) |
| `/api/v1/ugc.php`          | RETIRED — AI UGC generation deleted 2026-12; shim answers 410 GONE        | HTTP 410         |
| `/developer-docs.php`      | Encyclopedic A–Z Developer Documentation & code generators               | HTTP 200         |
| `/api-settings.php`        | Master API Key console, Rate limit monitor & Webhook Tester              | HTTP 200         |
| `/status.php`              | Live service uptime & network latency telemetry                          | HTTP 200         |
| `/security-2fa.php`        | Google Authenticator RFC 6238 & Email OTP 2FA setup                      | HTTP 200         |
| `/admin-login.php`         | Administrative login with TOTP 2FA verification challenge                | HTTP 200         |
| `/admin/index.php`         | Admin dashboard — 34 admin pages, user management, maintenance mode      | HTTP 200 (admin) |
| `/portfolio.php?u=demo`    | Dedicated public portfolio view (accessible without login)               | HTTP 200         |
| `/reviews.php`             | Community review submission portal (Pro vs Free 5-day rule)              | HTTP 200         |
| `/send-email.php`          | Outbound HTML Email Studio with CKEditor 5                               | HTTP 200         |
| `/p2p-chat.php`            | P2P Chat with AI Growth Consultant bot & deal proposals                  | HTTP 200         |
| `/blog-manage.php`         | CKEditor 5 Blog Article Creator & Manager                                | HTTP 200         |
| `/api/v1/public-analytics.php` | Public aggregate analytics feed (no auth, GET only, 30 req/min/IP)   | HTTP 200 JSON    |
| `/404.php`                 | Custom 404 Error handler with live search                                | HTTP 404         |

### Feature Smoke Test (after first login)

1. **Media upload + preview** — Post Creator or Ad Launcher → click or drag an image/video onto the dropzone → it renders live in the phone preview with the right type badge.
2. **AI copywriting** — Ad Launcher → *AI Ad Copywriter* with a one-line brief → headline + primary text are filled and the live preview updates.
3. **Cross-posting** — launch a paid campaign on a connected network → the worker also dispatches the creative organically through the owner's own Zernio profile (see the campaign targeting_spec `ad_promotion_*` markers).
4. **Per-user profiles** — connect two users separately; each lands in its own Zernio profile (`adsbooster_user_{id}`), never sharing accounts.


---

## 6. Automated Scheduled Tasks (Cron Jobs)

Set up automated background maintenance and gateway worker jobs via crontab:
```bash
sudo crontab -u www-data -e
```

Add the following production schedule:
```cron
# 1. Async queue worker — EXECUTES every queued gateway job: organic post
#    dispatch, campaign launch/pause/budget/delete/patch, conversion events,
#    inbox/boost/WhatsApp-template jobs (runs every minute).
#    Without this entry NOTHING external ever executes: no scheduled post is
#    published, no paid campaign launches, and queued jobs sit in
#    async_job_queue forever. Piggybacks (throttled, same process): AI
#    Autopilot evaluation (~20 min), A/B winner declaration (hourly),
#    post reminders (every cycle).
* * * * * php /var/www/adsbooster/cron/queue_worker.php --once >> /var/log/adsbooster_cron.log 2>&1

# 2. Safety-net producer: scans for due scheduled_posts rows whose queue
#    insert was missed and enqueues them (publishing itself is the worker's
#    job — this script makes no gateway call). Every minute.
* * * * * php /var/www/adsbooster/cron/publish_scheduled_posts.php >> /var/log/adsbooster_cron.log 2>&1

# 3. Ingest real-time campaign performance metrics from Zernio Ads Gateway (hourly)
0 * * * * php /var/www/adsbooster/cron/pull_campaign_metrics.php >> /var/log/adsbooster_cron.log 2>&1

# 4. Legacy AI Media Buyer rules daemon (every 15 minutes). The newer
#    AiAutopilot SCALE/HOLD/REWORK/KILL pass also runs inside queue_worker
#    above; both only enqueue jobs and dedupe by queue subject keys.
*/15 * * * * php /var/www/adsbooster/cron/auto_buyer_daemon.php >> /var/log/adsbooster_cron.log 2>&1

# 5. Campaign Doctor — Health analysis & safe autopilot optimizations (daily at 03:00 UTC)
0 3 * * * php /var/www/adsbooster/cron/campaign_doctor.php >> /var/log/adsbooster_cron.log 2>&1

# 6. A/B Split Test Winner Evaluation (daily at 04:00 UTC) — belt-and-braces;
#    queue_worker already declares due winners hourly.
0 4 * * * php /var/www/adsbooster/cron/ab_test_winner.php >> /var/log/adsbooster_cron.log 2>&1

# 7. Check wallet auto-refill thresholds and notifications (hourly at :30)
30 * * * * php /var/www/adsbooster/cron/auto_refill_check.php >> /var/log/adsbooster_cron.log 2>&1
```

> This is the canonical schedule. `docs/installation.md` mirrors it —
> if the two ever disagree, this file (and the cron file headers) win.

---

## 7. Production Security & Hardening Checklist

- [ ] **HTTPS / SSL Certificate**: Install a free SSL certificate via Certbot:
  ```bash
  sudo certbot --apache -d adsbooster.net -d www.adsbooster.net
  ```
- [ ] **Database Access Restriction**: Ensure MySQL listens on `127.0.0.1` and is not exposed to the public internet (`bind-address = 127.0.0.1` in `my.cnf`).
- [ ] **Error Visibility**: Ensure `display_errors = Off` and `log_errors = On` in production `php.ini`.
- [ ] **Admin Default Password**: Login as `admin@adsbooster.net` and change the default administrative password immediately.
- [ ] **2FA Enforcement**: Enable Two-Factor Authentication on all administrative accounts via `/security-2fa.php`.
- [ ] **Upload File Type Whitelisting**: Handled in PHP backend via `finfo_file()` MIME-type validation. Never trust file extensions alone.

---

## 8. Troubleshooting & FAQ

#### Q: How do I test the custom error pages?
Directly request a non-existent URL (e.g., `https://your-domain.com/non-existent-page`) to test `404.php`, or visit `/500.php` / `/403.php` to verify dark-mode error styling and redirection buttons.

#### Q: What if Groq AI returns a 404 model error?
The `AIEngine` class in `modules/ai_engine.php` includes automated model failovers. If `llama-3.3-70b-versatile` is unavailable it cascades to `openai/gpt-oss-120b`, `qwen/qwen3.8-27b`, `openai/gpt-oss-20b`, then Gemini/NVIDIA text providers; if all fail, the credit is refunded and the failure is reported — no fabricated fallback text is ever returned.

#### Q: Where are email dispatch audit logs stored?
All outbound emails sent through `EmailService::sendBrandedMail` or `EmailService::sendDirectEmail` are logged in the `email_logs` MySQL table with status, recipient, and timestamps.

---
*Maintained by the Adsbooster Engineering Team. For technical inquiries, contact support@adsbooster.net.*

---

## Upgrading an existing live database (December 2026 product line)

If your server already runs the previous release, apply the additive upgrade
**without touching your data**:

```bash
mysql -u <db_user> -p <db_name> < database/upgrade_live_to_v6.sql
```

It creates the new product-updates/feedback tables, adds the webhook retry
counter, retires the orphaned `marketplace_listings` table (after moving any
rows into `marketplace_items`), and updates the Zernio gateway base URL.
Idempotent — safe to re-run. Then deploy the new code and let the SchemaGuard
verify on first boot.

**After installing:** delete `installsql-now.php` from the server, and
promote your admin account to the new superadmin role to manage the product
catalog at `/admin/product-updates`:

```sql
UPDATE users SET role = 'superadmin' WHERE email = 'you@yourdomain.com' AND role = 'admin';
```
