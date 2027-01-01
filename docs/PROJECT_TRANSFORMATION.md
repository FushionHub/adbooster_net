# AdBooster — Project Transformation Checklist & Technical Audit

Master checklist for the transformation specified in `prompts-md/writing-block.md`,
`prompts-md/writing-block (1).md`, and `prompts-md/writing-block (2).md`.
Updated as each phase completes. Status legend: `[ ]` not started · `[~]` in progress · `[x]` done & verified · `[!]` blocked (reason recorded).

> **Supersession note (2027-01-01):** this file is a dated phase checklist.
> Early sections are point-in-time snapshots (e.g. "V1-ONLY" below describes
> 2026-12-27, since migrated to V2) and must not be read as current state.
> Current truth lives in `README.md`, `CLAUDE.md`, `docs/ZERNIO_INTEGRATION.md`
> and the canonical state block in `docs/ENGINEERING_REPORT.md`.

Last updated: 2026-12-27 (phases); supersession banner 2027-01-01

---

## Phase 1 — Complete project discovery `[x]`

### Architecture (verified)

- Framework-free PHP 8.3 monolith, server-rendered pages, MySQL, vanilla JS/CSS.
- Bootstrap: `config/site_setting_and_config.php` (URL/session/DB/keys/security/CSRF/settings).
- Layouts: `includes/header.php` + `footer.php` (public), `includes/app_header.php` + `app_footer.php` (authenticated), `includes/admin_guard.php` + `admin/sidebar.php` (admin).
- Async boundary: request handlers persist local rows and `AsyncQueue::push()`; `cron/queue_worker.php` is the ONLY synchronous gateway caller.
- ~69k PHP LOC (vendor/uploads excluded). Largest files: `ThirdPartyGateway.php` 2361, `app_header.php` 1842, `AsyncQueue.php` 1525, `p2p-chat.php` 1465, `index.php` 1423, `developer-docs.php` 1182, `site_setting_and_config.php` 1098, `payments.php` 1026, `create-ad.php` 1018.

### Integration state (verified 2026-12-27)

- **Zernio is used V1-ONLY today.** `ThirdPartyGateway::ZERNIO_BASE = 'https://zernio.com/api'`, every call auto-prefixed `v1/`. **Zero `/v2/` endpoints are called** (grep-verified).
- Installed SDK `zernio-dev/zernio-php ^0.1.279` targets **V1** (`Base URL: https://zernio.com/api`, `current version: /v1` in its package description) — exactly the trap writing-block (1).md §3.1 warns about. SDK V2 support verdict: pending research agent (docs claim a v2 namespace exists — verify against installed source).
- **Bundle.social (removed 2026-12):** was 59 files / 98 references across the organic path, comment feed, calendar and ads cross-post. Removal completed in Phase 3 (commit `b134180`) — see `docs/ZERNIO_INTEGRATION.md` for the architecture decision and migration map.
- Gateway simulation mode (placeholder keys → `simulated: true` payloads) is fail-closed and covered by `database/smoke_simulated_guards.php` (5/5) and `database/smoke_gateways.php` (40/40).

### Zernio V2 spec (verified)

- OpenAPI 3.1 spec downloaded: `/tmp/opencode/openapi-v2.json`, **994 paths / 45 tags** (Ads 360 ops, Tracking 88, Metrics 49, Posts 20, Connections 34, Google Business 22, Webhooks 10, …).
- Docs live at `docs.zernio.com` (llms.txt index; every page addable as `.md`). V1 supported until 2027-03-07, no new features.
- V2 conventions to implement: `id` not `_id`, cursor pagination (`pagination.nextCursor`/`hasMore`), single-resource responses, one error envelope (`error.code/message/retryable/requestId`), `Idempotency-Key` on writes, HTTP 202 + job polling, `GET /v2/operations?q=` search.

### Tests & CI (verified)

- PHPUnit 11: **224 tests / 633 assertions green** (Unit 153 no-DB, Integration 71 against `adsbooster_test`).
- `.github/workflows/test.yml`: PHP 8.3 lint-every-file + Unit suite + `node --check` on served JS. Runs on push/PR.
- Smoke scripts: `database/smoke_gateways.php` (40), `database/smoke_simulated_guards.php` (5).

### Content integrity (verified)

- `index.php` testimonials are DB-gated (`site_reviews` approved rows only) — no fabricated quotes.
- Prior remediation removed synthetic account resolver, GET-seeded bounties, fake activity notifications (findings in `find-errors.txt`).

