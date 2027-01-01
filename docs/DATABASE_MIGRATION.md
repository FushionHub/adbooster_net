# Database Audit & Migration Record

Last updated: 2026-12-30 · Hub: [`docs/PROJECT_TRANSFORMATION.md`](PROJECT_TRANSFORMATION.md)

> **Phase 11 (final transform phase).** Companion: [`docs/DB_INVENTORY.md`](DB_INVENTORY.md) (shape, exact counts, production migration checklist). This record adds the consumer analysis and drift diff. This audit is deliberately
> non-destructive: nothing was dropped, truncated or altered in the live
> export. The deliverable is the verified inventory below plus the one
> retirement recommendation (§4), which requires a separate authorized
> migration to execute.

## 1. Method & backup verification

| Item | Value |
|---|---|
| Source export | `livedbsqlfile.sql` (git-ignored, never committed) |
| SHA-256 (first 20) | `773e452f22b7fb07af12…` |
| Size | 35,759,928 bytes |
| Import target | isolated local MySQL 8.4 (`adsbooster`; port is environment-specific — default 3306, this audit used an isolated :3307 instance) |
| Dump tables | 78 |
| Current database tables | 90 (78 dump + 12 guard-created, **0 dropped**) |
| Foreign keys (current DB) | 1 (`async_job_queue.user_id → users.id`) |

The dump imports cleanly (exit 0, no errors) and the application boots
against it: `SchemaGuard::ensure()` runs on boot and only ADDS missing
columns/tables (idempotent, marker-table based). Original file untouched.

## 2. Schema drift — what the transformation added (forward-only)

Guard-created tables (absent from the dump, created on boot):

`_schema_guard_state`, `admin_audit_log`, `agent_runs`, `agent_tool_runs`,
`announcement_reads`, `lead_form_submissions`, `p2p_conversations`,
`p2p_deals`, `p2p_messages`, `team_audit_log`, `tracking_forwarding_rules`,
`zernio_webhook_events`.

Notable column migrations already shipped (all in `config/schema_guard.php`,
idempotent): `scheduled_posts.bundle_post_id → gateway_post_id`
(data-preserving rename), `pricing_plans.price` widened for naira amounts
(USD-era `DECIMAL(10,2)` overflowed), attribution columns on
`server_tracking_events`, `users.agent_policy`, announcement columns on
`product_updates`, plus the Bundle.social removal renames (job types,
legacy connections expired — rows preserved as history, never deleted).

**Dropped tables: none.** Legacy `gateway_provider='bundle_social'` rows
remain as `expired` history per the preservation rule.

## 3. Full inventory (90 tables)

Row counts are `information_schema` estimates from the imported copy;
"code references" counts PHP files naming the table (consumer grep over
264 application files, vendor excluded).

