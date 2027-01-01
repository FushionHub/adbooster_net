# AdBooster — Remediation Report (Attached Audit Findings)

Date: 2026-12-26
Scope: Full cross-check of `find-errors.txt` and `found-error.txt` against source, plus the mandatory gaps required by `prompts-md/writing-block*.md`.

---

## ATTACHED AUDIT FINDINGS — REMEDIATION RESULTS

### A. Original findings from `find-errors.txt` (17/17 confirmed FIXED)

| ID | What was wrong | Why | What changed | Files | Tests | Status |
|----|----------------|-----|--------------|-------|-------|--------|
| 001 | Superadmin locked out of admin login/2FA/impersonation exit | Query filtered `role = 'admin'` only | `role IN ('admin','superadmin')` | admin-login.php, admin/totp-verify.php, admin/exit-impersonate.php | php -l; grep verified | **FIXED AND VERIFIED** |
| 002 | Superadmin excluded from blog management | Role check omitted `superadmin` | `in_array(role, ['admin','superadmin'])` | blog-details.php, blog-edit.php, blog-manage.php | php -l; grep verified | **FIXED AND VERIFIED** |
| 003 | Superadmin excluded from invoice view | Same role-check omission | same fix | invoice.php | php -l; grep verified | **FIXED AND VERIFIED** |
| 004 | Superadmin deletable/managed as normal admin | `role === 'admin'` comparison | `in_array(..., ['admin','superadmin'])` | admin/users.php:27 | php -l; grep verified | **FIXED AND VERIFIED** |
| 005 | `migrate_gateways.php` DROPs `connected_accounts` with no warning | Destructive migration lacked operator warning | Safety comment added above DROP | database/migrate_gateways.php:39 | grep verified | **FIXED AND VERIFIED** (backup remains operator responsibility) |
| 006 | Ticket upload allowed 55MB while message said 5MB | Size check typo | Limit set to 5MB | tickets.php:36 | grep verified | **FIXED AND VERIFIED** |
| 006r | *Residual:* admin reply message said "under 55MB" for a 15MB limit | First pass fixed only the client-side check | Message corrected to "under 15MB" | tickets.php:83 | php -l | **FIXED AND VERIFIED** |
| 007 | No CSRF on mark_notifications_read.php | State-changing endpoint skipped `csrf_verify()` | `csrf_verify()` after POST-method gate | modules/mark_notifications_read.php:24 | grep verified | **FIXED AND VERIFIED** |
| 008 | AI bot seeded with `role = 'admin'` | INSERT used admin role | INSERT → `'user'` | p2p-chat.php:34 | grep verified | **FIXED AND VERIFIED** |
| 008r | *Residual:* in-memory fallback array still `'role' => 'admin'` | First pass missed the fallback | Fallback → `'role' => 'user'` | p2p-chat.php:37 | php -l | **FIXED AND VERIFIED** |
| 009 | `<section>` rendered after `</html>` in about.php | Section placed after footer include | Section moved before footer; structure verified balanced (139/139 divs, 9/9 sections) | about.php | php -l; balance check | **FIXED AND VERIFIED** |
| 010 | Undefined `$segments` in API handlers | Dead `isset($segments[1])` reference | Removed | api/v1/campaigns.php, api/v1/posts.php | grep verified (no refs remain) | **FIXED AND VERIFIED** |
| 011 | Arbitrary file upload — calendar.php | Extension-only check, direct `move_uploaded_file` | `validate_upload()` + `store_upload()` (MIME/extension/size) | calendar.php:33-37 | grep verified | **FIXED AND VERIFIED** |
| 012 | Arbitrary file upload — create-listing.php | Same | Same helpers | create-listing.php:57-61 | grep verified | **FIXED AND VERIFIED** |
| 013 | Arbitrary file upload — admin/tickets.php | Same | Same helpers | admin/tickets.php:21-25 | grep verified | **FIXED AND VERIFIED** |
| 014 | `require` instead of `require_once` | Header includes only converted | **Residual:** 5 footer includes converted too | project-details.php:208, contact.php:187, services.php:594, service-details.php:303, projects.php:202 | php -l; grep (0 remain) | **FIXED AND VERIFIED** |
| 015 | `catch (Exception)` misses PHP `Error`s | Incomplete first pass | **Residual:** all 23 remaining blocks in 8 files → `catch (\Throwable)` | modules/achievement_service.php (3), modules/ab_test.php (1), modules/referral_engine.php (4), modules/policy_scanner.php (3), modules/content_calendar.php (2), modules/campaign_doctor.php (4), modules/notification_service.php (5), ecommerce-sync.php (1) | php -l; grep (0 remain) | **FIXED AND VERIFIED** |
| 016 | cURL handle leak when exception thrown | `curl_close` outside `finally` | Moved into `finally` | modules/ai_engine.php:148-149 | php -l; grep verified | **FIXED AND VERIFIED** |
| 017 | `catch (Throwable)` without leading backslash | Global-namespace resolution | All converted to `\Throwable` | includes/tracker.php, profile.php, admin/ai-media-buyer.php | grep (0 remain) | **FIXED AND VERIFIED** |