### Legal pages (verified)

- Present: `terms.php`, `privacy.php`, `cookie-policy.php`, `refund-policy.php`, `privacy-center.php`.
- Missing per spec: Terms of Use (separate), Acceptable Use Policy, Company Policy, Open Source Policy, Donation/Contribution Policy, DPA, Advertising & Platform Usage Policy. No table of contents / document design yet.

### Security posture (verified this session)

- Prior remediation (§20 of writing-block (2).md) complete: 17 findings + residuals + gaps verified, 8 new findings (N-025…N-032) fixed, incl. admin 2FA redirect loop, TOTP-secret QR leak, raw-exception disclosure, CSRF on notification endpoint.
- Live DB exports `livedbsqlfile.sql` / `database/dbfile.sql` git-ignored (never commit to public repo); `database/dbfile.sql` is already public in upstream history — **owner action required: purge history + rotate credentials** (documented, not executed — history rewrite needs explicit authorization).

---

## Phase 2 — Environment & engineering tools `[x]`

- [x] `.env.example` with placeholders only (committed).
- [x] Skills already installed and loaded: `frontend-ui-engineering`, `ui-ux-pro-max`, `web-design-guidelines` (+ backend/security/testing skills available). No re-installation performed (per instruction).
- [x] Local test DB pipeline: env-aware `tests/make-test-db.php`, isolated mysqld on :3307.
- [x] Composer deps: phpmailer, zernio-dev/zernio-php, phpunit.
- [ ] Docker Compose for reproducible local dev (deferred — needs decision; see "Decisions").

## Phase 3 — Architecture & security foundation `[~]`

