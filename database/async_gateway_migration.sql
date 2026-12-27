-- =====================================================================
-- ADSBOOSTER.NET — ASYNCHRONOUS THIRD-PARTY GATEWAY MIGRATION
-- ZERNIO (ORGANIC + ADS + CALENDAR + TRACKING) + ASYNC QUEUE
-- Version: 6.0
-- Compatible with: MySQL 8.0+, MariaDB 10.3+
--
-- PURPOSE
--   Adds the persistent asynchronous job queue so that NO user-facing
--   request performs synchronous external gateway calls. HTTP requests
--   enqueue instantly and `cron/queue_worker.php` performs every Zernio
--   interaction out-of-band with exponential backoff retries.
--
--   BUNDLE.SOCIAL REMOVAL (architecture decision, 2026): Bundle.social is
--   no longer a provider. Organic connect/publish/analytics/verify now run
--   on Zernio V2, so this script seeds only the `zernio` provider. The
--   guarded upgrade path (renames below) lives in config/schema_guard.php
--   (runs on boot) and database/migrate_async.php (CLI).
--
--   NOTE ON THE LEGACY OAUTH PURGE: the removal of direct OAuth token
--   columns/tables was completed by database/migrate_gateways.php (v4.0),
--   which restructured `connected_accounts` into the gateway-shaped table
--   below. That step is intentionally NOT repeated as a DROP here —
--   `users.two_factor_secret` is app-local 2FA, not an OAuth artifact,
--   and is deliberately preserved. Never re-run destructive drops on a
--   database that already carried the v4.0 restructure.
--
--   SUPERSET COLUMNS (documented add-ons beyond the original spec):
--     - `subject_key`     : dedupe key (e.g. 'post:12', 'campaign:9')
--                           so enqueueing the same subject twice is a no-op.
--     - `last_attempt_at` : worker heartbeat used to reclaim jobs stuck
--                           in 'processing' after a crashed worker.
--     - status 'cancelled': lets local cancels withdraw queued jobs.
--
--   For databases missing individual columns, run the guarded idempotent
--   migration instead:  php database/migrate_async.php
-- =====================================================================

-- 1. Third-Party Gateway Credentials Store (idempotent re-seed)
CREATE TABLE IF NOT EXISTS `third_party_gateways` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `provider_key` VARCHAR(40) UNIQUE NOT NULL,
    `api_key` VARCHAR(255) NOT NULL,
    `base_url` VARCHAR(255) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

INSERT INTO `third_party_gateways` (`provider_key`, `api_key`, `base_url`, `is_active`) VALUES
('zernio', 'YOUR_ZERNIO_API_KEY', 'https://zernio.com/api/v2', 1)
ON DUPLICATE KEY UPDATE `updated_at` = NOW();

-- Retired provider row (no-op when absent)
DELETE FROM `third_party_gateways` WHERE `provider_key` = 'bundle_social';

-- 2. Unified Connected Accounts (refactored via the v4.0 gateway handshake;
--    recreated here only when a legacy database still carries OAuth columns)
CREATE TABLE IF NOT EXISTS `connected_accounts` (
    `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NOT NULL,
    `gateway_provider` VARCHAR(40) NOT NULL,   -- 'zernio' (legacy rows may still read 'bundle_social')
    `account_type` ENUM('organic_profile', 'ad_account') NOT NULL,
    `platform_name` VARCHAR(50) NOT NULL, -- 'facebook','instagram','tiktok','google_ads','snapchat','linkedin','twitter','pinterest','youtube'...
    `external_account_id` VARCHAR(191) NOT NULL,
    `display_name` VARCHAR(150) NULL,
    `avatar_url` VARCHAR(255) NULL,
    `status` ENUM('connected', 'expired', 'error') NOT NULL DEFAULT 'connected',
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    UNIQUE KEY `user_gateway_ext_acc` (`user_id`, `gateway_provider`, `external_account_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Legacy Bundle.social connections can never be refreshed again: preserve
-- the row as history and stop presenting it as connected.
UPDATE `connected_accounts`
   SET `status` = 'expired'
 WHERE `gateway_provider` = 'bundle_social' AND `status` = 'connected';

-- 3. Asynchronous High-Throughput Job Queue Engine
CREATE TABLE IF NOT EXISTS `async_job_queue` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT NOT NULL,
    `job_type` VARCHAR(100) NOT NULL, -- 'organic_publish_post','organic_cancel_post','organic_promote_ad','zernio_launch_ad','zernio_toggle_status'
    `subject_key` VARCHAR(64) NULL,   -- dedupe key, e.g. 'post:12' / 'campaign:9'
    `payload` LONGTEXT NOT NULL,      -- JSON Payload
    `status` ENUM('pending', 'processing', 'completed', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 5,
    `error_log` TEXT NULL,
    `scheduled_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `processed_at` DATETIME NULL,
    `last_attempt_at` DATETIME NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE CASCADE,
    INDEX `idx_queue_status_schedule` (`status`, `scheduled_at`),
    INDEX `idx_user_jobs` (`user_id`, `status`),
    INDEX `idx_queue_subject` (`subject_key`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Job-type renames carried over from the Bundle.social removal (idempotent)
UPDATE `async_job_queue` SET `job_type` = 'organic_publish_post' WHERE `job_type` = 'bundle_publish_post';
UPDATE `async_job_queue` SET `job_type` = 'organic_cancel_post'  WHERE `job_type` = 'bundle_cancel_post';
UPDATE `async_job_queue` SET `job_type` = 'organic_promote_ad'   WHERE `job_type` = 'bundle_promote_ad';
-- Retired comment jobs have no handler anymore — drop them instead of
-- letting them burn retries forever.
DELETE FROM `async_job_queue` WHERE `job_type` IN ('bundle_reply_comment', 'bundle_moderate_comment');

-- 4. Link Ad Campaigns to the Zernio gateway (idempotent: pre-existing
--    columns from migrate_gateways.php v4.0 are left untouched)
-- ALTER TABLE `ad_campaigns`
--     ADD COLUMN `zernio_campaign_id` VARCHAR(191) NULL AFTER `status`,
--     ADD COLUMN `zernio_ad_account_id` VARCHAR(191) NULL AFTER `zernio_campaign_id`;
--    (The statements above are commented out because v4.0 already applied
--     them; re-running ALTERs that already exist fails on MySQL 8.0. Use
--     php database/migrate_async.php for guarded, idempotent applies.)

-- 5. Link Scheduled Posts to the gateway (same caveat)
-- ALTER TABLE `scheduled_posts`
--     ADD COLUMN `gateway_post_id` VARCHAR(191) NULL AFTER `status`;
--    Legacy databases carrying `bundle_post_id` are renamed in place by
--    config/schema_guard.php / database/migrate_async.php (data preserved).