### B. New gaps discovered during the cross-check (all FIXED)

| ID | What was wrong | Why it mattered | What changed | Files | Tests | Status |
|----|----------------|-----------------|--------------|-------|-------|--------|
| G-018 | **Google Tag Manager `GTM-NZDVJ9PK` was not implemented anywhere** — the ID appeared only in the prompt files | writing-block.md §11 and writing-block (1).md §1/§14 mandate it | Consent-aware loader: dataLayer bootstrap + Consent Mode `default` pushed **before** `gtm.js`; only reachable via `loadTracking(analytics, marketing)`; `consent update` on later changes including full revoke; no noscript bypass; container id overridable via site_settings `gtm_container_id` (default `GTM-NZDVJ9PK`) | includes/cookie_consent.php | 9 PHPUnit tests + 49 node behavior assertions | **FIXED AND VERIFIED** (container rendering verified live-URL only; GTM admin-side container config not verifiable from code) |
| G-019 | Cookie consent + tracking gate existed only on public pages | App, admin and whitelabel-portal pages had no banner and could never consent-gate tracking | `cookie_consent.php` now included in app, admin and client-portal layouts | includes/app_footer.php, admin/footer.php, client-approval.php | php -l; include-path verified | **FIXED AND VERIFIED** |
| G-020 | Privacy Center wrote `consent_analytics`/`consent_marketing` cookies; banner/GTM gate reads `consent_prefs` under `adsbooster_consent_prefs` | Choices made in the Privacy Center never reached the tracking gate (stale tracking after revoke) | `save_consents` now also writes `adsbooster_consent`, `adsbooster_consent_uuid`, `adsbooster_consent_prefs` (preserving the preferences category) | privacy-center.php | php -l; node tests for both cookie shapes | **FIXED AND VERIFIED** |
| G-021 | Privacy Center pre-ticked optional consent boxes (`: true` default) | Pre-ticked consent is not valid consent; contradicted the banner's no-default | Defaults OFF; falls back to banner cookie for legacy rows; tolerant of URL-encoded values | privacy-center.php | php -l | **FIXED AND VERIFIED** |
| G-022 | No control to reopen cookie settings after the initial decision | Required by writing-block.md §12 | Persistent, aria-labelled cookie button (bottom-left) on every layout; closing a re-opened panel does not force re-confirmation | includes/cookie_consent.php | PHPUnit + node reopen/close assertions | **FIXED AND VERIFIED** |
| G-023 | Consent handler URL fell back to `window.BASE_URL \|\| ''` (never defined globally) | Subdirectory installs 404'd → consent records silently dropped | Falls back to server-derived `BASE_URL` | includes/cookie_consent.php | PHPUnit assertion; node decode check | **FIXED AND VERIFIED** |
| G-024 | Banner consent rows never linked to `user_id` | Privacy Center could not show/amend the visitor's real banner choice | Handler records/associates `user_id` from session on insert and update | includes/cookie_consent_handler.php | php -l; schema confirmed `user_id DEFAULT NULL` | **FIXED AND VERIFIED** |

### C. `found-error.txt` claims — spot-checked

Claims re-verified in source: BASE_URL host allow-list (config/site_setting_and_config.php:39), synthetic social-account resolver removal (no `bndl_` ids), bounty sample-data-on-GET removal, DB-driven home testimonials (index.php:864-873), self-chat remap removal, upload helpers across calendar/create-listing/admin-tickets/dating-search, Zernio V1 (`zernio.com/api/v1`) vs V2 (`api.zernio.com/v2`, `zernio-dev/zernio-php`) roots, snapchat/microsoft platform aliases, `ads/ctwa` route + `wa_message_template_id`, Google Business queued V2 publish (`zernio_google_business_post`) with idempotency key. **All confirmed present.**

---

## Verification executed

