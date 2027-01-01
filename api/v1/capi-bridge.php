<?php
declare(strict_types=1);

/**
 * Server-Side CAPI & TikTok Events Bridge Ingestion Endpoint (async producer)
 * Adsbooster.net REST API
 *
 * Ingests client SDK events and enqueues them for out-of-band delivery
 * through the Zernio Ads Engine — this HTTP path performs NO external
 * platform calls and stores NO platform tokens (only Adsbooster's own
 * pixel_token bridge credential).
 */

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/server_tracking.php';

// Serve client-side JS library if ?js=1
if (isset($_GET['js'])) {
    // The embed may be served from any origin — resolve the absolute API base
    // from the bootstrap constant (empty-string interpolation used to break
    // subdirectory deployments).
    $baseUrl = defined('BASE_URL') ? rtrim((string)BASE_URL, '/') : '';
    header('Content-Type: application/javascript; charset=utf-8');
    header('Cache-Control: public, max-age=86400');
    echo <<<JS
(function(){
  var CLICK_PARAMS = ['fbclid','gclid','gbraid','wbraid','dclid','ttclid','msclkid','twclid','li_fat_id','epik','rdt_cid','rdt_uuid','sccid','scid','tdid','irclickid','awc','tblci','ob_click_id','oppref','ctwa_clid'];
  var CLICK_COOKIES = {'_fbp':'fbp','_ttp':'ttp','_rdt_uuid':'rdt_uuid','_scid':'scid','_epik':'epik'};
  var consent = null;

  function cookie(name){
    var parts = document.cookie ? document.cookie.split('; ') : [];
    for (var i = 0; i < parts.length; i++) {
      var idx = parts[i].indexOf('=');
      if (idx > 0 && parts[i].slice(0, idx) === name) return decodeURIComponent(parts[i].slice(idx + 1));
    }
    return '';
  }
  function visitorId(){
    var id = '';
    try { id = localStorage.getItem('_azvid') || ''; } catch(e){}
    if (!id) {
      id = 'v' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
      try { localStorage.setItem('_azvid', id); document.cookie = '_azvid=' + id + ';path=/;max-age=31536000;samesite=strict'; } catch(e){}
    }
    return id;
  }
  // Ad attribution captured with every event: URL click ids (incl.
  // ctwa_clid from a WhatsApp ad click), cookie-derived click ids and the
  // first-party visitor id used to join backend events to site visits.
  function attribution(){
    var ids = {}, k, v;
    try {
      var q = window.location.search.replace(/^\\?/, '');
      if (q) q.split('&').forEach(function(pair){
        var i = pair.indexOf('='); if (i < 0) return;
        var key = decodeURIComponent(pair.slice(0, i)).toLowerCase();
        if (CLICK_PARAMS.indexOf(key) >= 0) ids[key] = decodeURIComponent(pair.slice(i + 1));
      });
    } catch(e){}
    for (var c in CLICK_COOKIES) { v = cookie(c); if (v) ids[CLICK_COOKIES[c]] = v; }
    return { clickIds: ids, visitorId: visitorId(), consent: consent };
  }

  window.AdsboosterTrack = function(eventName, customData, userData, opts) {
    var token = window._adsbooster_token || '';
    if (!token) return;
    var attr = attribution();
    // Idempotency: one stable id per logical event — an explicit opts.id
    // (e.g. order id for Purchase) or a generated one reused across
    // automatic retries of this very call.
    attr.eventId = (opts && opts.id) ? String(opts.id)
      : 'evt_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 12);
    var payload = JSON.stringify({
        pixel_token: token,
        event_name: eventName || 'PageView',
        user_data: userData || {},
        custom_data: customData || {},
        source_url: window.location.href,
        attribution: attr
      });
    fetch('{$baseUrl}/api/v1/capi-bridge.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: payload
    }).catch(function(){
      // One honest retry with the SAME payload/id — server dedupe makes
      // it safe; a second failure is dropped, never queued client-side.
      setTimeout(function(){
        fetch('{$baseUrl}/api/v1/capi-bridge.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: payload
        }).catch(function(){});
      }, 1500);
    });
  };
  // Replace the pre-load queue stub with a real dispatcher, then drain the
  // calls the snippet pushed before this library arrived (init / consent /
  // track) so tracking works no matter when the tag loads.
  var pending = (window.Adsbooster && window.Adsbooster.q) ? window.Adsbooster.q : [];
  window.Adsbooster = function(kind, a, b, c){
    if (kind === 'init') { window._adsbooster_token = a; }
    else if (kind === 'consent') { if (a && typeof a === 'object') consent = a; }
    else if (kind === 'track') { window.AdsboosterTrack(a, b, c); }
  };
  pending.forEach(function(call){ window.Adsbooster(call[0], call[1], call[2], call[3]); });
})();
JS;
    exit;
}

