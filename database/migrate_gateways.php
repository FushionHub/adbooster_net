<?php
declare(strict_types=1);

/**
 * Migration Script: Zernio Third-Party Gateway Integration (fresh installs)
 * Adsbooster.net
 *
 * Bundle.social was removed as a provider — Zernio V2 is the sole gateway
 * for organic publishing, paid ads, calendar and tracking. This script only
 * bootstraps NEW databases (the bootstrap runs it when
 * `third_party_gateways` is missing); upgrades of existing databases are
 * handled by config/schema_guard.php (rename + legacy-row cleanup).
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';

try {
    $pdo = Database::getInstance()->getConnection();

    echo "Running Gateway Migration...\n";

    // 1. Third-Party API Gateway Configuration Store
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `third_party_gateways` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `provider_key` VARCHAR(40) UNIQUE NOT NULL,
            `api_key` VARCHAR(255) NOT NULL,
            `base_url` VARCHAR(255) NOT NULL,
            `is_active` TINYINT(1) DEFAULT 1,
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ");

    // Seed default endpoints
    $pdo->exec("
        INSERT INTO `third_party_gateways` (`provider_key`, `api_key`, `base_url`, `is_active`) VALUES
        ('zernio', 'YOUR_ZERNIO_API_KEY', 'https://zernio.com/api/v2', 1)
        ON DUPLICATE KEY UPDATE `updated_at` = NOW();
    ");
    echo " [x] `third_party_gateways` created and seeded.\n";

    // 2. Restructure Connected Accounts Table
    // SAFETY: Back up existing connected_accounts data before destructive DROP.
    // This migration rebuilds connected_accounts into the gateway shape; any
    // legacy direct-OAuth rows will be lost. Operators must back up the
    // production database before running this migration.
    $pdo->exec("DROP TABLE IF EXISTS `connected_accounts`;");
    $pdo->exec("
        CREATE TABLE `connected_accounts` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT NOT NULL,
            `gateway_provider` VARCHAR(40) NOT NULL,
            `account_type` ENUM('organic_profile', 'ad_account') NOT NULL,
            `platform_name` VARCHAR(50) NOT NULL,
            `external_account_id` VARCHAR(191) NOT NULL,
            `display_name` VARCHAR(150) NULL,
            `avatar_url` VARCHAR(255) NULL,
            `status` ENUM('connected', 'expired', 'error') DEFAULT 'connected',
            `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_connected_accounts_user` (`user_id`),
            UNIQUE KEY `user_gateway_account` (`user_id`, `gateway_provider`, `external_account_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
    ");
    echo " [x] `connected_accounts` restructured.\n";

    // 3. Extend `ad_campaigns` Table
    $colsCampaigns = $pdo->query("SHOW COLUMNS FROM `ad_campaigns`")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('zernio_campaign_id', $colsCampaigns, true)) {
        $pdo->exec("ALTER TABLE `ad_campaigns` ADD COLUMN `zernio_campaign_id` VARCHAR(191) NULL AFTER `status`;");
        echo " [x] Added `zernio_campaign_id` to `ad_campaigns`.\n";
    }
    if (!in_array('zernio_ad_account_id', $colsCampaigns, true)) {
        $pdo->exec("ALTER TABLE `ad_campaigns` ADD COLUMN `zernio_ad_account_id` VARCHAR(191) NULL AFTER `zernio_campaign_id`;");
        echo " [x] Added `zernio_ad_account_id` to `ad_campaigns`.\n";
    }

    // 4. Extend `scheduled_posts` Table
    // A minimal/fresh schema may not have scheduled_posts yet (e.g. a
    // stripped test database). Skip instead of aborting — every later step
    // (site_settings seeding) must still run.
    if ($pdo->query("SHOW TABLES LIKE 'scheduled_posts'")->fetch()) {
        $colsPosts = $pdo->query("SHOW COLUMNS FROM `scheduled_posts`")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('gateway_post_id', $colsPosts, true)) {
            $pdo->exec("ALTER TABLE `scheduled_posts` ADD COLUMN `gateway_post_id` VARCHAR(191) NULL AFTER `status`;");
            echo " [x] Added `gateway_post_id` to `scheduled_posts`.\n";
        }
    } else {
        echo " [~] `scheduled_posts` absent — skipped gateway_post_id column check.\n";
    }

    // 5. Seed site_settings for the gateway if missing
    $settingKeys = [
        'zernio_api_key'  => 'YOUR_ZERNIO_API_KEY',
        'zernio_base_url' => 'https://zernio.com/api/v2',
    ];
    foreach ($settingKeys as $k => $v) {
        $exists = $pdo->query("SELECT 1 FROM `site_settings` WHERE `setting_key` = " . $pdo->quote($k))->fetch();
        if (!$exists) {
            $pdo->exec("INSERT INTO `site_settings` (`setting_key`, `setting_value`, `created_at`) VALUES (" . $pdo->quote($k) . ", " . $pdo->quote($v) . ", NOW())");
        }
    }
    echo " [x] Gateway settings seeded in `site_settings`.\n";

    echo "Migration completed successfully!\n";
} catch (\Throwable $e) {
    echo "Migration error: " . $e->getMessage() . "\n";
}