| Check | Result |
|-------|--------|
| `php -l` on **every** PHP file (excl. vendor/uploads), PHP 8.5.4 | **0 errors** |
| `composer validate --no-check-publish` | valid |
| PHPUnit **Unit** suite | **153 tests, 448 assertions — ALL PASS** (144 pre-existing + 9 new `CookieConsentGtmTest`) |
| PHPUnit **Integration** suite (71 tests) | **BLOCKED BY EXTERNAL DEPENDENCY** — this machine's MySQL root uses socket auth (`ERROR 1698`), sudo requires a password, `phpunit.xml` forces `root@127.0.0.1:3306`; no test DB can be provisioned here. Not a code defect. |
| Consent/GTM behavior tests (node, on the rendered script), 49 assertions | **ALL PASS** — no tracking before consent; single GTM injection; Consent Mode default precedes load; consent update on change/revoke; PHP-encoded + raw prefs cookies; malformed cookie fails safe; banner/FAB/reopen/close flows |
| `git diff --check` | n/a — working tree is not a git checkout in this environment |
| Live flows (superadmin login, ticket creation, uploads) | **NOT RUN** — requires Apache + provisioned database (unavailable here) |

## Files changed this session

`p2p-chat.php`, `tickets.php`, `project-details.php`, `contact.php`, `services.php`, `service-details.php`, `projects.php`, `ecommerce-sync.php`, `modules/referral_engine.php`, `modules/ab_test.php`, `modules/policy_scanner.php`, `modules/achievement_service.php`, `modules/content_calendar.php`, `modules/campaign_doctor.php`, `modules/notification_service.php`, `includes/cookie_consent.php`, `includes/cookie_consent_handler.php`, `includes/app_footer.php`, `admin/footer.php`, `client-approval.php`, `privacy-center.php`, `cookie-policy.php`, `tests/Unit/CookieConsentGtmTest.php`

## Honest limitations

- GTM container contents (which tags fire inside `GTM-NZDVJ9PK`) are configured in Google's GTM UI and cannot be verified from this codebase; the code guarantees only that the container loads consent-gated with Consent Mode defaults.
- Integration tests and browser-level flows remain unverified in this environment (no database credentials). Run `php vendor/bin/phpunit` on a machine with the test DB provisioned, and the `find-errors.txt` "NEXT STEPS" web checks through Laragon, to close them out.
- The broader writing-block transformation (Zernio-only gateway migration, full frontend redesign, legal overhaul, CI hardening, database audit) is not part of this remediation session and remains outstanding.

---

# Session 2 — Independent cross-check + live verification (2026-12-27)

Per `writing-block (2).md` §20.6, every finding in `find-errors.txt` and
`found-error.txt` was re-verified against the source tree in this session —
none were taken on the previous report's word.

## ATTACHED AUDIT FINDINGS — REMEDIATION RESULTS (session 2)

### Re-verification of all prior findings

| Group | Result |
|-------|--------|
| Findings 001–017 | **All confirmed FIXED in source** (line-level re-check: role queries, upload helpers, `require_once` conversion, `\Throwable` catches, `curl_close` in `finally`, CSRF on `mark_notifications_read`, GTM/consent implementation) |
| Residuals R-006, R-008, R-014, R-015 | **All confirmed FIXED** |
| Gaps G-018 … G-024 (GTM + consent) | **All confirmed FIXED** — `GTM-NZDVJ9PK` consent-gated loader present, all four layouts include the banner, Privacy Center/banner cookie desync resolved, reopen control present, handler URL and `user_id` association fixed |
| `found-error.txt` claims (1–13) | **All confirmed present in source** (synthetic account resolver, async calendar publish, escrow transactions, GET-seed removal, upload helpers, BASE_URL allow-list, Zernio V1/V2 roots, CTWA + Microsoft/Snapchat aliases, Google Business queued publish) |

### New findings discovered and fixed in this session