| Table | Rows (approx) | Size MB | Code references | Classification |
|---|---|---|---|---|
| `_schema_guard_state` | 2 | 0.02 | 1 file(s) | Guard-created (transformation) |
| `account_deletions` | 0 | 0.03 | 1 file(s) | Active |
| `achievements` | 0 | 0.03 | 8 file(s) | Active |
| `ad_campaign_variants` | 0 | 0.03 | 3 file(s) | Active |
| `ad_campaigns` | 57 | 0.08 | 38 file(s) | Active |
| `admin_audit_log` | 0 | 0.05 | 4 file(s) | Guard-created (transformation) |
| `agency_client_accounts` | 0 | 0.05 | 5 file(s) | Active |
| `agency_client_approvals` | 0 | 0.05 | 5 file(s) | Active |
| `agency_portals` | 8 | 0.05 | 5 file(s) | Active |
| `agent_runs` | 0 | 0.03 | 3 file(s) | Guard-created (transformation) |
| `agent_tool_runs` | 0 | 0.05 | 5 file(s) | Guard-created (transformation) |
| `ai_creatives` | 147 | 0.30 | 1 file(s) | Active |
| `ai_media_buyer_logs` | 0 | 0.03 | 6 file(s) | Active |
| `ai_media_buyer_rules` | 18 | 0.03 | 7 file(s) | Active |
| `ai_video_creatives` | 26 | 0.19 | 2 file(s) | Legacy (UGC video feature retired 2026-12; table retained as history) |
| `announcement_reads` | 0 | 0.05 | 4 file(s) | Guard-created (transformation) |
| `api_keys` | 4 | 0.05 | 3 file(s) | Active |
| `api_rate_limits` | 16 | 0.05 | 4 file(s) | Active |
| `async_job_queue` | 327 | 0.11 | 15 file(s) | Active |
| `audience_segments` | 27 | 0.03 | 3 file(s) | Active |
| `blog_posts` | 0 | 0.06 | 10 file(s) | Active |
| `calendar_notes` | 1 | 0.03 | 3 file(s) | Active |
| `campaign_metrics_daily` | 0 | 0.02 | 15 file(s) | Active |
| `campaign_recommendations` | 0 | 0.05 | 3 file(s) | Active |
| `campaign_run_logs` | 80 | 0.05 | 3 file(s) | Active |
| `combo_purchases` | 0 | 0.03 | 1 file(s) | Active |
| `competitor_ad_analyses` | 3 | 0.03 | 3 file(s) | Active |
| `connected_accounts` | 0 | 0.05 | 26 file(s) | Active |
| `cookie_consents` | 7117 | 3.14 | 3 file(s) | Active |
| `creator_bounties` | 4 | 0.06 | 9 file(s) | Active |
| `creator_bounty_submissions` | 1 | 0.05 | 6 file(s) | Active |
| `cron_run_logs` | 5 | 0.02 | 7 file(s) | Active |
| `dating_blocks` | 0 | 0.03 | 2 file(s) | Active |
| `dating_pairs` | 0 | 0.05 | 1 file(s) | Active |
| `dating_profiles` | 2 | 0.03 | 3 file(s) | Active |
| `dating_reports` | 0 | 0.03 | 1 file(s) | Active |
| `dynamic_content` | 0 | 0.03 | 3 file(s) | Active |
| `ecommerce_campaign_packs` | 0 | 0.05 | 2 file(s) | Active |
| `ecommerce_products` | 0 | 0.05 | 3 file(s) | Active |
| `ecommerce_stores` | 0 | 0.03 | 3 file(s) | Active |
| `email_logs` | 3538 | 17.94 | 5 file(s) | Active |
| `fraud_flags` | 0 | 0.05 | 3 file(s) | Active |
| `invoices` | 94 | 0.05 | 5 file(s) | Active |
| `jobs` | 1 | 0.06 | 33 file(s) | Active |
| `lead_form_submissions` | 0 | 0.06 | 3 file(s) | Guard-created (transformation) |
| `lead_orders` | 18 | 0.06 | 5 file(s) | Active |
| `marketplace_items` | 1 | 0.06 | 12 file(s) | Active |
| `notifications` | 3131 | 0.59 | 23 file(s) | Active |
| `p2p_conversations` | 8 | 0.03 | 3 file(s) | Guard-created (transformation) |
| `p2p_deals` | 0 | 0.03 | 1 file(s) | Guard-created (transformation) |
| `p2p_messages` | 18 | 0.05 | 4 file(s) | Guard-created (transformation) |
| `payment_webhook_events` | 0 | 0.06 | 3 file(s) | Active |
| `payout_requests` | 3 | 0.05 | 2 file(s) | Active |
| `policy_rules` | 0 | 0.03 | 3 file(s) | Active |
| `policy_scan_logs` | 0 | 0.05 | 2 file(s) | Active |
| `pricing_plans` | 7 | 0.02 | 16 file(s) | Active |
| `product_updates` | 0 | 0.05 | 6 file(s) | Active |
| `referral_rewards` | 36 | 0.05 | 5 file(s) | Active |
| `referrals` | 66 | 0.09 | 16 file(s) | Active |
| `scheduled_posts` | 246 | 0.13 | 27 file(s) | Active |
| `seller_verifications` | 0 | 0.03 | 1 file(s) | Active |
| `server_tracking_events` | 0 | 0.05 | 8 file(s) | Active |
| `server_tracking_pixels` | 0 | 0.05 | 8 file(s) | Active |
| `service_check_log` | 384 | 0.09 | 2 file(s) | Active |
| `service_incidents` | 2 | 0.05 | 2 file(s) | Active |
| `site_reviews` | 0 | 0.05 | 5 file(s) | Active |
| `site_settings` | 33 | 0.03 | 32 file(s) | Active |
| `social_inbox_messages` | 0 | 0.05 | 1 file(s) | Active |
| `social_inbox_rules` | 0 | 0.03 | 1 file(s) | Active |
| `support_tickets` | 15 | 0.05 | 6 file(s) | Active |
| `team_audit_log` | 0 | 0.05 | 4 file(s) | Guard-created (transformation) |
| `team_invitations` | 0 | 0.03 | 3 file(s) | Active |
| `team_members` | 0 | 0.05 | 5 file(s) | Active |
| `third_party_gateways` | 1 | 0.03 | 7 file(s) | Active |
| `ticket_messages` | 22 | 0.05 | 3 file(s) | Active |
| `tickets` | 0 | NULL | 12 file(s) | Active |
| `tracking_forwarding_rules` | 0 | 0.05 | 3 file(s) | Guard-created (transformation) |
| `transactions` | 619 | 0.30 | 31 file(s) | Active |
| `translations` | 0 | 0.03 | 1 file(s) | Active |
| `update_feedback` | 0 | 0.05 | 2 file(s) | Active |
| `update_feedback_attachments` | 0 | 0.03 | 2 file(s) | Active |
| `update_votes` | 0 | 0.05 | 2 file(s) | Active |
| `user_achievements` | 0 | 0.03 | 2 file(s) | Active |
| `user_portfolios` | 0 | 0.05 | 1 file(s) | Active |
| `user_subscriptions` | 0 | 0.03 | 1 file(s) | Active |
| `user_vcards` | 0 | 0.05 | 0 file(s) | **Retirement candidate** (0 rows, zero consumers — see §4) |
| `users` | 2224 | 1.92 | 128 file(s) | Active |
| `visitor_logs` | 70429 | 20.58 | 1 file(s) | Active |
| `webhooks` | 0 | 0.03 | 18 file(s) | Active |
| `zernio_webhook_events` | 0 | 0.05 | 3 file(s) | Guard-created (transformation) |

