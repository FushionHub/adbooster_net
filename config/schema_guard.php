<?php declare(strict_types=1);

/**
 * Schema Guard — keeps the live schema in step with the code.
 *
 * Every column the application reads or writes is declared here. On boot the
 * guard checks the live schema once and adds anything that is missing, so a
 * deployment that is one migration behind still works instead of dying with
 * "Unknown column 'x' in 'field list'".
 *
 * The same list is the source of truth for database/backfill_missing_columns.sql.
 */

require_once __DIR__ . '/db.php';

class SchemaGuard
{
    /**
     * table => [column => definition]
     *
     * Definitions must be valid MySQL column definitions (without the
     * ADD COLUMN keywords).
     */
    private const COLUMNS = [
        // Server-side conversion events: ad attribution captured with the
        // event (click ids incl. ctwa_clid, tag visitor id, Google consent
        // signals, WhatsApp/Messenger conversation context) plus the
        // profile-wide delivery status written by the queue worker.
        'server_tracking_events' => [
            'click_ids_json'  => 'LONGTEXT NULL',
            'visitor_id'      => 'VARCHAR(64) NULL',
            'consent_json'    => 'VARCHAR(500) NULL',
            'action_source'   => 'VARCHAR(40) NULL',
            'messaging_json'  => 'LONGTEXT NULL',
            'campaign_json'   => 'VARCHAR(500) NULL',
            'delivery_status' => 'VARCHAR(160) NULL',
        ],
        // Webhook delivery retry counter (SEC-3): auto-disable only after 5
        // consecutive failures, not the first transient timeout.
        'webhooks' => [
            'failed_attempts' => 'INT UNSIGNED NOT NULL DEFAULT 0',
        ],
        // Zernio async jobs (master prompt §6): the provider job id a queued
        // job became (HTTP 202 + job polling) and the explicit next-retry
        // instant. Backoff scheduling itself stays in scheduled_at via
        // AsyncQueue::failJob(); retry_after mirrors it queryably.
        'async_job_queue' => [
            'zernio_job_id' => 'VARCHAR(191) NULL',
            'retry_after'   => 'DATETIME NULL',
        ],
        'ai_autopilot_configs' => [
            'auto_boost_budget_usd' => 'DECIMAL(12,2) NULL',
        ],
        // Per-client agency profile scope (zernio_profiles client_id):
        // agencies provision isolated Zernio profiles per client brand;
        // the user+journey unique key still covers owner-level profiles.
        'zernio_profiles' => [
            'client_id' => 'INT NULL DEFAULT NULL',
        ],
        // Inbox provider identity for rows created by the older
        // migrate_features.php DDL (guard TABLES only fires when absent).
        'social_inbox_messages' => [
            'external_id'         => 'VARCHAR(191) NULL',
            'conversation_id'     => 'VARCHAR(191) NULL',
            'platform_account_id' => 'VARCHAR(191) NULL',
            'raw_json'            => 'LONGTEXT NULL',
        ],
        // Email-based 2FA / password reset codes.
        'users' => [
            'email_2fa_code'       => 'VARCHAR(255) NULL',
            'email_2fa_expires_at' => 'DATETIME NULL',
            '2fa_attempts'         => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            // AI agent autonomy policy (modules/agent_tools.php): JSON with
            // allow_posting / allow_campaign_pause / allow_budget_decrease /
            // allow_resume. NULL = the executor's conservative defaults.
            'agent_policy'         => 'LONGTEXT NULL',
            // "Don't show again" for the onboarding popup (permanent opt-out;
            // the session-scoped "Skip for later" lives in $_SESSION).
            'onboarding_popup_dismissed' => 'TINYINT UNSIGNED NOT NULL DEFAULT 0',
            // AI Agent autonomy policy (ai-agent.php writes it, AgentTools
            // enforces it on every tool call): JSON of allow_* booleans.
            'agent_policy' => 'TEXT NULL',
        ],
        // Campaign Doctor recommendations (the code stores richer fields than
        // the original legacy recommendation_type/message pair).
        'campaign_recommendations' => [
            'user_id'          => 'INT NULL',
            'type'             => 'VARCHAR(50) NULL',
            'severity'         => 'VARCHAR(20) NULL',
            'title'            => 'VARCHAR(190) NULL',
            'description'      => 'TEXT NULL',
            'suggested_action' => 'TEXT NULL',
            'applied_at'       => 'DATETIME NULL',
        ],
        // Bid strategy fields used by the campaign optimiser.
        'ad_campaigns' => [
            'bid_amount'  => 'DECIMAL(10,2) NULL',
            'ad_rotation' => 'VARCHAR(50) NULL',
            // Per-campaign pilot mode: 'autopilot' (daemon acts) or
            // 'copilot' (daemon only proposes; owner approves on dashboard).
            'execution_mode' => "VARCHAR(20) NOT NULL DEFAULT 'autopilot'",
        ],
        // When a bell notification was read.
        'notifications' => [
            'read_at' => 'DATETIME NULL',
        ],
        // Reward credited to the referrer (mirrors reward_credits).
        'referrals' => [
            'referrer_reward' => 'DECIMAL(10,2) NULL',
        ],
        // Boosted listings expire after a window.
        'marketplace_items' => [
            'boost_expires_at' => 'DATETIME NULL',
        ],
        // Settings are grouped in the admin UI.
        'site_settings' => [
            'setting_group' => "VARCHAR(30) NULL DEFAULT 'general'",
        ],
        // Link to the generated PDF invoice.
        'transactions' => [
            'invoice_path' => 'VARCHAR(255) NULL',
        ],
        // Ticket reply attachments.
        'ticket_messages' => [
            'attachment_path' => 'VARCHAR(255) NULL',
        ],
        // Per-post reminder plan for the content calendar: how many email
        // reminders the user wants before publish time, and how many the
        // cron has already sent (duplicate-prevention counter).
        'scheduled_posts' => [
            'reminder_count'  => 'INT NULL DEFAULT 3',
            'reminders_sent'  => 'INT NULL DEFAULT 0',
            // External provider id of the published post. Renamed from the
            // retired `bundle_post_id` (Bundle.social removal) by
            // migrateBundleRemoval(); declared here so a schema that never
            // carried the legacy name still gets the column.
            'gateway_post_id' => 'VARCHAR(191) NULL',
        ],
        // NGN-native pricing for products that must never drift with the
        // admin-tunable USD exchange rate (e.g. the '1,000 Leads — ₦3,500'
        // SKU). NULL = legacy USD-canonical pricing.
        'pricing_plans' => [
            'price_ngn' => 'DECIMAL(12,2) NULL',
            // 'plan' (subscription) | 'lead_pack' (the 1,000 Leads product).
            'product_type' => "VARCHAR(40) NOT NULL DEFAULT 'plan'",
        ],
        // Real conversion value + reach pulled from the ad gateway.
        // NULL = the gateway did not report the metric (unavailable), which
        // is NOT the same as zero — the auto-buyer must never read a
        // missing column as "no revenue".
        'campaign_metrics_daily' => [
            'revenue' => 'DECIMAL(12,2) NULL',
            'reach'   => 'INT NULL',
        ],
        // Platform announcements on the product-updates timeline
        // (modules/product_updates.php): kind distinguishes changelog items
        // from announcements/maintenance/security notices; audience targets
        // all users, admins, superadmins, or one pricing plan; starts_at /
        // ends_at schedule the visibility window; notified_at records when
        // the bell-notification fan-out ran (once per announcement).
        'product_updates' => [
            'kind'             => "VARCHAR(30) NOT NULL DEFAULT 'product_update'",
            'audience'         => "VARCHAR(30) NOT NULL DEFAULT 'all'",
            'audience_plan_id' => 'INT UNSIGNED NULL',
            'starts_at'        => 'DATETIME NULL',
            'ends_at'          => 'DATETIME NULL',
            'notified_at'      => 'DATETIME NULL',
        ],
    ];

