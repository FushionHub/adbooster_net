-- Adsbooster — Zernio V2 foundation migration (master prompt §6)
-- ---------------------------------------------------------------------------
-- Canonical, non-destructive schema for the §6 foundation objects. Every
-- statement is CREATE TABLE IF NOT EXISTS / guarded, so this file is safe to
-- run repeatedly on existing installations. The application also guarantees
-- these objects at boot via config/schema_guard.php (the runtime source of
-- truth); this file exists for manual provisioning and review.
--
-- Rollback: drop the four tables below and the two async_job_queue columns.
-- Nothing in this migration alters or deletes existing customer data, and
-- connected_accounts / zernio_webhook_events / ad_campaigns are unchanged
-- (webhook_events already exists as zernio_webhook_events with a UNIQUE
-- event_id; see config/schema_guard.php).
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `zernio_config` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `zernio_profiles` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id` INT NOT NULL,
    `journey` ENUM('organic','ads') NOT NULL,
    `profile_id` VARCHAR(191) NOT NULL,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_zernio_profiles_user_journey` (`user_id`, `journey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `ai_autopilot_configs` (
    `user_id` INT NOT NULL,
    `is_enabled` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_daily_budget_usd` DECIMAL(12,2) NULL,
    `target_cpa_usd` DECIMAL(12,2) NULL,
    `target_roas` DECIMAL(8,2) NULL,
    `min_spend_before_kill_usd` DECIMAL(12,2) NULL,
    `max_scale_step_pct` DECIMAL(5,2) NOT NULL DEFAULT 25.00,
    `auto_boost_organic` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `auto_post_enabled` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- async_job_queue provider-job traceability (§6). Added idempotently by
-- config/schema_guard.php COLUMNS and database/migrate_async.php at runtime;
-- the statements below are for manual provisioning on a fresh database.
-- Run each only if the column is absent (MySQL 8 has no ADD COLUMN IF NOT
-- EXISTS on all MariaDB versions):
--   ALTER TABLE `async_job_queue` ADD COLUMN `zernio_job_id` VARCHAR(191) NULL;
--   ALTER TABLE `async_job_queue` ADD COLUMN `retry_after` DATETIME NULL;
