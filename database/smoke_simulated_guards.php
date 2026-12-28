<?php
declare(strict_types=1);

/**
 * CLI-only smoke test: SIMULATED-DATA GUARDS on gateway verification paths.
 *
 * Companion to smoke_gateways.php. Forces placeholder gateway keys so every
 * gateway answer is a sandbox simulation, then asserts that the functions
 * the OAuth callbacks rely on for persistence REFUSE simulated payloads
 * (fail-closed) instead of returning fabricated account ids:
 *
 *   1. verifyOrganicAccount() — used by the organic callback handlers
 *      (social-connect.php + onboarding.php, 'zernio_organic' journey).
 *      Pre-guard this returned success=true with a sandbox id, which the
 *      callbacks stored as a REAL connected account.
 *   2. zernioListAccounts()   — used by the Zernio ad-account callbacks; a
 *      simulated answer must surface as "no verified accounts".
 *
 * Run:  php database/smoke_simulated_guards.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden: smoke_simulated_guards is CLI-only.');
}

// Forced sandbox BEFORE the bootstrap: getGatewayConfig() resolves the API
// key DATABASE-FIRST, so a database seeded from a production dump (real
// key in third_party_gateways) would otherwise shadow this placeholder
// constant and send the guard's calls to the live API. The
// ADBOOSTER_FORCE_SANDBOX seam makes the gateway answer from its sandbox
// deterministically — against any database, with no live provider call.
putenv('ADBOOSTER_FORCE_SANDBOX=1');
define('ZERNIO_API_KEY', 'YOUR_EXAMPLE_ZERNIO_KEY');

require_once __DIR__ . '/../config/site_setting_and_config.php';
require_once __DIR__ . '/../modules/ThirdPartyGateway.php';

$pass = 0;
$fail = 0;

function check(string $name, bool $ok, string $extra = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [PASS] {$name}" . ($extra !== '' ? " — {$extra}" : '') . PHP_EOL;
    } else {
        $fail++;
        echo "  [FAIL] {$name}" . ($extra !== '' ? " — {$extra}" : '') . PHP_EOL;
    }
}

echo '== Simulated-data guards (placeholder-key sandbox) ==' . PHP_EOL;

check('Gateway in sandbox mode (zernio)', ThirdPartyGateway::isSandboxMode('zernio'));
check('Unknown gateway provider fails loudly', (static function (): bool {
    try {
        ThirdPartyGateway::isSandboxMode('bundle_social');
        return false;
    } catch (\Throwable $e) {
        return true;
    }
})(), 'a removed provider must never silently resolve again');

// 1. Persistence-verification path for the organic OAuth callbacks.
$v = ThirdPartyGateway::verifyOrganicAccount('FACEBOOK');
check(
    'verifyOrganicAccount refuses simulated payload (fail-closed)',
    empty($v['success']) && str_contains((string)($v['error'] ?? ''), 'sandbox'),
    json_encode($v, JSON_UNESCAPED_SLASHES)
);

// 2. Zernio account listing consumed by the ad-account callbacks: a
//    simulated answer must never surface as a list of "verified" accounts.
$accounts = ThirdPartyGateway::zernioListAccounts();
check('zernioListAccounts returns no simulated accounts', $accounts === [], json_encode($accounts));

// 3. The raw sandbox envelope must carry the simulated flag (the guard's
//    premise — if the envelope ever stops being flagged, guard #1 breaks
//    silently, so pin the contract here).
$res = ThirdPartyGateway::makeV2Request('accounts', 'GET', [], [
    'query' => ['platform' => 'facebook', 'status' => 'connected'],
]);
check(
    'Sandbox envelope is flagged simulated => true',
    !empty($res['data']['simulated']),
    json_encode($res['data'] ?? null)
);

echo PHP_EOL . "Result: {$pass} passed, {$fail} failed." . PHP_EOL;
exit($fail === 0 ? 0 : 1);