    /**
     * Tables the application creates on boot when missing (idempotent).
     * table => CREATE TABLE statement.
     */
    private const TABLES = [
        // Directory/lead-list fulfillment for the '1,000 Leads' product:
        // a purchase creates a pending order; an admin attaches the
        // delivered lead list and flips it to 'delivered'.
        'lead_orders' => "CREATE TABLE IF NOT EXISTS `lead_orders` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `transaction_id` INT NULL,
            `leads_count` INT NOT NULL DEFAULT 1000,
            `price_ngn` DECIMAL(12,2) NOT NULL DEFAULT 3500.00,
            `status` ENUM('pending','processing','delivered','refunded') NOT NULL DEFAULT 'pending',
            `deliverable_path` VARCHAR(255) NULL,
            `notes` VARCHAR(500) NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `delivered_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_lead_orders_transaction` (`transaction_id`),
            KEY `idx_lead_orders_user` (`user_id`),
            KEY `idx_lead_orders_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Server-side conversion tracking (createPixel / trackEvent). Kept
        // identical to database/migrate_features.php so a fresh install and
        // the test database both have the ingestion tables; the attribution
        // columns (click ids, consent, delivery status) are added by COLUMNS.
        'server_tracking_pixels' => "CREATE TABLE IF NOT EXISTS `server_tracking_pixels` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `pixel_token` VARCHAR(100) NOT NULL,
            `name` VARCHAR(255) NOT NULL,
            `meta_pixel_id` VARCHAR(100) NULL,
            `meta_test_event_code` VARCHAR(100) NULL,
            `tiktok_pixel_id` VARCHAR(100) NULL,
            `tiktok_test_event_code` VARCHAR(100) NULL,
            `domain_verified` VARCHAR(255) NULL,
            `is_active` TINYINT(1) NULL DEFAULT 1,
            `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_pixel_token` (`pixel_token`),
            KEY `idx_tracking_pixels_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'server_tracking_events' => "CREATE TABLE IF NOT EXISTS `server_tracking_events` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `pixel_id` INT NOT NULL,
            `user_id` INT NOT NULL,
            `event_name` VARCHAR(100) NOT NULL,
            `event_id` VARCHAR(255) NULL,
            `event_source_url` VARCHAR(500) NULL,
            `user_data_hashed` JSON NULL,
            `custom_data` JSON NULL,
            `meta_capi_status` VARCHAR(50) NULL DEFAULT 'sent',
            `tiktok_events_status` VARCHAR(50) NULL DEFAULT 'sent',
            `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_tracking_events_pixel` (`pixel_id`),
            KEY `idx_tracking_events_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Zernio INBOUND webhook events (api/v1/zernio-webhook.php). Every
        // delivery is stored with its event id in a UNIQUE index BEFORE any
        // processing, so Zernio's at-least-once delivery (retries and
        // redeliveries) can never double-apply a state change. Processing
        // itself happens on the queue worker, not in the request loop.
        'zernio_webhook_events' => "CREATE TABLE IF NOT EXISTS `zernio_webhook_events` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `event_id` VARCHAR(191) NOT NULL,
            `type` VARCHAR(100) NOT NULL,
            `payload` LONGTEXT NULL,
            `status` ENUM('received','processed','skipped','failed') NOT NULL DEFAULT 'received',
            `processing_note` VARCHAR(255) NULL,
            `received_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `processed_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_zwh_event_id` (`event_id`),
            KEY `idx_zwh_type_status` (`type`, `status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Encrypted gateway configuration (master prompt §6/§8): secrets at
        // rest as AES-256-GCM ciphertext (modules/config_cipher.php), keyed
        // by a master key that lives outside the database/web root. Values
        // are stored base64-encoded; plaintext is never written here.
        'zernio_config' => "CREATE TABLE IF NOT EXISTS `zernio_config` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `key_name` VARCHAR(100) NOT NULL,
            `ciphertext` LONGTEXT NULL,
            `nonce` VARCHAR(64) NULL,
            `tag` VARCHAR(64) NULL,
            `key_version` INT UNSIGNED NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_zernio_config_key` (`key_name`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Per-user Zernio profile cache (master prompt §6): the mapping
        // user -> profile id per journey. Zernio stays the source of truth
        // (ensureZernioProfileId resolves live on a cache miss); rows are
        // written only from confirmed, non-simulated gateway answers.
        'zernio_profiles' => "CREATE TABLE IF NOT EXISTS `zernio_profiles` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `journey` ENUM('organic','ads') NOT NULL,
            `profile_id` VARCHAR(191) NOT NULL,
            `client_id` INT NULL DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_zernio_profiles_user_journey` (`user_id`, `journey`),
            KEY `idx_zernio_profiles_client` (`user_id`, `client_id`, `journey`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Unified append-only audit trail (master prompt §6): user, admin,
        // ai_autopilot and system actors in one table. Application code
        // only INSERTs here (team_audit_log / admin_audit_log remain as
        // historical records and are not backfilled).
        'audit_logs' => "CREATE TABLE IF NOT EXISTS `audit_logs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `actor_type` ENUM('user','admin','ai_autopilot','system') NOT NULL DEFAULT 'system',
            `actor_id` INT NULL,
            `user_id` INT NULL,
            `action` VARCHAR(100) NOT NULL,
            `entity_type` VARCHAR(60) NULL,
            `entity_id` VARCHAR(191) NULL,
            `ip_address` VARCHAR(45) NULL,
            `user_agent` VARCHAR(255) NULL,
            `diff_json` LONGTEXT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_audit_actor_time` (`actor_type`, `created_at`),
            KEY `idx_audit_user_time` (`user_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // AI autopilot per-workspace guardrails (master prompt §5): budget
        // caps and kill/scale thresholds in USD (gateway-canonical), read
        // by the deterministic classifier in the media-buyer daemon.
        'ai_autopilot_configs' => "CREATE TABLE IF NOT EXISTS `ai_autopilot_configs` (
            `user_id` INT NOT NULL,
            `is_enabled` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `max_daily_budget_usd` DECIMAL(12,2) NULL,
            `target_cpa_usd` DECIMAL(12,2) NULL,
            `target_roas` DECIMAL(8,2) NULL,
            `min_spend_before_kill_usd` DECIMAL(12,2) NULL,
            `max_scale_step_pct` DECIMAL(5,2) NOT NULL DEFAULT 25.00,
            `auto_boost_organic` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `auto_boost_budget_usd` DECIMAL(12,2) NULL,
            `auto_post_enabled` TINYINT UNSIGNED NOT NULL DEFAULT 0,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // A/B Test Studio variants (modules/ab_test.php, ab-test.php):
        // exists only in the SQL dumps — guaranteed here so the hourly
        // winner pass and Studio work on SchemaGuard-only installs too.
        'ad_campaign_variants' => "CREATE TABLE IF NOT EXISTS `ad_campaign_variants` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            `campaign_id` int NOT NULL,
            `variant_name` varchar(120) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'Variant 1',
            `description` text COLLATE utf8mb4_general_ci,
            `media_url` varchar(500) COLLATE utf8mb4_general_ci DEFAULT NULL,
            `budget_share` decimal(5,2) NOT NULL DEFAULT '0.00',
            `status` varchar(20) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'active',
            `created_at` datetime DEFAULT NULL,
            `variant_label` varchar(120) COLLATE utf8mb4_general_ci DEFAULT NULL,
            `headline` varchar(255) COLLATE utf8mb4_general_ci DEFAULT NULL,
            `traffic_split_pct` decimal(5,2) NOT NULL DEFAULT '0.00',
            `is_winner` tinyint(1) NOT NULL DEFAULT '0',
            PRIMARY KEY (`id`),
            KEY `idx_ad_campaign_variants_campaign` (`campaign_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_general_ci",

        // Inbound API idempotency (api/v1/bootstrap.php): first response
        // per (key_id, Idempotency-Key) stored for byte-identical replay.
        // Developer API keys (api/v1/bootstrap.php authenticates against
        // this table; it existed only in the SQL dumps, so a SchemaGuard-
        // only install had no api_keys table at all — CI caught this).
        'api_keys' => "CREATE TABLE IF NOT EXISTS `api_keys` (
            `id` bigint unsigned NOT NULL AUTO_INCREMENT,
            `user_id` int NOT NULL,
            `key_hash` char(64) COLLATE utf8mb4_general_ci NOT NULL,
            `key_prefix` varchar(20) COLLATE utf8mb4_general_ci DEFAULT NULL,
            `scopes` text COLLATE utf8mb4_general_ci,
            `status` varchar(20) COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'active',
            `last_used_at` datetime DEFAULT NULL,
            `created_at` datetime DEFAULT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_api_keys_hash` (`key_hash`),
            KEY `idx_api_keys_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'api_idempotency_keys' => "CREATE TABLE IF NOT EXISTS `api_idempotency_keys` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `key_id` INT NOT NULL,
            `idem_key` VARCHAR(191) NOT NULL,
            `response_code` INT NULL,
            `response_body` LONGTEXT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_api_idem` (`key_id`, `idem_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Unified inbox storage (master prompt §7F): comment/DM/mention
        // events ingested from Zernio webhooks by the queue worker.
        // Schema extends the orphaned migrate_features.php shape with the
        // provider identity columns the worker needs for dedupe
        // (external_id unique via INDEXES) and reply routing.
        'social_inbox_messages' => "CREATE TABLE IF NOT EXISTS `social_inbox_messages` (
            `id` int NOT NULL AUTO_INCREMENT,
            `user_id` int NOT NULL,
            `platform` enum('instagram','facebook','tiktok','whatsapp','p2p') NOT NULL,
            `sender_id` varchar(255) NOT NULL,
            `sender_name` varchar(255) NOT NULL,
            `sender_avatar` varchar(500) DEFAULT NULL,
            `message_type` enum('comment','dm','whatsapp_chat') NOT NULL,
            `post_context_id` varchar(255) DEFAULT NULL,
            `message_text` text NOT NULL,
            `ai_auto_replied` tinyint(1) DEFAULT '0',
            `auto_reply_text` text,
            `status` enum('unread','read','replied','closed') DEFAULT 'unread',
            `sentiment` enum('positive','neutral','negative','high_intent_buy') DEFAULT 'neutral',
            `external_id` varchar(191) NULL,
            `conversation_id` varchar(191) NULL,
            `platform_account_id` varchar(191) NULL,
            `raw_json` longtext NULL,
            `received_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
            `replied_at` timestamp NULL DEFAULT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_inbox_user` (`user_id`),
            KEY `idx_inbox_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Keyword automation rules (§7F): on an inbound comment matching
        // trigger_keywords for an active platform, the worker enqueues a
        // comment-to-DM private reply (POST /v2/comments/{id}/private-replies).
        'social_inbox_rules' => "CREATE TABLE IF NOT EXISTS `social_inbox_rules` (
            `id` int NOT NULL AUTO_INCREMENT,
            `user_id` int NOT NULL,
            `trigger_keywords` varchar(500) DEFAULT 'price, how to buy, link, cost, where to get, info',
            `platforms` varchar(255) DEFAULT 'instagram,facebook,tiktok,whatsapp',
            `auto_dm_enabled` tinyint(1) DEFAULT '1',
            `promo_discount_code` varchar(100) DEFAULT 'FLASH15',
            `product_link` varchar(500) DEFAULT NULL,
            `reply_template` text,
            `is_active` tinyint(1) DEFAULT '1',
            `created_at` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_inbox_rules_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // AI agent execution records (modules/ai_agent.php +
        // modules/agent_tools.php). agent_runs = one conversation turn; every
        // tool call inside it is logged separately in agent_tool_runs with
        // its structured input/output and refusal state (spec: execution
        // history, tool logs, explainability).
        'agent_runs' => "CREATE TABLE IF NOT EXISTS `agent_runs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `message` TEXT NULL,
            `final_answer` LONGTEXT NULL,
            `provider` VARCHAR(20) NULL,
            `model` VARCHAR(80) NULL,
            `tool_calls` INT NOT NULL DEFAULT 0,
            `status` ENUM('completed','failed','refused') NOT NULL DEFAULT 'completed',
            `error` VARCHAR(255) NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_agent_runs_user` (`user_id`, `created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",
        'agent_tool_runs' => "CREATE TABLE IF NOT EXISTS `agent_tool_runs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `run_id` VARCHAR(64) NULL,
            `tool` VARCHAR(64) NOT NULL,
            `input_json` LONGTEXT NULL,
            `output_json` LONGTEXT NULL,
            `status` ENUM('ok','refused','error') NOT NULL DEFAULT 'ok',
            `error` VARCHAR(255) NULL,
            `duration_ms` INT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_agent_tool_runs_user` (`user_id`, `created_at`),
            KEY `idx_agent_tool_runs_run` (`run_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Workspace team audit trail (modules/team.php TeamManager): every
        // invite, role change, suspension, removal and acceptance is
        // recorded with the acting user so access history is auditable.
        'team_audit_log' => "CREATE TABLE IF NOT EXISTS `team_audit_log` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `owner_id` INT NOT NULL,
            `actor_id` INT NULL,
            `action` VARCHAR(40) NOT NULL,
            `target_member_id` BIGINT UNSIGNED NULL,
            `target_email` VARCHAR(191) NULL,
            `details` VARCHAR(500) NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_team_audit_owner` (`owner_id`),
            KEY `idx_team_audit_actor` (`actor_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Platform admin audit trail (admin/users.php sensitive actions +
        // admin/audit-log.php viewer): user suspensions, deletions, credit
        // top-ups and platform-role changes with the acting admin and IP.
        'admin_audit_log' => "CREATE TABLE IF NOT EXISTS `admin_audit_log` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `actor_id` INT NULL,
            `action` VARCHAR(40) NOT NULL,
            `target_user_id` INT NULL,
            `details` VARCHAR(500) NULL,
            `ip` VARCHAR(45) NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_admin_audit_actor` (`actor_id`),
            KEY `idx_admin_audit_target` (`target_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Workspace team roster (modules/team.php TeamManager +
        // team-manage.php). The invite token is consumed by register.php /
        // login.php; role ∈ viewer|editor|admin, status ∈
        // pending|active|suspended. These tables were previously created
        // only by hand on some deployments — the guard now guarantees them.
        'team_members' => "CREATE TABLE IF NOT EXISTS `team_members` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `parent_user_id` INT NOT NULL,
            `user_id` INT NULL,
            `email` VARCHAR(191) NOT NULL,
            `role` VARCHAR(40) NOT NULL DEFAULT 'viewer',
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `invite_token` VARCHAR(64) NULL,
            `invited_at` DATETIME NULL,
            `created_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            KEY `idx_team_members_parent` (`parent_user_id`),
            KEY `idx_team_members_user` (`user_id`),
            KEY `idx_team_members_token` (`invite_token`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Legacy invitation table still consumed by register.php/login.php
        // (?invite= tokens issued outside the workspace roster).
        'team_invitations' => "CREATE TABLE IF NOT EXISTS `team_invitations` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `owner_id` INT NOT NULL,
            `email` VARCHAR(191) NOT NULL,
            `invite_token` VARCHAR(64) NOT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
            `expires_at` DATETIME NULL,
            `created_at` DATETIME NULL,
            `accepted_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_team_invite_token` (`invite_token`),
            KEY `idx_team_invitations_owner` (`owner_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Talent marketplace jobs (jobs.php / create-job.php) and the
        // visitor tracker log (written on every public page). Neither was
        // guaranteed by the guard: on a database restored without them the
        // jobs page fatalled with an uncaught PDOException (HTTP 500,
        // found by HTTP crawl 2026-12-31) and the tracker logged errors.
        // Shapes mirror database/adsbooster_complete.sql.
        'jobs' => "CREATE TABLE IF NOT EXISTS `jobs` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `title` VARCHAR(255) NOT NULL,
            `slug` VARCHAR(255) NOT NULL,
            `category` VARCHAR(100) NULL DEFAULT 'general',
            `job_type` VARCHAR(50) NULL DEFAULT 'full_time',
            `location_type` VARCHAR(50) NULL DEFAULT 'remote',
            `location` VARCHAR(255) NULL,
            `salary_min` DECIMAL(10,2) NULL,
            `salary_max` DECIMAL(10,2) NULL,
            `salary_currency` VARCHAR(10) NULL DEFAULT 'USD',
            `salary_period` VARCHAR(20) NULL DEFAULT 'month',
            `description` LONGTEXT NULL,
            `requirements` TEXT NULL,
            `skills_required` VARCHAR(500) NULL,
            `status` VARCHAR(20) NULL DEFAULT 'open',
            `featured` TINYINT(1) NULL DEFAULT 0,
            `views_count` INT NULL DEFAULT 0,
            `applications_count` INT NULL DEFAULT 0,
            `created_at` TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_jobs_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'visitor_logs' => "CREATE TABLE IF NOT EXISTS `visitor_logs` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NULL,
            `ip` VARCHAR(45) NULL,
            `user_agent` VARCHAR(500) NULL,
            `browser` VARCHAR(60) NULL,
            `os` VARCHAR(60) NULL,
            `device_type` VARCHAR(20) NULL,
            `request_uri` VARCHAR(500) NULL,
            `country` VARCHAR(60) NULL,
            `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_visitor_logs_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Meta instant-form submissions pulled from Zernio
        // (GET /v2/lead-forms/{formId}/leads by cron/queue_worker). One row
        // per gateway lead, deduplicated on gateway_lead_id. PII lives in
        // fields_json (the form's own question → answer map).
        'lead_form_submissions' => "CREATE TABLE IF NOT EXISTS `lead_form_submissions` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `campaign_id` INT NOT NULL,
            `lead_form_id` VARCHAR(64) NOT NULL,
            `gateway_lead_id` VARCHAR(64) NULL,
            `fields_json` LONGTEXT NOT NULL,
            `status` ENUM('new','contacted','qualified','converted','spam') NOT NULL DEFAULT 'new',
            `captured_at` DATETIME NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_lead_form_gateway_lead` (`gateway_lead_id`),
            KEY `idx_lead_sub_user_campaign` (`user_id`, `campaign_id`),
            KEY `idx_lead_sub_form` (`lead_form_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Website-event routing turned on through POST /v2/tracking/
        // forwarding-rules (profile → ad account → destination). One row per
        // confirmed gateway rule; a simulated sandbox answer is NEVER
        // persisted here, so "active" always means a real confirmed rule.
        'tracking_forwarding_rules' => "CREATE TABLE IF NOT EXISTS `tracking_forwarding_rules` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `profile_id` VARCHAR(64) NOT NULL,
            `zernio_login_id` VARCHAR(64) NOT NULL,
            `ad_account_id` VARCHAR(64) NULL,
            `platform` VARCHAR(40) NULL,
            `destination_id` VARCHAR(64) NOT NULL,
            `rule_id` VARCHAR(64) NULL,
            `status` ENUM('active','removed','error') NOT NULL DEFAULT 'active',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uq_track_rule_user_login` (`user_id`, `zernio_login_id`, `destination_id`),
            KEY `idx_track_rule_user` (`user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Payment webhook delivery log (payment-webhook.php writes every
        // verified/unverified attempt here). Column shape mirrors the master
        // dump exactly — this guard covers deployments that predate it.
        'payment_webhook_events' => "CREATE TABLE IF NOT EXISTS `payment_webhook_events` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `gateway` VARCHAR(40) NOT NULL,
            `event_type` VARCHAR(80) NULL,
            `gateway_reference` VARCHAR(190) NULL,
            `transaction_id` INT NULL,
            `payload` LONGTEXT NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'received',
            `message` VARCHAR(500) NULL,
            `received_at` DATETIME NULL,
            `processed_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            KEY `idx_webhook_gateway_ref` (`gateway`, `gateway_reference`),
            KEY `idx_webhook_status` (`status`),
            KEY `idx_webhook_received` (`received_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'product_updates' => "CREATE TABLE IF NOT EXISTS `product_updates` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `version` varchar(40) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `title` varchar(191) COLLATE utf8mb4_general_ci NOT NULL,
  `body_html` mediumtext COLLATE utf8mb4_general_ci,
  `status` enum('planned','in_progress','shipped','declined') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'planned',
  `progress_pct` tinyint unsigned NOT NULL DEFAULT 0,
  `is_pinned` tinyint(1) NOT NULL DEFAULT 0,
  `published_at` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pu_status` (`status`),
  KEY `idx_pu_published` (`published_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'update_votes' => "CREATE TABLE IF NOT EXISTS `update_votes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `update_id` int unsigned NOT NULL,
  `user_id` int NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_update_vote` (`update_id`,`user_id`),
  KEY `idx_uv_update` (`update_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Per-user announcement read state (modules/product_updates.php).
        // One row per (announcement, user) — the unread badge counts rows
        // that should exist but don't yet.
        'announcement_reads' => "CREATE TABLE IF NOT EXISTS `announcement_reads` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `update_id` int unsigned NOT NULL,
  `user_id` int NOT NULL,
  `read_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_announcement_read` (`update_id`,`user_id`),
  KEY `idx_ann_reads_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'update_feedback' => "CREATE TABLE IF NOT EXISTS `update_feedback` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `kind` enum('request','bug') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'request',
  `title` varchar(191) COLLATE utf8mb4_general_ci NOT NULL,
  `body` text COLLATE utf8mb4_general_ci,
  `status` enum('open','planned','in_progress','shipped','declined') COLLATE utf8mb4_general_ci NOT NULL DEFAULT 'open',
  `admin_reply` text COLLATE utf8mb4_general_ci,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_uf_user` (`user_id`),
  KEY `idx_uf_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'update_feedback_attachments' => "CREATE TABLE IF NOT EXISTS `update_feedback_attachments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `feedback_id` bigint unsigned NOT NULL,
  `file_path` varchar(255) COLLATE utf8mb4_general_ci NOT NULL,
  `file_kind` enum('image','video') COLLATE utf8mb4_general_ci NOT NULL,
  `mime` varchar(80) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `size_bytes` int unsigned NOT NULL DEFAULT 0,
  `original_name` varchar(191) COLLATE utf8mb4_general_ci DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ufa_feedback` (`feedback_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        // Achievements engine (achievement_service.php queries these on
        // register/billing flows — fresh installs previously missed them).
        'achievements' => "CREATE TABLE IF NOT EXISTS `achievements` (
            `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(120) NOT NULL,
            `slug` VARCHAR(120) NOT NULL,
            `description` VARCHAR(255) NULL,
            `icon` VARCHAR(64) NULL,
            `points` INT NOT NULL DEFAULT 0,
            `created_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_achievements_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

        'user_achievements' => "CREATE TABLE IF NOT EXISTS `user_achievements` (
            `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            `user_id` INT NOT NULL,
            `achievement_id` INT UNSIGNED NOT NULL,
            `earned_at` DATETIME NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_user_achievements` (`user_id`, `achievement_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci",

    ];

    /**
     * Indexes the application depends on (created on boot when missing).
     * table => [index name => index definition]
     */
    private const INDEXES = [
        // One fulfilment order per paid transaction: a retried payment
        // callback can never open a second order for the same purchase.
        'lead_orders' => [
            'uq_lead_orders_transaction' => 'UNIQUE KEY `uq_lead_orders_transaction` (`transaction_id`)',
        ],
        // One stored inbox row per provider event object: webhook redelivery
        // (at-least-once) can never double-store or double-DM a comment.
        'social_inbox_messages' => [
            'uq_inbox_external_id' => 'UNIQUE KEY `uq_inbox_external_id` (`external_id`)',
        ],
        // Per-client agency profile lookups (user + client + journey).
        'zernio_profiles' => [
            'idx_zernio_profiles_client' => 'KEY `idx_zernio_profiles_client` (`user_id`, `client_id`, `journey`)',
        ],
        // Idempotent conversion ingestion: one event row per
        // (pixel, client-supplied event_id). Server-generated ids are
        // already unique, so this only dedupes honest client retries.
        'server_tracking_events' => [
            'uq_tracking_pixel_event' => 'UNIQUE KEY `uq_tracking_pixel_event` (`pixel_id`, `event_id`)',
        ],
    ];

    /**
     * Data migrations that backfill a newly added column from an existing one.
     * [table => [new column => SQL expression]]
     */
    private const BACKFILL = [
        'referrals' => [
            'referrer_reward' => 'reward_credits',
        ],
    ];

    /**
     * Bumped whenever a hand-written data migration below changes, so the
     * on-disk probe cache is invalidated and the migration runs again.
     */
    private const MIGRATIONS_VERSION = 4;

    private static bool $done = false;

    private static function fingerprint(): string
    {
        // TABLES is part of the fingerprint: a table added to the map must
        // be created even on a deployment whose cache is warm.
        // INDEXES is part of the fingerprint too: an index added to the map
        // must be created on boot even when a warm marker otherwise hides it.
        return sha1(serialize([self::COLUMNS, self::TABLES, self::BACKFILL, self::INDEXES, self::MIGRATIONS_VERSION]));
    }

    /**
     * Ensure every declared column exists. Runs the live probe once per
     * database instance; subsequent boots short-circuit on a marker row
     * stored IN the database itself.
     *
     * The old fast path cached the verdict on the filesystem — a database
     * restored, re-cloned or re-provisioned underneath the same fingerprint
     * then silently skipped its migrations (a fresh test clone missed every
     * guard table while cache/schema_guard.json still said "applied"). The
     * marker lives with the schema it describes, so the truth and the cache
     * can never diverge.
     *
     * @return array{added:string[], skipped:bool, error:?string}
     */
    public static function ensure(): array
    {
        if (self::$done) {
            return ['added' => [], 'skipped' => true, 'error' => null];
        }
        self::$done = true;

        $fp = self::fingerprint();

        $added = [];
        try {
            $pdo = db()->getConnection();

            // Authoritative fast path: the marker table records the last
            // fingerprint this database actually completed. A fresh or
            // restored database has no marker row and always re-probes.
            try {
                $pdo->exec(
                    "CREATE TABLE IF NOT EXISTS `_schema_guard_state` (
                        `fingerprint` CHAR(40) NOT NULL,
                        `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                        PRIMARY KEY (`fingerprint`)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci"
                );
                $row = $pdo->query('SELECT fingerprint FROM `_schema_guard_state` WHERE fingerprint = ' . $pdo->quote($fp) . ' LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
                if (is_array($row) && ($row['fingerprint'] ?? '') === $fp) {
                    return ['added' => [], 'skipped' => true, 'error' => null];
                }
            } catch (\Throwable $markerError) {
                // A database where the marker cannot be created (locked-down
                // user, non-MySQL driver) simply re-probes on every boot.
            }

            // Tables FIRST: CREATE TABLE IF NOT EXISTS is idempotent, and a
            // table created in this same pass must then receive its declared
            // columns below (the column loop would otherwise skip it and the
            // marker would hide the gap until the fingerprint changed).
            foreach (self::TABLES as $table => $createSql) {
                if (self::tableExists($pdo, $table)) {
                    continue;
                }
                $pdo->exec($createSql);
                $added[] = $table;
                error_log("SchemaGuard: created table {$table}");
            }

            foreach (self::COLUMNS as $table => $columns) {
                if (!self::tableExists($pdo, $table)) {
                    continue; // the table itself is created by the SQL backfill
                }
                foreach ($columns as $column => $definition) {
                    if (self::columnExists($pdo, $table, $column)) {
                        continue;
                    }
                    $sql = "ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}";
                    $pdo->exec($sql);
                    $added[] = "{$table}.{$column}";
                    error_log("SchemaGuard: added column {$table}.{$column}");
                }
            }

            // Widen the legacy per-platform status columns on
            // server_tracking_events: gateway-derived statuses ("gateway_
            // dispatched (202) [stored, no routing yet]", "error (HTTP 500):
            // …") exceed the original VARCHAR(50) and silently truncated
            // writes. One-time MODIFY, re-run is a no-op.
            if (self::tableExists($pdo, 'server_tracking_events')) {
                foreach (['meta_capi_status', 'tiktok_events_status'] as $statusCol) {
                    $typeRow = $pdo->query(
                        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                          WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'server_tracking_events'
                            AND COLUMN_NAME = " . $pdo->quote($statusCol)
                    )->fetch(\PDO::FETCH_ASSOC);
                    $colType = is_array($typeRow) ? (string)($typeRow['COLUMN_TYPE'] ?? '') : '';
                    if (preg_match('/^varchar\((\d+)\)$/i', $colType, $mm) && (int)$mm[1] < 160) {
                        $pdo->exec("ALTER TABLE `server_tracking_events` MODIFY `{$statusCol}` VARCHAR(160) NULL");
                        error_log("SchemaGuard: widened server_tracking_events.{$statusCol} to VARCHAR(160)");
                    }
                }
            }

            // Backfills (only after the columns exist).
            foreach (self::BACKFILL as $table => $columns) {
                foreach ($columns as $column => $expression) {
                    if (!self::columnExists($pdo, $table, $column)) {
                        continue;
                    }
                    $pdo->exec(
                        "UPDATE `{$table}` SET `{$column}` = `{$expression}`
                         WHERE `{$column}` IS NULL AND `{$expression}` IS NOT NULL"
                    );
                }
            }

            // Indexes (created after the tables/columns exist).
            self::ensureIndexes($pdo);

            // Hand-written data migrations (NGN pricing, product catalogue,
            // Bundle.social → Zernio removal renames).
            self::migratePricingPlans($pdo);
            self::migrateBundleRemoval($pdo);

            // Success: record the fingerprint IN this database. A run that
            // failed midway never writes the marker, so the next boot
            // idempotently finishes the job.
            $pdo->exec("REPLACE INTO `_schema_guard_state` (fingerprint) VALUES (" . $pdo->quote($fp) . ")");
        } catch (\Throwable $e) {
            error_log('SchemaGuard: ' . $e->getMessage());
            return ['added' => $added, 'skipped' => false, 'error' => $e->getMessage()];
        }

        return ['added' => $added, 'skipped' => false, 'error' => null];
    }

    /**
     * Bundle.social removal migration (provider retired in favour of
     * Zernio). Runs from ensure() — once per deployment, invalidated by
     * MIGRATIONS_VERSION — and is fully idempotent:
     *
     *  1. `scheduled_posts.bundle_post_id` → `gateway_post_id`, carrying the
     *     stored external ids across (customer data is never dropped);
     *  2. queued job types renamed (bundle_publish_post → organic_publish_post,
     *     bundle_cancel_post → organic_cancel_post, bundle_promote_ad →
     *     organic_promote_ad) and the retired comment jobs purged — they have
     *     no handler anymore and would only burn retries;
     *  3. legacy Bundle.social connections are marked `expired` (the provider
     *     is gone, so they can never be refreshed — the row is preserved as
     *     history and the user simply reconnects through Zernio);
     *  4. the retired `third_party_gateways` provider row is removed.
     */
    private static function migrateBundleRemoval(\PDO $pdo): void
    {
        // 1. scheduled_posts external-id column rename (data-preserving).
        if (self::columnExists($pdo, 'scheduled_posts', 'bundle_post_id')) {
            if (!self::columnExists($pdo, 'scheduled_posts', 'gateway_post_id')) {
                $pdo->exec(
                    "ALTER TABLE `scheduled_posts`
                     CHANGE COLUMN `bundle_post_id` `gateway_post_id`
                     VARCHAR(191) NULL AFTER `status`"
                );
                error_log('SchemaGuard: renamed scheduled_posts.bundle_post_id → gateway_post_id');
            } else {
                // Both columns exist (the new one was added empty first):
                // carry the values across, then drop the retired column.
                $pdo->exec(
                    "UPDATE `scheduled_posts`
                        SET `gateway_post_id` = `bundle_post_id`
                      WHERE (`gateway_post_id` IS NULL OR `gateway_post_id` = '')
                        AND `bundle_post_id` IS NOT NULL AND `bundle_post_id` <> ''"
                );
                $pdo->exec("ALTER TABLE `scheduled_posts` DROP COLUMN `bundle_post_id`");
                error_log('SchemaGuard: migrated scheduled_posts.bundle_post_id data into gateway_post_id');
            }
        }

        // 2. Queue job-type renames + retired comment-job purge.
        if (self::tableExists($pdo, 'async_job_queue')) {
            $renames = [
                'bundle_publish_post'  => 'organic_publish_post',
                'bundle_cancel_post'   => 'organic_cancel_post',
                'bundle_promote_ad'    => 'organic_promote_ad',
            ];
            foreach ($renames as $old => $new) {
                $stmt = $pdo->prepare(
                    "UPDATE `async_job_queue` SET `job_type` = ? WHERE `job_type` = ?"
                );
                $stmt->execute([$new, $old]);
                if ($stmt->rowCount() > 0) {
                    error_log("SchemaGuard: renamed {$stmt->rowCount()} queued {$old} job(s) → {$new}");
                }
            }
            $pdo->exec(
                "DELETE FROM `async_job_queue`
                  WHERE `job_type` IN ('bundle_reply_comment', 'bundle_moderate_comment')"
            );
        }

        // 3. Legacy Bundle.social connections can never work again.
        if (self::tableExists($pdo, 'connected_accounts')) {
            $stmt = $pdo->prepare(
                "UPDATE `connected_accounts`
                    SET `status` = 'expired'
                  WHERE `gateway_provider` = 'bundle_social' AND `status` = 'connected'"
            );
            $stmt->execute();
            if ($stmt->rowCount() > 0) {
                error_log("SchemaGuard: expired {$stmt->rowCount()} legacy Bundle.social connection(s) — reconnect through Zernio");
            }
        }

        // 4. Retired provider configuration row.
        if (self::tableExists($pdo, 'third_party_gateways')) {
            $pdo->exec("DELETE FROM `third_party_gateways` WHERE `provider_key` = 'bundle_social'");
        }
    }

    private static function tableExists(\PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = ?"
        );
        $stmt->execute([$table]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Create the indexes the application relies on when they are missing.
     *
     * The lead_orders unique index is what makes payment completion
     * exactly-once at the database level: one fulfilment order per paid
     * transaction. Legacy duplicates (created before the index existed) keep
     * their order row but lose the transaction link, so no paid order is
     * ever silently deleted.
     */
    private static function ensureIndexes(\PDO $pdo): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            if (!self::tableExists($pdo, $table)) {
                continue;
            }
            foreach ($indexes as $name => $definition) {
                if (self::indexExists($pdo, $table, $name)) {
                    continue;
                }
                try {
                    if ($table === 'lead_orders') {
                        // Drop duplicate transaction links (keep the oldest row).
                        $pdo->exec(
                            "UPDATE `lead_orders` SET `transaction_id` = NULL
                              WHERE `transaction_id` IS NOT NULL
                                AND `id` NOT IN (
                                    SELECT `keep_id` FROM (
                                        SELECT MIN(`id`) AS `keep_id`
                                          FROM `lead_orders`
                                         WHERE `transaction_id` IS NOT NULL
                                         GROUP BY `transaction_id`
                                    ) AS `duplicates`
                                )"
                        );
                    }
                    $pdo->exec("ALTER TABLE `{$table}` ADD {$definition}");
                    error_log("SchemaGuard: added index {$table}.{$name}");
                } catch (\Throwable $e) {
                    error_log("SchemaGuard: index {$table}.{$name} failed: " . $e->getMessage());
                }
            }
        }
    }

    private static function indexExists(\PDO $pdo, string $table, string $index): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics
             WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?"
        );
        $stmt->execute([$table, $index]);
        return (int)$stmt->fetchColumn() > 0;
    }

    /**
     * Run the NGN pricing migration on demand (ignores the probe cache).
     *
     * The guard calls this automatically on boot; this entry point exists for
     * operators (and tests) that need to force the migration, e.g. right
     * after importing a legacy database dump.
     */
    public static function migratePricingPlansNow(): void
    {
        try {
            self::migratePricingPlans(db()->getConnection());
        } catch (\Throwable $e) {
            error_log('SchemaGuard: pricing migration failed: ' . $e->getMessage());
        }
    }

    /**
     * Translate the legacy USD-canonical price sheet into NGN and guarantee
     * the published '1,000 Leads' product exists.
     *
     * WHY THIS MATTERS
     * -----------------
     * The platform currency is NGN, and every price is rendered with
     * price_ngn_fmt(). Before this migration, pricing_plans.price held a
     * USD-canonical number (9 / 24 / 59 / 149) and price_ngn was NULL, so
     * the pricing page would have offered "Starter — ₦9.00" and the
     * checkout would have charged ₦9 instead of ₦13,950 — a 1,550×
     * undercharge on every subscription.
     *
     * The legacy signal is price_ngn IS NULL: a row that already carries a
     * naira price is a migrated row and is left alone. The translation uses
     * the admin-tunable naira rate (1550 by default), which reproduces the
     * published price sheet exactly (9 → ₦13,950, 24 → ₦37,200,
     * 59 → ₦91,450, 149 → ₦230,950, 29 → ₦44,950).
     *
     * Idempotent: once price_ngn is populated the rows no longer match, so
     * re-running the guard changes nothing.
     */
    private static function migratePricingPlans(\PDO $pdo): void
    {
        if (!self::tableExists($pdo, 'pricing_plans')
            || !self::columnExists($pdo, 'pricing_plans', 'price_ngn')) {
            return;
        }

        // ── 0. Naira amounts overflow the legacy USD column ──────────────
        // `price` was DECIMAL(10,2) — max 99,999,999.99 — from the days the
        // sheet was USD-canonical. A naira price like the Scale plan's
        // ₦230,950,000 overflowed it: a lenient server clamped the row to
        // the column max, after which the divergence guard below could
        // never converge and the whole migration failed on every boot
        // ("Out of range value for column 'price' at row 4"). Widen once;
        // re-running stays a no-op.
        $priceColumn = $pdo->query(
            "SELECT COLUMN_TYPE, IS_NULLABLE
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE()
                AND TABLE_NAME = 'pricing_plans'
                AND COLUMN_NAME = 'price'"
        )->fetch(\PDO::FETCH_ASSOC);
        if (is_array($priceColumn) && stripos((string)($priceColumn['COLUMN_TYPE'] ?? ''), 'decimal(10,2)') !== false) {
            $nullable = ($priceColumn['IS_NULLABLE'] ?? 'YES') === 'NO' ? 'NOT NULL' : 'NULL';
            $pdo->exec("ALTER TABLE `pricing_plans` MODIFY `price` DECIMAL(14,2) {$nullable}");
            error_log('SchemaGuard: widened pricing_plans.price to DECIMAL(14,2) — naira amounts overflowed the USD-era column');
        }

        // ── 1. Legacy price sheet + credit bundles were USD-canonical ─────
        // ad_credits_included is INT; ₦186,000 still fits comfortably.
        $rate = self::ngnPerUsdRate();

        // The migration runs as ONE atomic statement inside a transaction:
        // the credits and the naira price move together, so a failure can
        // never leave a plan with multiplied credits and a NULL naira price
        // (which a later retry would multiply a second time).
        $pdo->beginTransaction();
        try {
            $pdo->exec(
                'UPDATE `pricing_plans`
                    SET `ad_credits_included` = ROUND(`ad_credits_included` * ' . $rate . '),
                        `price_ngn` = `price` * ' . $rate . '
                  WHERE `price_ngn` IS NULL
                    AND `price` IS NOT NULL
                    AND `price` > 0
                    AND `ad_credits_included` IS NOT NULL
                    AND `ad_credits_included` > 0'
            );
            // Rows without included credits still need their naira price.
            $pdo->exec(
                'UPDATE `pricing_plans`
                    SET `price_ngn` = `price` * ' . $rate . '
                  WHERE `price_ngn` IS NULL
                    AND `price` IS NOT NULL
                    AND `price` > 0'
            );
            // `price` now holds the naira price, so every consumer agrees on
            // which column to read. DIVERGENCE GUARD: only flip rows where the
            // two columns actually disagree — re-running the guard must never
            // overwrite an admin's deliberate edits (the admin plan builder
            // mirrors both columns, so divergence means a manual SQL edit).
            $pdo->exec(
                'UPDATE `pricing_plans` SET `price` = `price_ngn`
                  WHERE `price_ngn` IS NOT NULL AND `price` <> `price_ngn`'
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            try {
                $pdo->rollBack();
            } catch (\Throwable $ignored) {
                // No open transaction — nothing to undo.
            }
            // Rethrow: the guard must NOT cache a successful verdict for a
            // migration that did not finish.
            throw $e;
        }

        self::installLeadPackProduct($pdo);
    }

    /**
     * Make sure the published lead-list product exists.
     *
     * The '1,000 Leads — ₦3,500' SKU is part of the price sheet, so a
     * deployment that never ran the seed script must still offer it. An
     * existing row is only repaired (product type / status / zero price),
     * never re-priced — an admin may have edited it deliberately.
     */
    private static function installLeadPackProduct(\PDO $pdo): void
    {
        $packName  = '1,000 Leads';
        $packPrice = 3500.0;
        $packCount = 1000;
        if (function_exists('get_setting')) {
            try {
                $name = trim((string)get_setting('leads_pack_product_name', $packName));
                if ($name !== '') {
                    $packName = $name;
                }
                $price = (float)get_setting('leads_pack_price_ngn', (string)$packPrice);
                if ($price > 0) {
                    $packPrice = $price;
                }
                $count = (int)get_setting('leads_pack_count', (string)$packCount);
                if ($count > 0) {
                    $packCount = $count;
                }
            } catch (\Throwable $e) {
                // Settings not ready — the published defaults are used.
            }
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT id FROM `pricing_plans`
                  WHERE `name` = ? AND `billing_cycle` = 'pay_as_you_go'
                  LIMIT 1"
            );
            $stmt->execute([$packName]);
            $existingId = $stmt->fetchColumn();

            if ($existingId) {
                // Repair only — never overwrite an administrator's price.
                $pdo->prepare(
                    "UPDATE `pricing_plans`
                        SET `product_type` = 'lead_pack',
                            `status` = 'active',
                            `price` = CASE WHEN `price` IS NULL OR `price` <= 0 THEN ? ELSE `price` END,
                            `price_ngn` = CASE WHEN `price_ngn` IS NULL OR `price_ngn` <= 0 THEN ? ELSE `price_ngn` END
                      WHERE `id` = ?"
                )->execute([$packPrice, $packPrice, (int)$existingId]);
                return;
            }

            $money = static function (float $ngn): string {
                return function_exists('price_ngn_fmt')
                    ? price_ngn_fmt($ngn)
                    : '₦' . number_format($ngn, 0);
            };

            $features = json_encode([
                number_format($packCount) . ' verified business leads (' . $money($packPrice) . ' per ' . number_format($packCount) . ')',
                'Name, business category, phone/WhatsApp and location columns',
                'Delivered as a downloadable CSV from your Billing page',
                'Sourced from the Adsbooster verified business directory',
                'Fulfilled by the Adsbooster team — usually within 48 hours',
                'Ads run on your budget: self-serve campaigns convert at ' . $money(3800.0) . ' per 1,000 leads, managed campaigns at ' . $money(4200.0),
            ], JSON_UNESCAPED_SLASHES);

            $pdo->prepare(
                "INSERT INTO `pricing_plans`
                    (`name`, `description`, `price`, `price_ngn`, `billing_cycle`,
                     `ad_credits_included`, `ai_credits_included`, `features_json`,
                     `is_featured`, `product_type`, `status`, `created_at`)
                 VALUES (?, ?, ?, ?, 'pay_as_you_go', 0, 0, ?, 1, 'lead_pack', 'active', NOW())"
            )->execute([
                $packName,
                'One thousand verified business leads from the Adsbooster directory, delivered as a ready-to-call list. Adsbooster fulfils every order manually.',
                $packPrice,
                $packPrice,
                $features,
            ]);
            error_log("SchemaGuard: installed lead product '{$packName}' at " . $packPrice);
        } catch (\Throwable $e) {
            error_log('SchemaGuard: lead product install failed: ' . $e->getMessage());
        }
    }

    /**
     * Naira per 1 USD (admin-tunable), formatted for safe SQL interpolation.
     * Falls back to the published rate.
     */
    private static function ngnPerUsdRate(): string
    {
        $rate = 1550.0;
        if (function_exists('exchange_rate_ngn_per_usd')) {
            try {
                $configured = exchange_rate_ngn_per_usd();
                if ($configured > 0) {
                    $rate = $configured;
                }
            } catch (\Throwable $e) {
                // Settings not ready — the published default is used.
            }
        }
        return number_format($rate, 4, '.', '');
    }

    private static function columnExists(\PDO $pdo, string $table, string $column): bool
    {
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?"
        );
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    }
}