- [x] §20 error remediation (all statuses in `find-errors.txt` / `docs/REMEDIATION_REPORT.md`).
- [x] **Zernio V2 unified service layer** — `makeV2Request()`/`awaitV2Job()`/`simulateV2Response()` on the official SDK (`Zernio\\V2\\ZernioV2Client`), organic contracts verified against the 994-path OpenAPI V2 spec (commit `1fa4ea4`).
- [x] Migrate every V1 call to V2 — **V1-exception list: none** (grep-verified; all runtime traffic is V2). Documented in `docs/ZERNIO_INTEGRATION.md` §3.
- [x] Remove Bundle.social completely (59 files) — organic publishing moved to Zernio V2 `/v2/posts`; customer data preserved (`connected_accounts` legacy rows kept as history + expired, `bundle_post_id` → `gateway_post_id` rename data-preserving) (commit `b134180`).
- [x] Structured logging + health endpoints — status probes (queue worker heartbeat, cron freshness, dead-letter visibility) + failure pile-up alerts (PRs #7; heartbeat written every batch pass).
- [x] Security: CI secret scan (fixed capture-then-test bug) + composer audit green on every PR (PR #12, PHPMailer advisory patched); global HTTP security headers single-sourced in PHP (`adsbooster_security_headers()` — nosniff, SAMEORIGIN + frame-ancestors CSP, Referrer/Permissions policies, X-Permitted-Cross-Domain-Policies, HSTS on HTTPS; SecurityHeadersTest) with the duplicate `.htaccess` block removed. Remaining owner action: purge/rotation of the pre-existing leaked dump in git history (requires authorized history rewrite) — see `docs/SECURITY_AUDIT.md`.

## Phase 4 — Zernio product functionality `[~]`
- [x] Social account connections (V2), publishing, scheduling, editing (scheduled rows + published posts via `POST /v2/posts/{id}/edits`), publishing history (`post-history.php` incl. externally-discovered posts, honestly labelled), media uploads (direct).
- [x] Advertising: campaigns, budgets, status, analytics through V2; Meta destinations (Website / Facebook Page / Instagram profile / WhatsApp / Messenger / Instagram Direct / Call / Instant Lead Forms — `modules/ad_destination.php` contract); full 13-network ad matrix (Snapchat Ads confirmed SUPPORTED by the docs — the prompt's guess was wrong); pre-submission `…/validations` checks; LinkedIn + Meta lead forms with `leads.php` inbox and CSV export.
- [~] Conversions API + server-side tracking — event delivery via `POST /v2/tracking/events` with click-id/`ctwa_clid` attribution, destinations + forwarding rules landed (commit `fb43379`); remaining: dedicated conversion dashboard surface (events currently visible through campaign + tracking surfaces).
- [~] Google Business Profile — connect (OAuth), locations listing, typed posts (update/offer/event), reviews + review replies through the async queue (commit `aaa0b51`); remaining: location-level analytics display.
- [x] WhatsApp CTWA attribution — `ctwa_clid` capture, idempotent event forwarding (sandbox-held, never fabricated).
- [x] Zernio inbound webhooks (commit `0724274`): Standard Webhooks v2 receiver (`api/v1/zernio-webhook.php`, signature + freshness + event-id dedupe), worker application of post/account truth, admin subscription management (`admin/zernio-webhooks.php`) with delivery inspection and honest test events.

## Phase 5 — AI agent system `[~]`
- [x] Provider abstraction: Groq (OpenAI-compatible tool-calling loop) + Gemini (functionDeclarations loop), NVIDIA NIM retained in the text engine; per-run credit charge with honest refund on total provider failure (commit `b436f23` + `modules/ai_agent.php`).
- [x] Tool-calling agent (commit `modules/ai_agent.php` + `modules/agent_tools.php`): 11 tools (accounts, posts, publishing status, create/cancel post, campaigns, analytics, pause/resume, budget decrease, usage) — typed input validation, tenant-scoped queries, structured output, per-call logging to `agent_tool_runs`; chat surface `ai-agent.php` with run history.
- [x] Execution records: `agent_runs` (one row per turn) + `agent_tool_runs` (per tool call, status ok/refused/error, duration) — explainability via DB truth.
- [x] Autonomy boundaries (executor-enforced, not prompt-enforced): NO launch tool exists; budget tool only decreases; pause/resume protective; user `agent_policy` JSON (users.agent_policy) disables posting/pause/budget/resume per user — refusals name the policy key.
- [x] Money: one AI credit per run (atomic debit, refunded when every provider fails), logged per run.
- [ ] Live provider verification (Groq/Gemini keys) — AWAITING LIVE CREDENTIALS; sandboxed/offline tests pass.
- [x] Comments/DM/inbox automation shipped later (Unified Inbox, keyword comment-to-DM, DM replies — PRs #29–#32), superseding the earlier exclusion.

## Phase 6 — Frontend transformation `[~]`
- [x] Design system (shared UI layer `assets/css/adsbooster-ui.css` + `assets/js/adsbooster-ui.js` on every layout; tokens, focus system, scroll-reveal, count-up, tilt, chart draw-in, reduced-motion respected) + honest-content pass (fake-proof purge). Remaining: wholesale per-screen visual overhaul, incremental.
- [ ] Pages: landing, auth, dashboards (user/admin/superadmin), post composer, campaigns, analytics, billing, AI agent UI, settings, developer console, status, legal — all wired to real backend data, real loading/empty/error states.

## Phase 7 — Super Admin & business management `[~]`
- [x] Centralized role/permission enforcement — platform roles super-admin-only with self-lockout (`TeamManager::assertPlatformRoleChange`), workspace role capability map (`TeamManager::roleAllows`), owner-only roster administration, both audit trails (`team_audit_log`, `admin_audit_log`) + `admin/audit-log.php` (commit `c9f9daa`). Per-surface checks landed: TeamManager::memberMay() gates create-ad (manage_ads), post-creator publish/schedule (manage_posts), dashboard campaign toggle (manage_ads) and billing payments (manage_billing) for team-member seats — standalone owners unaffected (TeamCapabilitiesTest).
- [x] Announcements system end-to-end: kinds (announcement, maintenance, feature_release, security_notice, general alongside legacy product updates), audience targeting (all / admins / superadmins / one pricing plan — server-side, fail-closed), visibility windows (starts_at/ends_at), per-user read state with sidebar unread badge, one-time bell-notification fan-out for announcement/maintenance/security kinds, full history in admin (reads + bell-sent shown) — `modules/product_updates.php`, `admin/product-updates.php`, `updates.php` (9 integration tests).

## Phase 8 — Cron, queues & reliability `[~]`
- [x] Terminal-failure classification (`AsyncQueue::isPermanentFailure`), retry semantics honest.
- [x] Job locking/duplicate prevention (subject-key dedupe), dead-letter handling (terminal-failure classification + `--retry-failed`), worker health monitoring (heartbeat), failure alerts (hourly-deduped pile-up notifications) — PR #7 + QueueHeartbeatTest.

## Phase 9 — Legal & analytics `[~]`
- [x] GTM `GTM-NZDVJ9PK` consent-aware loader + banner in all layouts (commit 13cdc12).
- [~] Legal pages: suite created + redesigned with TOC/hierarchy/print/effective dates (commit `0bd09da`); jurisdiction-specific text **requires qualified legal review** before production.
- [x] Cookie inventory + consent records UI — every cookie set by the code is inventoried in `cookie-policy.php` (verified against a setcookie sweep), now including the three local-storage items (`_azvid`, `ab-side`, `ab_quick_guide_seen`); consent history is rendered with timestamps in the Privacy Center, and a footer “Cookie settings” control resets the choice and re-opens the banner (stored rows kept as the audit trail).

## Phase 10 — Testing & documentation `[~]`
- [x] 330-test suite green (1,121 assertions) + gateway smokes 36/36 & 5/5 + HTTP journey smoke 20/20; repo-wide `php -l` clean.
- [~] Frontend/browser tests for critical journeys — `database/smoke_http.php` boots the app on PHP's built-in server against the test DB and drives real HTTP journeys (public render 200s, guest 302s, CSRF login, authed dashboard/team/tracking): 20/20 proven. True browser automation (JS execution) remains open — no browser stack in this environment. API tests for V2 services cover the gateway contract offline (sandbox envelope + refusal paths); live read-plane verified 2026-12-30 (PRs #10/#11).
- [x] Docs: README/install/dev-onboarding updated for the single-gateway architecture; `docs/ZERNIO_INTEGRATION.md`, `docs/SECURITY_AUDIT.md` and `docs/AI_AGENT_ARCHITECTURE.md` (Phase 5) created.

- [x] Full inventory done (`docs/DB_INVENTORY.md`: 90 tables, exact financial/identity counts, 1 FK total — integrity is app-enforced) **and** audit record (`docs/DATABASE_MIGRATION.md`: 78 dump tables → 90 current, 12 guard-created, **0 dropped**, backup checksum + clean isolated import verified, per-table consumer grep 89/90 referenced). One retirement candidate: `user_vcards` (0 rows, zero consumers — drop requires a separate authorized migration). Non-destructive throughout; original `livedbsqlfile.sql` untouched. Remaining owner step before any future live schema change: verified backup + restore test (checklist in DB_INVENTORY).

## Phase 12 — Final production readiness `[~]`
- [x] Full suite 330 tests / 1,121 assertions OK; gateway smokes 36/36 + 5/5; HTTP journey smoke 20/20; repo-wide lint clean (CI enforces on every PR).
- [x] Critical workflows exercised end-to-end (connect journeys, async ads/posts, destinations, lead forms, tracking, GBP, webhooks receiver incl. live signed-delivery e2e, AI agent tools incl. money-rule refusals, announcements incl. fan-out, consent records).
- [x] AuthZ boundaries tested (journey-separated connect states, tenant scoping, platform-role escalation guard, workspace capability gates); background jobs (heartbeat, dead-letter alerts, status probes); DB integrity (Phase 11 audit); security (headers, secret scan, composer audit — CI green).
- [ ] Remaining owner-gated items before production claims: live mutating-flow verification after per-user OAuth connects (no spend without approval), qualified legal review of policy text, authorized git-history purge + credential rotation for the pre-existing leaked dump, `user_vcards` drop migration. See `docs/ENGINEERING_REPORT.md` §9.

---

## Key decisions (documented per §24)

1. **Bundle.social removal is authorized and explicit** — all three prompt files demand Zernio as sole infrastructure (writing-block (1).md rule 7). This superseded the earlier dual-gateway design; `CLAUDE.md` now records the single-gateway architecture. Customer data and connected-account rows were preserved (legacy rows expired, never deleted). Decision record: `docs/ZERNIO_INTEGRATION.md`.
2. **V2-first with documented V1 exceptions** — every V1 call must be migrated or listed with a reason (spec has no V2 equivalent yet).
3. **Comments/DM/inbox automation** — originally excluded by the writing-block spec; later product direction shipped the Unified Inbox, DM replies and comment-to-DM keyword automation (PRs #29–#32). This supersedes the earlier exclusion.
4. **Gemini added as AI provider** alongside existing Groq; no image/video generation reintroduction (project constraint from prior deletion of the UGC engines).
5. **Live SQL exports stay out of git** (public repo); DB audit (Phase 11) runs against a copy.

## Open questions / owner actions

- Purge `database/dbfile.sql` from public git history + rotate credentials it contains (needs owner authorization — history rewrite).
- Real Zernio/Groq/Gemini API keys required for live integration verification (Phase 4/5 "awaiting live credentials" until then).
- Docker Compose: build or not (architecture is Laragon/Apache-compatible; Compose optional).
