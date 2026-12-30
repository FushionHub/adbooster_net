# Database Inventory — Adsbooster

**Generated:** 2026-12-30 · **Source:** `livedbsqlfile.sql` (the production dump snapshot in this repo’s history) restored into an isolated MySQL 8.4.13 instance for verification work. This is a **snapshot inventory, not a production measurement** — row counts move, and the dump predates this session’s guard-created tables only where noted. All counts below were taken by executing queries against that restored database (`adsbooster`), read-only.

## Shape

| Fact | Value |
|---|---|
| Tables | **90** (dump tables + SchemaGuard-guaranteed tables) |
| Foreign keys | **1** (`async_job_queue_ibfk_1` → `users.id`) — integrity elsewhere is application-enforced via `user_id` scoping, not DB constraints |
| Largest tables (exact counts) | `users` 2,214 · `transactions` 619 · `async_job_queue` 327 · `scheduled_posts` 246 · `invoices` 94 · `referrals` 66 · `ad_campaigns` 57 · `pricing_plans` 7 |
| Largest tables (engine estimates) | `visitor_logs` ~70k rows · `cookie_consents` ~7.1k · `email_logs` ~3.5k · `notifications` ~3.1k |
| Empty in this snapshot | `connected_accounts` (0), `campaign_metrics_daily` (0), `third_party_gateways` (1 row: the zernio gateway) |

## Table groups

- **Identity & settings:** `users`, `site_settings`, `api_keys`, `api_rate_limits`, `cookie_consents`, `team_members`, `team_invitations`, `team_audit_log`, `admin_audit_log`, `announcement_reads`, `account_deletions`, `seller_verifications`, `user_subscriptions`, `user_portfolios`, `user_vcards`
- **Advertising:** `ad_campaigns`, `ad_campaign_variants`, `audience_segments`, `campaign_metrics_daily`, `campaign_recommendations`, `campaign_run_logs`, `policy_rules`, `policy_scan_logs`, `combo_purchases`, `ecommerce_*`, `ai_media_buyer_rules`, `ai_media_buyer_logs`, `competitor_ad_analyses`
- **Publishing & queue:** `scheduled_posts`, `async_job_queue`, `cron_run_logs`, `social_inbox_messages`, `social_inbox_rules`, `calendar_notes`
- **Tracking:** `server_tracking_pixels`, `server_tracking_events`, `tracking_forwarding_rules`
- **AI:** `ai_creatives`, `ai_video_creatives` (legacy — the image/video engines were deleted; rows preserved as history), `agent_runs`, `agent_tool_runs`
- **Commerce:** `transactions`, `invoices`, `pricing_plans`, `referrals`, `referral_rewards`, `payout_requests`, `lead_orders`, `payment_webhook_events`
- **Gateway/webhooks:** `third_party_gateways`, `connected_accounts`, `lead_form_submissions`, `webhooks`, `zernio_webhook_events`
- **Content/community:** `blog_posts`, `product_updates`, `update_votes`, `update_feedback`, `update_feedback_attachments`, `site_reviews`, `marketplace_items`, `jobs`, `creator_bounties`, `creator_bounty_submissions`, `agency_*`, `dating_*`, `p2p_*`, `dynamic_content`, `translations`
- **Ops:** `notifications`, `support_tickets`, `ticket_messages`, `email_logs`, `visitor_logs`, `service_check_log`, `service_incidents`, `fraud_flags`, `achievements`, `user_achievements`, `lead_form_submissions`
- **Guard state:** `_schema_guard_state` (fingerprint marker — see below)

## Schema management posture

- **SchemaGuard** (`config/schema_guard.php`) is the migration mechanism: declared columns are added idempotently on boot, declared tables are created (`CREATE TABLE IF NOT EXISTS`), and a fingerprint marker row **stored in the database** (`_schema_guard_state`) records completion per database. A failed run never writes the marker, so the next boot finishes idempotently.
- Guard-guaranteed tables include the tracking tables, `lead_form_submissions`, `team_members`/`team_invitations`, both audit logs, `tracking_forwarding_rules`, `agent_runs`/`agent_tool_runs`, `product_updates` family, `achievements` family and the webhook tables — i.e. a fresh dump restore reaches the full current shape through the guard alone (verified repeatedly this session when the test database was re-provisioned from the dump).
- Naira pricing columns were widened once (`pricing_plans.price` DECIMAL(10,2)→(14,2)) by the guard after an overflow was found live.

## Production migration checklist (for the next schema change)

1. Verified backup (`mysqldump`) taken and restore-tested on a copy **before** applying.
2. Change ships as declared columns/tables in SchemaGuard (idempotent) — never hand-applied DDL only.
3. Apply on a staging copy; run `php vendor/bin/phpunit` + `database/smoke_gateways.php` + `database/smoke_simulated_guards.php` + `database/smoke_http.php`.
4. Row-count verification on financial tables (`transactions`, `invoices`, `pricing_plans`, `users`) before/after.
5. No destructive changes against live data without explicit authorization.
