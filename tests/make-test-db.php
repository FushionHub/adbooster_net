<?php
/**
 * One-time setup: create an isolated test database by cloning the schema
 * of the live local development database (read-only on the source).
 *
 * Usage: php -d extension=php_pdo_mysql.dll tests/make-test-db.php
 */
declare(strict_types=1);

// Connection targets come from the environment so the same script works on
// Windows/Laragon (3306) and CI/containers running an isolated mysqld
// (e.g. DB_PORT=3307). Same variables the application itself honours.
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$dbPort = getenv('DB_PORT') ?: '3306';
$dbUser = getenv('DB_USER') ?: 'root';
$dbPass = getenv('DB_PASS') !== false ? getenv('DB_PASS') : '';
// Source schema to clone (the dev database) and the isolated target the
// integration tests run against (phpunit.xml's DB_NAME).
$sourceDb = getenv('DB_SOURCE_NAME') ?: 'adsbooster';
$targetDb = getenv('DB_NAME') ?: 'adsbooster_test';

$pdo = new PDO(
    "mysql:host={$dbHost};port={$dbPort};charset=utf8mb4",
    $dbUser,
    $dbPass,
    [PDO::ATTR_TIMEOUT => 5]
);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec("CREATE DATABASE IF NOT EXISTS `{$targetDb}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `{$sourceDb}`");

$tables = [
    'users', 'creator_bounties', 'creator_bounty_submissions', 'transactions', 'site_settings',
    'invoices', 'notifications', 'referrals', 'referral_rewards', 'pricing_plans', 'email_logs',
    // Ad-performance tables — needed by the AI Media Buyer metric tests.
    'ad_campaigns', 'campaign_metrics_daily', 'ai_media_buyer_rules', 'ai_media_buyer_logs',
    // Gateway migration (database/migrate_gateways.php) extends ad_campaigns
    // and scheduled_posts — both must exist or the auto-migration aborts.
    'scheduled_posts',
    // Developer API tables (bootstrap auth + idempotency tests).
    'api_keys', 'api_idempotency_keys', 'api_rate_limits',
    // A/B Studio variants (hourly winner pass).
    'ad_campaign_variants',
];

$pdo->exec("SET FOREIGN_KEY_CHECKS = 0");

foreach ($tables as $table) {
    $exists = $pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetchColumn();
    if (!$exists) {
        echo "SKIP (missing in source): {$table}\n";
        continue;
    }
    $create = $pdo->query("SHOW CREATE TABLE `{$table}`")->fetch(PDO::FETCH_NUM)[1];
    $pdo->exec("USE `{$targetDb}`");
    $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
    $pdo->exec($create);
    $pdo->exec("USE `{$sourceDb}`");
    echo "cloned: {$table}\n";
}

$pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

echo "Done. Test database ready.\n";