| ID | What was wrong | Why it mattered | What changed | Files | Verification | Status |
|----|----------------|-----------------|--------------|-------|--------------|--------|
| N-025 | **Admin panel infinite redirect loop**: after guard-forced 2FA enrolment, `admin/totp-verify.php` required `$_SESSION['admin_pending_totp']` (set only by the login flow), bounced to `admin-login`, which bounced the authenticated session back to the guard | Admins were **permanently locked out** of `/admin` after enrolling in 2FA (measured: 50 redirects until curl's cap) | `admin/totp-verify.php` falls back to the current session's admin when the flag is absent (challenge still fully verified); `security-2fa.php` records `admin_2fa_verified` after successful enrolment | admin/totp-verify.php, security-2fa.php | Reproduced the loop live, fixed, then ran the full journey: login → forced enrolment → TOTP challenge → **admin dashboard 200** | **FIXED AND VERIFIED (live)** |
| N-026 | 2FA setup page hotlinked its QR from `api.qrserver.com`; the URL embeds the otpauth URI | The account's **live TOTP secret + email were disclosed to a third party** on every 2FA setup | QR rendered client-side with the already-loaded qrcodejs (manual Base32 key remains for no-JS/offline); `TwoFactorAuth::getQRCodeUrl()` removed; regression test added | security-2fa.php, modules/two_factor.php, tests/Unit/TwoFactorAuthTest.php | Page contains `qrCodeCanvas`, zero `qrserver` references; new PHPUnit test passes | **FIXED AND VERIFIED** |
| N-027 | Raw `$e->getMessage()` shown to end users (SQL driver text, SMTP errors, Google response bodies) and rendered as "raw error:" on the **public** status page | Internal schema/driver details leaked to browsers | Every site: `error_log()` for the real cause + generic actionable message | create-listing.php, ecommerce-sync.php, onboarding.php (×2), oauth-callback.php, billing.php, social-connect.php (×2), modules/google_auth.php, admin/product-updates.php, admin/ai-media-buyer.php, status.php (×2) | `php -l` clean; grep shows no user-facing `getMessage()` remains in web flows | **FIXED AND VERIFIED** |
| N-028 | Integration suite **blocked**: `phpunit.xml` forced `DB_PORT=3306` and `tests/make-test-db.php` hardcoded host/port; this box's MySQL root is socket-auth only | 71 integration tests could never run on this machine | Env defaults kept but no longer force-overridable; `make-test-db.php` honours `DB_HOST/DB_PORT/DB_USER/DB_PASS/DB_SOURCE_NAME/DB_NAME`; `scheduled_posts` added to the clone list | phpunit.xml, tests/make-test-db.php | Isolated MySQL 8.4 instance on 3307 → **Integration 71/71 PASS** | **FIXED AND VERIFIED** |
| N-029 | `migrate_gateways.php` aborted mid-migration when `scheduled_posts` was absent, silently skipping the `site_settings` gateway seeding | Fresh/minimal schemas got a half-migrated gateway config | Step 4 skips with a notice when the table is missing so later steps always run | database/migrate_gateways.php | Re-ran migration in the test DB → `Migration completed successfully!` | **FIXED AND VERIFIED** |
| N-030 | `PaymentProcessorCompleteTransactionTest` only passed on machines with Flutterwave keys configured (availability is validated before the payer lookup — the documented no-DB contract) | Environment-dependent test; failed here | Test supplies dummy Flutterwave credentials via the environment so it reaches the user-not-found branch deterministically; **`modules/payments.php` order deliberately left unchanged** so both documented contracts hold | tests/Integration/PaymentProcessorCompleteTransactionTest.php | Full suite green | **FIXED AND VERIFIED** |
| N-031 | Queue **pointlessly retried permanent failures** (missing connected account, ownership/validation refusals) 5× with backoff | Audit recommendation: permanent policy/missing-account failures must stay visibly actionable, not retried into noise | `AsyncQueue::isPermanentFailure()` — conservative permanent-marker list makes those terminal on attempt 1 (still re-queueable with `--retry-failed`) | modules/AsyncQueue.php | `database/smoke_gateways.php`: missing-account job now `FAILED (terminal, attempt 1/5)` | **FIXED AND VERIFIED** |
| N-032 | `database/smoke_gateways.php` did not pass the now-required campaign owner to `launchPaidCampaign` | Smoke suite reported 3 false failures after the anti-impersonation guard landed | Smoke payload includes `user_id` (with a comment explaining the guard) | database/smoke_gateways.php | **43/43 smoke assertions pass** | **FIXED AND VERIFIED** |

### Verification executed (session 2)

| Check | Result |
|-------|--------|
| `php -l` on every PHP file (excl. vendor/uploads), PHP 8.5.4 | **0 errors** |
| `composer validate --no-check-publish` | valid |
| PHPUnit full suite (Unit + Integration) | **224 tests, 633 assertions — ALL PASS** (Integration previously blocked, now green against an isolated MySQL 8.4 on port 3307) |
| `database/smoke_gateways.php` | **43/43 PASS** (was 40/43 before N-031/N-032) |
| `database/smoke_simulated_guards.php` | **5/5 PASS** |
| Live flows via PHP built-in server + isolated DB | **All executed**: superadmin login → forced 2FA enrolment → TOTP challenge → admin dashboard (loop from N-025 reproduced then fixed); superadmin surfaces `admin/index`, `admin/users`, `admin/tickets`, `admin/settings`, `blog-manage` → 200; `invoice?id=` → 200 for superadmin; user login → dashboard 200; ticket creation with PNG → row + file stored; PHP payload spoofed as `image/png` **rejected** (no row, no file); marketplace listing with image → row + fee transaction + stored image; CSRF: `POST /mark-notifications-read` without/with bad token → **403 `Invalid security token.`**, GET → 405 |
| `git diff --check` / history | Local repo had **zero commits**; reconciled onto `origin/main` (blobless fetch) and committed in feature-sized commits (see Git section below) |

### Honest limitations (session 2)

- Live Zernio/Bundle.social API calls were **not** exercised (no gateway credentials here); all gateway behaviour verified through sandbox/simulated guards, which the smoke suite proves are fail-closed.
- Apache/Laragon-specific behaviour (`.htaccess` rewrites, mod_php) not re-tested; the PHP built-in server was used with a router mirroring the rewrite rules.
- **Data-protection decision:** `livedbsqlfile.sql` (35 MB live export: real users, emails, password hashes) is deliberately **NOT committed** to this PUBLIC repository. Note `database/dbfile.sql` (a similar live export) is already public on `origin/main` — recommend the owner removes it from history and rotates affected credentials.
- The broader writing-block transformation (Zernio-only gateway migration, full frontend redesign, legal overhaul, CI hardening, final database audit) remains outstanding; this session executed the mandatory §20 remediation checklist.

---

# Session 3 — Ultimate Master Prompt (2026-12-30/31) cross-check + delivery

Scope: the two attached master prompts (1288-line writing-block successor and the
266-line "Ultimate" prompt). Method per instructions: **repository reviewed before
any coding** — three parallel read-only audits (media-proxy, §4 findings,
autopilot/inbox/encryption gaps) verified every claim in source; only verified
gaps were implemented, one feature per PR (branch → PR → CI green → merge).

## §4 mandatory audit items — verification results

| # | Finding | Status | Evidence / fix |
|---|---------|--------|----------------|
| 4.1 | PHP 8.3.38+/8.4.29+ floor | **FIXED AND VERIFIED** (PR #23) | Was: no `require.php`, docs said 8.1+/8.2+/8.3+. Now composer require + platform pin (lock refreshed), README/installation/DEPLOYMENT aligned |
| 4.2 | `charset=utf8mb4` on every PDO DSN | **FIXED AND VERIFIED** (PR #23) | Canonical path already enforced it (`config/db.php`); the one exception `database/smoke_http.php` DSN fixed |
| 4.3 | Canonical DB bootstrap conflict | **FIXED AND VERIFIED** (PR #23) | DEPLOYMENT.md rewritten to the canonical path (create DB → db.local.php/env → guarded self-installer); nonexistent `adsbooster_master.sql` ref and fictitious `define()` snippet removed; installation.md `db.local.php` example keys corrected to `dbname/username/password` (old keys silently ignored by `config/db.php`) |
| 4.4a | Broad `chown -R www-data` | **FIXED AND VERIFIED** (PR #23) | `root:www-data` ownership; write access only `assets/uploads` + `cache` |
| 4.4b | Truncated `find` in DEPLOYMENT.md | **NOT FIXED — did not reproduce** | Lines 107–108 are complete (`{} \;` intact) |
| 4.5 | Duplicate Groq row in installation.md | **FIXED AND VERIFIED** (PR #23) | Row replaced with Gemini + NVIDIA rows |
| 4.6 | Leading-space site_settings keys in apikeys.php | **NOT FIXED — did not reproduce** | Repo-wide grep: zero `(api_key\|get_setting)\(' ` matches |
| 4.7 | scratch/ hygiene + doc images | **FIXED AND VERIFIED** (PR #23) | `scratch/` untracked (held inspector scripts + a password-hash dump) + git-ignored; broken `screenshots/*.jpg` refs removed from features.md (no images ever existed in scratch/) |
| 4.8 | Root SECURITY.md | **FIXED AND VERIFIED** (PR #23) | Added: disclosure process, supported versions, credential hygiene |
| 4.9 | oauth-callback.php state/Zernio-only | **PASS — no fix needed** | Initiator shim: routes via gateway connect URLs which issue the HMAC session state; validation at the real callbacks; legacy `code+state` path errors explicitly. No direct platform exchange anywhere |
| 4.10 | media-proxy.php hardening | **FIXED AND VERIFIED** (PR #22) | `is_public_http_url()` was defined but never called here; SVG passed the `image/*` prefix check; 12s/75s timeouts; Range-only size cap; 3xx fell through. All fixed + `MediaProxyHardeningTest`. Flagged follow-up also closed: `api/v1/webhooks.php` now fail-closed SSRF-gates registration, test ping and every delivery; PolicyScanner fail-open guard + redirect follow fixed (PR #37) |

## §5 AI Autopilot

| Item | Status |
|------|--------|
| `ai_autopilot_configs` (7 guardrail fields) | **FIXED AND VERIFIED** (PR #25 schema, PR #27 UI/engine) |
| SCALE/HOLD/REWORK/KILL classifier in daemon | **FIXED AND VERIFIED** (PR #27; pure unit matrix + integration queue/audit tests) |
| Kill rule exact (spend ≥ floor ∧ (CPA > target ∨ conversions = 0); PATCH pause via worker job) | **FIXED AND VERIFIED** |
| Scale capped by step % + max daily budget + wallet | **FIXED AND VERIFIED** |
| Audit trail actor_type='ai_autopilot' | **FIXED AND VERIFIED** (unified `audit_logs`, PR #25/#27) |
| LLM (Groq/Gemini) in the loop | **NOT FIXED — by design**: deterministic rules classifier; the tool-calling agent remains decreases-only (existing money rules preserved) |
| Auto-boost organic / auto-post loop | **FIXED AND VERIFIED (sandbox)** (PR #34 manual boost; PR #35 autopilot boost; PR #39 auto-post): boost contract verified from the OpenAPI spec (goal free-string, ad-account `currency` field); autopilot queues at most one lifetime boost per run for the top-decile recent post, once per post/week, converting USD→NGN only for NGN accounts and skipping (logged) any other currency; auto-post schedules at most one AI variation per user/week modeled on the winning post (credits refunded on any AI failure, nothing scheduled). Sandbox never boosts/posts. Live verification still needs a live key + connected accounts |

## §6 migrations / §8 hardening

| Item | Status |
|------|--------|
| `zernio_config` AES-256-GCM + master key env | **FIXED AND VERIFIED** (PR #25 cipher, PR #28 api_key()/webhook wiring; fail-closed, plaintext migration path retained) |
| `zernio_profiles` mapping table | **FIXED AND VERIFIED** (PR #25/#28; cache-first outside sandbox, write-on-confirm, simulated never cached) |
| `webhook_events` UNIQUE event_id | **ALREADY IMPLEMENTED** as `zernio_webhook_events` (verified, PR #25 audit) |
| `audit_logs` append-only unified | **FIXED AND VERIFIED** (PR #25 table, PR #26 writer; INSERT-only by convention) |
| `async_job_queue.zernio_job_id` + `retry_after` | **FIXED AND VERIFIED** (PR #25 columns, PR #28 failJob mirror + handler stamp) |
| 2FA step-up for cap raises / key rotation / impersonation expiry 15–30 min | **FIXED AND VERIFIED** (PR #26: 20-min action-scoped proofs, 30-min admin freshness + impersonation expiry, step-up page, disable-2FA gating. Key *rotation* itself remains env/file-side per admin key policy — the gate exists for when a rotation endpoint is added) |
| Security headers CSP/nosniff/XFO/Referrer | **ALREADY IMPLEMENTED** (PR #14, verified in session) |

## §7F Unified Inbox & automations

| Item | Status |
|------|--------|
| Gateway inbox reads (conversations/messages/comments) | **FIXED AND VERIFIED** against live V2 docs (PR #29) |
| Webhook ingestion comment.*/mention.*/conversation.started/message.received | **FIXED AND VERIFIED** (PR #29; integration tests incl. dedupe) |
| Keyword comment-to-DM (`POST /v2/comments/{id}/private-replies`) | **FIXED AND VERIFIED** (PR #29 worker job, ownership-checked, subject-deduped) |
| DM send (`POST /v2/messages`) + inbox page + rules UI | **FIXED AND VERIFIED** (PR #30/#32 sandbox-hold + refusal tests) |
| Creators & payouts via Zernio | **PARTIALLY FIXED** (PR #36 create+list; PR #38 moderation): full OpenAPI spec fetched (`zernio.com/openapi-v2.json`, 1029 paths) — campaign create/list/get, participants/submissions/samples moderation queues, lifecycle actions (activate/pause/close, invite links, adjustments) all from exact schemas, worker-only with live ownership re-verification. Remaining: creator-portal hosted pages and treasury payouts (Zernio pays by card from a saved payout card — needs live account setup to verify); escrow bounties remain the on-platform payout rail today |
| Post boost (create-ad-account-boost) | **FIXED AND VERIFIED (manual path)** (PR #34): documented `POST /v2/ad-accounts/{id}/boosts` gateway + worker job + post-history Boost form; autopilot auto-boost stays unwired (per-network goal/currency semantics not live-verifiable here — no autonomous spend) |

## §7A–E, §7G, §8–9 (advertising, destinations, WhatsApp/CTWA, tracking+GTM, GBP, networks, teams, billing, legal, fake-data)

**Already delivered and re-verified this session** (PRs #2–#19, ENGINEERING_REPORT §4–5): Zernio-only V2 gateway + SDK, Meta destinations incl. CTWA + lead forms, server-side tracking with `GTM-NZDVJ9PK` consent-gated loader, GBP locations/reviews/insights, 13-network matrix, team RBAC + audit, fake-proof purge, legal suite (content still needs qualified legal review). No regressions: full suite re-run below.

## Verification executed (session 3)

| Check | Result |
|-------|--------|
| `php -l` every touched file | clean |
| PHPUnit full suite (MySQL 3307, `DB_PORT=3307`) | **368 tests, 1221 assertions — OK** (was 330/1121) |
| `database/smoke_gateways.php` | **36/36** |
| `database/smoke_simulated_guards.php` | **5/5** |
| `database/smoke_http.php` | **20/20** |
| CI (GitHub Actions, PRs #20–#32) | phpunit + security green on every PR |
| Live Zernio mutating flows | **NOT RUN** — no connected accounts/live key in this environment; all new gateway paths sandbox-tested with fail-closed simulated holds (`InboxReplyTest`) |

## Honest limitations (session 3)

- Live Zernio verification of the new inbox sends, autopilot mutations and encrypted-config resolution still needs a live key + connected accounts; sandbox evidence only.
- Full page-by-page frontend overhaul and legal-substance review remain open (incremental design system already landed in earlier sessions).
- `database/dbfile.sql`: **untracked from HEAD** in commit `217231f` (verified: not in `origin/main` tree) — but the file remains in older public history, so purging history still needs a force-push (prohibited by §23) plus rotation of every credential it contained. Owner action, unchanged from session 2. Legal pages re-verified 2026-12-31: all six carry effective-date/version + print/TOC presentation; substance still needs qualified legal review.
- One lost-work incident: an unpushed Autopilot worktree was wiped by an environment restart; the feature was rebuilt and shipped (PR #27). Branches are now pushed at every commit.

---

# Session 4 — Repository-Aligned Master Prompt (2027-01-01, PRs #43–#50)

Method per §7: three parallel read-only audits verified every §5/§6 claim
against source before any edit; one audit claim (agency-portal sync
mutation) did not reproduce on origin/main and was not acted on.

## §5 verified discrepancies — PR #43

| # | Status |
|---|--------|
| 1 Canonical dump | **FIXED** — CLAUDE.md claimed dumps absent; `adsbooster_complete.sql` (80 tables, CI-imported) + root cpanel dump exist. Canonical path documented (empty DB → db.local.php/env → guarded installer + SchemaGuard); live exports stay git-ignored |
| 2 Upload limits | **FIXED** — advertised 50 MB vs sampled 32M/48M php.ini (effective 32 MiB); DEPLOYMENT sample raised to 50M/64M |
| 3 Zernio V2 URL | **FIXED** — architecture diagram → `api.zernio.com/v2/campaigns/{id}` (runtime already V2-only); stale v1 seed base_url in both dumps updated |
| 4 Timezone | **FIXED** — DEPLOYMENT sample UTC → Africa/Lagos; cron comments relabelled (code already pinned Lagos) |
| 5 Stale refs | **FIXED** — 'resume parsing' removed; llms.txt Bundle.social lines → Zernio profiles (SDK pointer/README verified already clean) |
| 6 features.md TOC | **FIXED** — duplicate §5 resolved; headings renumbered 5–22 with TOC/anchors synced |
| 7 SECURITY.md | **PASS already** (private reporting + PHP 8.3.38+/8.4.29+) |
| 8 installsql-now.php | **PASS + placement** — DEPLOYMENT Step 2 now documents deletion after the cPanel installer |
| 9 Permissions | **PASS already** (root:www-data, writable only uploads+cache) |

## §6 improvements — PRs #44–#48

| Area | PR | Outcome |
|---|---|---|
| 2 Async boundary closure | #44 | Last 3 sync handler mutations (edit-post, admin webhook subscriptions, tracking routing) → worker jobs with ownership re-verification + SIMULATED holds; agency-portal claim did not reproduce on main |
| 2 Co-Pilot + cooldowns | #45 | `execution_mode` copilot/autopilot per campaign; KILL/SCALE proposals (audited, notified, queued NOTHING) with once-per-week pending dedupe, dashboard approval queueing the same worker job; one scale per campaign/24h |
| 3 Pre-flight + handoff | #46 | Text-only policy scan at every producer BEFORE queue/debit (fail-open on scanner outage, API maps refusal to 400); boosts validated via documented `/validations`; Organic Winner → `create-ad?post_id=` handoff (own-published only) |
| 5 Account health + truncation | #47 | Dashboard 'Reconnect needed' card for webhook-synced expired/error accounts with per-type reconnect; `dataTruncated` payloads refetched (GET accounts/{id}, posts/{id}) or skipped honestly — partial state never applied |
| 1 Capability matrix | #48 | Single-source `CapabilityMatrix` (Live/Permission-dependent/Coming soon/Unavailable per network × organic/own-ads/managed, from the verified spec + Zernio's own page); rendered on pricing + developer-docs; blanket 'Live' homepage claim trimmed; fabricated 99.99% badge removed; managed-ad-accounts surface (reads + worker onboarding) built from the spec |
| 4 API/SDK alignment | #49 | Canonical `api/v1/openapi.json` (11 paths, honest shapes incl. 202-queued campaigns, 410 UGC shim, signature-authed inbound webhook); developer-docs inventory generated from the spec + drift fixes (400-not-422, NGN balances, `gateway_post_id: null`, honest 503); inbound `Idempotency-Key` (replay/409/fail-open) via `api_idempotency_keys`; webhooks double-auth fixed; SDK `Retry-After` honoured + `Idempotency-Key` passthrough + `.d.ts` synced; CI checks sdk-publish copy + spec JSON |
| 6 SEO/AEO/GEO | #50 | robots.txt RFC 9309 single-group fix (per-bot Allow groups had silently un-blocked AI bots from all Disallows); `/oauth-callback` + `/installsql-now.php` blocked; noindex on app/admin/auth; single JSON-LD graph (USD AggregateOffer duplicate removed); h1 fixes (index 3→1, register dup, about h1); sitemap static lastmod from file mtimes; AEO answer blocks on pricing; llms.txt/llms-full truth (master-key scopes, PUT pause/resume, one-network create, NGN wallet rule, OpenAPI/SDK links) |

## Invariant confirmation (re-verified on final tree)

- Async boundary: zero mutating gateway calls in request handlers (read-only GETs remain, as allowed). Flock single-instance daemon confirmed.
- No-fabrication: SIMULATED holds in every mutating handler; `pull_campaign_metrics` refuses simulated; terminal states never resurrected.
- Money path: `price_ngn_fmt`/`price_fmt`/`credit_units_to_ngn` at wallet boundary; crediting only post-verification (callback/webhook/admin) with `FOR UPDATE` + idempotent status flip.
- Timezone Africa/Lagos (PHP + MySQL session `date('P')`); roles/2FA unchanged; text-only AI (Groq → Gemini → NVIDIA → heuristic) intact; cron cadence unchanged.
- Retired features: UGC/portfolio/Bundle.social/direct-OAuth — no reintroduction anywhere (llms.txt + llms-full now state it too; `api/v1/ugc.php` stays 410).

## Final verification (2027-01-01, on `main` after PR #50)

| Check | Result |
|---|---|
| PHPUnit full suite (MySQL 8.4, DB_PORT=3308) | **447 tests / 1,527 assertions OK** |
| `smoke_gateways` | 36/36 |
| `smoke_simulated_guards` | 5/5 |
| `smoke_http` | 21/21 |
| `php -l` every tracked PHP file | 0 failures |
| `node --check` (both SDK copies + UI js) | pass |
| CI | phpunit + security green on every PR #43–#50 |

## External blockers (unchanged, not code)

- Live Zernio mutating verification (no live key/connected accounts here).
- Companion `adsbooster-js-sdk` repo (npm): re-publish to npm to ship the SDK fixes (served UMD is already updated byte-identically in-repo).
- Owner actions: `dbfile.sql` history purge (force-push) + credential rotation; legal-substance review per `docs/LEGAL_REVIEW_CHECKLIST.md`.
