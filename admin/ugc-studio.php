<?php declare(strict_types=1);

/**
 * RETIRED (December 2026): the UGC / AI generation feature has been removed.
 * Admins land on the admin dashboard instead.
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../includes/admin_guard.php';

redirect(url('admin/dashboard.php'));
