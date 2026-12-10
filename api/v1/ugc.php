<?php declare(strict_types=1);

/**
 * RETIRED (December 2026): the UGC / AI image generation API has been
 * removed from the product. Per the REST v1 convention this endpoint answers
 * with an explicit JSON status code instead of a silent 404.
 */

http_response_code(410);
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'success' => false,
    'error'   => 'GONE — the UGC / AI image generation feature was removed from Adsbooster on 2026-12. Attach creatives by direct upload instead.',
], JSON_UNESCAPED_SLASHES);
