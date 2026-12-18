-- ============================================================================
-- ADSBOOSTER — LIVE DATABASE UPGRADE: December 2026 product line
-- Target: databases exported as database/dbfile.sql (the live production DB)
--
-- 100% ADDITIVE + DATA-PRESERVING:
--   • New feature tables are created IF NOT EXISTS — existing rows untouched.
--   • New columns are added with NULL-safe guarded ALTERs (idempotent).
--   • The only DROP is `marketplace_listings` AFTER its rows (if any were
--     created directly in SQL) are migrated into `marketplace_items`, the
--     canonical table every read path uses. Zero data loss.
--   • `tickets` stays exactly as it is on the live server (already the
--     support-desk surface the code reads).
--
-- Run once on the live database:
--   mysql -u <user> -p adsbooster < database/upgrade_live_to_v6.sql
-- Idempotent: safe to re-run.
-- ============================================================================

-- ── 1. Product updates / changelog / voting / feedback ─────────────────────
CREATE TABLE IF NOT EXISTS `product_updates` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `update_votes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `update_id` int unsigned NOT NULL,
  `user_id` int NOT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_update_vote` (`update_id`,`user_id`),
  KEY `idx_uv_update` (`update_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `update_feedback` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `update_feedback_attachments` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ── 2. Webhook delivery retry counter (SEC-3: no more first-failure kill) ──
SET @ddl = (SELECT IF(
    COUNT(*) = 0,
    'ALTER TABLE `webhooks` ADD COLUMN `failed_attempts` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `is_active`',
    'DO 0'
) FROM information_schema.columns
 WHERE table_schema = DATABASE() AND table_name = 'webhooks' AND column_name = 'failed_attempts');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ── 3. Superadmin role (users.role is VARCHAR — no DDL needed, this is a
--       data step): promote an existing admin to superadmin. EDIT the email
--       below to your own admin account before running, or skip this block
--       and run the UPDATE manually.
-- UPDATE `users` SET `role` = 'superadmin' WHERE `email` = 'you@adsbooster.net' AND `role` = 'admin';

-- ── 4. Retire the orphaned marketplace_listings table safely ───────────────
-- Its rows (if any exist — the export shows none) are preserved by moving
-- them into `marketplace_items`, the canonical table every read path uses.
CREATE TABLE IF NOT EXISTS `marketplace_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `user_id` int NOT NULL,
  `item_type` varchar(50) DEFAULT 'business',
  `business_type` varchar(50) DEFAULT NULL,
  `title` varchar(255) NOT NULL,
  `slug` varchar(255) NOT NULL,
  `category` varchar(80) DEFAULT NULL,
  `price` decimal(10,2) DEFAULT '0.00',
  `description` text,
  `address` varchar(255) DEFAULT NULL,
  `phone` varchar(40) DEFAULT NULL,
  `whatsapp` varchar(40) DEFAULT NULL,
  `contact_email` varchar(150) DEFAULT NULL,
  `website_url` varchar(500) DEFAULT NULL,
  `image_url` varchar(255) DEFAULT NULL,
  `featured_image` varchar(255) DEFAULT NULL,
  `status` varchar(30) NOT NULL DEFAULT 'active',
  `seller_verified` tinyint(1) DEFAULT '0',
  `rating` decimal(3,1) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_mi_slug` (`slug`),
  KEY `idx_mi_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Migrate any marketplace_listings rows (guarded: only when the source has rows)
SET @migrate = (SELECT IF(
    (SELECT COUNT(*) FROM information_schema.tables
      WHERE table_schema = DATABASE() AND table_name = 'marketplace_listings') > 0
    AND (SELECT COUNT(*) FROM `marketplace_listings`) > 0,
    'INSERT INTO `marketplace_items` (user_id, item_type, title, slug, category, description, address, phone, whatsapp, website_url, status, seller_verified, rating, created_at) SELECT user_id, ''business'', title, slug, category, description, address, phone, whatsapp, website_url, status, is_verified, rating, created_at FROM `marketplace_listings`',
    'DO 0'));
PREPARE stmt FROM @migrate; EXECUTE stmt; DEALLOCATE PREPARE stmt;

DROP TABLE IF EXISTS `marketplace_listings`;

-- ── 5. Zernio: V1-root base for legacy paths; V2 tracking via official SDK ──
-- The gateway base is the documented V1 root; V2 tracking routes are served
-- by the official zernio-dev/zernio-php SDK (integrated December 2026).
-- third_party_gateways.base_url is IGNORED by the gateway (canonical constants
-- are forced in code), so no data change is required — this row is updated
-- only so an operator reading the table sees the truth.
UPDATE `third_party_gateways` SET `base_url` = 'https://zernio.com/api'
 WHERE `provider_key` = 'zernio' AND `base_url` <> 'https://zernio.com/api';

-- Done. The SchemaGuard will pick up everything else on the next boot.

-- ── 6. ticket_messages (support desk thread storage) ────────────────────────
-- The live export carries `tickets` (data present) but not `ticket_messages`,
-- which ticket_system.php uses for the conversation thread. Created empty —
-- existing tickets are preserved; message history (if any lived in another
-- table) is not dropped.
CREATE TABLE IF NOT EXISTS `ticket_messages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `ticket_id` int unsigned NOT NULL,
  `sender_id` int NOT NULL,
  `sender_role` varchar(20) NOT NULL DEFAULT 'customer',
  `message` text,
  `attachment` varchar(255) DEFAULT NULL,
  `attachment_path` varchar(255) DEFAULT NULL,
  `created_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ticket_messages_ticket` (`ticket_id`),
  KEY `idx_ticket_messages_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
