<?php declare(strict_types=1);

/**
 * RETIRED (December 2026): the UGC / AI video studio has been removed from
 * the product. This stub keeps old bookmarks working by redirecting to the
 * ad launcher, where a creative is attached by direct upload.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';

set_flash('info', 'The AI video studio has been retired — attach your own image or video creative when launching a campaign.');
redirect(url('create-ad'));