## 4. Findings

1. **`user_vcards` — the only retirement candidate.** Present in the dump
   (digital business-card profile: username/headline/bio/template/phone…),
   **0 rows**, and **zero references in application PHP/JS code**
   (mentioned only in docs). No customer data depends on
   it. Recommendation: drop it in a future authorized migration AFTER a
   verified backup — not done in this audit (non-destructive mandate).
   Until then it is harmless dead schema.
2. **Everything else has consumers.** 89/90 tables are referenced by
   application code; several zero-row tables (e.g. `account_deletions`,
   `achievements`) are live feature tables awaiting data, not dead schema.
3. **No duplicate-concept drops were executed in this audit.** Known overlaps
   (`marketplace_items` vs `marketplace_listings`, `support_tickets` vs the
   `tickets` view) predate the transformation. Update since: the v6 upgrade
   (`database/upgrade_live_to_v6.sql`) migrated `marketplace_listings` rows
   into `marketplace_items` and dropped the old table — `marketplace_items`
   is the single live concept; `support_tickets`/`tickets` remain view aliases.
4. **FK coverage is thin** (the dump carries almost no declarative
   foreign keys); integrity is enforced in application code (ownership
   scoping + transactions). Adding FKs later needs a dedicated migration
   with orphan cleanup first — out of scope here, recorded honestly.
5. **Guard drift is closed**: a fresh boot against the dump ends with
   every table/column the code expects (proven by the full PHPUnit suite
   and both gateway smokes running against the imported schema; current
   totals in `docs/ENGINEERING_REPORT.md` § canonical state).

## 5. Rollback posture

- The original `livedbsqlfile.sql` is unchanged (checksum above).
- All schema changes are additive/idempotent; rolling back = restoring
  the dump into a fresh database. No destructive step exists to undo.

## 6. How to re-verify

```bash
# Port shown is the isolated instance this audit used; on a default install
# use 3306 with no DB_PORT override (phpunit.xml defaults).
mysql -h127.0.0.1 -P3307 -uroot -e "CREATE DATABASE IF NOT EXISTS adsbooster"
mysql -h127.0.0.1 -P3307 -uroot adsbooster < livedbsqlfile.sql
DB_PORT=3307 DB_NAME=adsbooster php database/migrate_async.php   # idempotent renames
DB_PORT=3307 DB_NAME=adsbooster_test php vendor/bin/phpunit      # full suite vs cloned schema
```
