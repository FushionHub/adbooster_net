<?php
declare(strict_types=1);

/**
 * RETIRED endpoint shim.
 *
 * The AI UGC image/video generation feature was deleted in December 2026
 * (owner direction; media is attached by direct upload). Old SDK/client
 * calls to this endpoint answer 410 GONE with an actionable message
 * instead of a bare 404, so integrators can tell "retired" apart from
 * "typo". No generation, no gateway call, no DB write happens here.
 */
header('Content-Type: application/json');
http_response_code(410);
echo json_encode([
    'success' => false,
    'error' => 'AI UGC generation was retired in December 2026. Attach media by direct upload instead (Post Creator / Ad Launcher), or publish via POST /api/v1/posts.',
    'code' => 'ugc_retired',
]);
