<?php declare(strict_types=1);

/**
 * RETIRED (December 2026): the UGC / AI generation feature has been removed.
 * Admins land on the admin dashboard instead.
 */

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../includes/admin_guard.php';

// The admin home is admin/index.php — there is no admin/dashboard.php
// (the old target 404'd; found by HTTP crawl, 2026-12-30).
redirect(url('admin/index'));