// Ingest Incoming Event POST
header('Content-Type: application/json');
// Pixel tokens are public-side credentials, so a wildcard is safe for the
// tracking endpoint itself — but an operator can still pin origins via
// site_settings('allowed_origins').
$corsOrigin = '*';
try {
    $allowed = function_exists('get_setting') ? trim((string)get_setting('allowed_origins', '')) : '';
    $reqOrigin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($allowed !== '' && $reqOrigin !== '') {
        foreach (explode(',', $allowed) as $o) {
            if (trim($o) === $reqOrigin) { $corsOrigin = $reqOrigin; header('Vary: Origin'); break; }
        }
    }
} catch (\Throwable $e) { /* keep wildcard */ }
header('Access-Control-Allow-Origin: ' . $corsOrigin);
header('Access-Control-Allow-Headers: Content-Type, Authorization');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit;
}

$raw = file_get_contents('php://input');
$body = json_decode($raw, true) ?: $_POST;

$pixelToken = $body['pixel_token'] ?? '';
$eventName = $body['event_name'] ?? 'PageView';
$userData = $body['user_data'] ?? [];
$customData = $body['custom_data'] ?? [];
$sourceUrl = $body['source_url'] ?? '';

// Ad attribution the tag captured: URL/cookie click ids (fbclid, gclid,
// ttclid, ctwa_clid …), the first-party visitor id and consent signals.
// Click ids are ALSO re-read from source_url server-side, so a plain
// fetch without this block still attributes correctly.
$rawAttribution = is_array($body['attribution'] ?? null) ? $body['attribution'] : [];
$attribution = [
    'click_ids'     => is_array($rawAttribution['clickIds'] ?? null) ? $rawAttribution['clickIds'] : (is_array($rawAttribution['click_ids'] ?? null) ? $rawAttribution['click_ids'] : []),
    'visitor_id'    => (string)($rawAttribution['visitorId'] ?? ($rawAttribution['visitor_id'] ?? '')),
    'consent'       => is_array($rawAttribution['consent'] ?? null) ? $rawAttribution['consent'] : [],
    'action_source' => (string)($rawAttribution['actionSource'] ?? ($rawAttribution['action_source'] ?? 'web')),
    'messaging'     => is_array($rawAttribution['messaging'] ?? null) ? $rawAttribution['messaging'] : [],
    'campaign'      => is_array($rawAttribution['campaign'] ?? null) ? $rawAttribution['campaign'] : [],
    // Client idempotency key: the SDK generates one per logical event so
    // network retries of the same POST never double-count a conversion.
    'event_id'      => (string)($rawAttribution['eventId'] ?? ($rawAttribution['event_id'] ?? ($body['event_id'] ?? ''))),
];
// Legacy top-level fields (older SDK builds / server-side callers).
if ($attribution['click_ids'] === [] && is_array($body['click_ids'] ?? null)) {
    $attribution['click_ids'] = $body['click_ids'];
}
if ($attribution['visitor_id'] === '' && !empty($body['visitor_id'])) {
    $attribution['visitor_id'] = (string)$body['visitor_id'];
}
if ($attribution['messaging'] === [] && is_array($body['messaging'] ?? null)) {
    $attribution['messaging'] = $body['messaging'];
}

if (empty($pixelToken)) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing pixel_token parameter']);
    exit;
}

$res = ServerTrackingEngine::trackEvent($pixelToken, $eventName, $userData, $customData, $sourceUrl, $attribution);
echo json_encode($res);
