<?php declare(strict_types=1);

/**
 * RETIRED (December 2026): the UGC / AI image generation feature has been
 * removed from the product. This stub keeps old bookmarks and links working
 * by redirecting to the Post Composer, where media is attached by direct
 * upload with a live preview.
 */

require_once __DIR__ . '/config/site_setting_and_config.php';
require_once __DIR__ . '/includes/auth_guard.php';

set_flash('info', 'The AI image studio has been retired — attach your own image or video directly in the Post Composer.');
redirect(url('post-creator'));
