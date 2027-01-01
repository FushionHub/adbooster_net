<?php
declare(strict_types=1);

/**
 * HTTP journey smoke — boots the app on PHP's built-in server against the
 * TEST database and exercises real user journeys over HTTP:
 * public pages render (200), guarded pages redirect to login (302),
 * a CSRF-protected login succeeds, and the dashboard + authed pages
 * render with the signed-in user's identity. No gateway calls happen
 * (placeholder key → sandbox); no data persists (smoke user deleted).
 *
 * Usage: DB_PORT=3307 php database/smoke_http.php
 * Env: DB_HOST (127.0.0.1), DB_PORT (3307), DB_USER (root), DB_PASS (''),
 *      DB_NAME (adsbooster_test), SMOKE_HTTP_PORT (18099)
 *
 * This is the feasible §18.3 substitute in environments without a browser
 * stack: real HTTP requests through the real pages/session/CSRF flow.
 */

$pass = 0;
$fail = 0;
function check(string $label, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    if ($ok) {
        $pass++;
        echo "  [PASS] {$label}\n";
    } else {
        $fail++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n";
    }
}

$dbHost = (string)(getenv('DB_HOST') ?: '127.0.0.1');
$dbPort = (string)(getenv('DB_PORT') ?: '3307');
$dbUser = (string)(getenv('DB_USER') ?: 'root');
$dbPass = (string)(getenv('DB_PASS') ?: '');
$dbName = (string)(getenv('DB_NAME') ?: 'adsbooster_test');
$port = (int)(getenv('SMOKE_HTTP_PORT') ?: 18099);
$root = dirname(__DIR__);

try {
    $pdo = new PDO("mysql:host={$dbHost};port={$dbPort};dbname={$dbName};charset=utf8mb4", $dbUser, $dbPass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (Throwable $e) {
    echo "SKIP: test database unreachable ({$dbName}@{$dbHost}:{$dbPort}): " . $e->getMessage() . "\n";
    exit(2);
}

$email = 'smoke-http-' . bin2hex(random_bytes(4)) . '@example.test';
$password = 'SmokeTest123!';
$fullName = 'HTTP Smoke Tester';
$userId = 0;

// Minimal router: static files pass through, clean URLs map to <page>.php.
$router = sys_get_temp_dir() . '/adsbooster_smoke_router_' . getmypid() . '.php';
file_put_contents($router, <<<'PHP'
<?php
$ROOT = getenv('SMOKE_ROOT');
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ($path !== '/' && is_file($ROOT . $path)) {
    return false;
}
if (is_file($ROOT . $path . '.php')) {
    require $ROOT . $path . '.php';
    return true;
}
if ($path === '/' || $path === '/index') {
    require $ROOT . '/index.php';
    return true;
}
http_response_code(404);
echo 'not found';
return true;
PHP);

$cookieJar = [];
$http = static function (string $method, string $path, array $post = []) use (&$cookieJar, $port): array {
    $ch = curl_init("http://127.0.0.1:{$port}{$path}");
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HEADER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
    ];
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = http_build_query($post);
    }
    if ($cookieJar !== []) {
        $pairs = [];
        foreach ($cookieJar as $k => $v) {
            $pairs[] = $k . '=' . $v;
        }
        $opts[CURLOPT_HTTPHEADER] = ['Cookie: ' . implode('; ', $pairs)];
    }
    curl_setopt_array($ch, $opts);
    $raw = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $split = strpos($raw, "\r\n\r\n");
    $head = $split === false ? $raw : substr($raw, 0, $split);
    $body = $split === false ? '' : substr($raw, $split + 4);
    foreach (preg_split('/\r\n/', $head) ?: [] as $line) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $line, $m)) {
            $cookieJar[trim($m[1])] = trim($m[2]);
        }
    }
    $loc = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $head, $m)) {
        $loc = trim($m[1]);
    }
    return ['code' => $code, 'body' => $body, 'location' => $loc];
};

$serverEnv = array_merge($_ENV, [
    'DB_HOST' => $dbHost,
    'DB_PORT' => $dbPort,
    'DB_USER' => $dbUser,
    'DB_PASS' => $dbPass,
    'DB_NAME' => $dbName,
    'SMOKE_ROOT' => $root,
]);
// Force sandbox semantics in the test DB regardless of its gateway row.
putenv('ADBOOSTER_FORCE_SANDBOX=1');
$serverEnv['ADBOOSTER_FORCE_SANDBOX'] = '1';

$proc = proc_open(
    [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $root, $router],
    [['pipe', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
    $pipes,
    $root,
    $serverEnv
);

try {
    $stmt = $pdo->prepare(
        "INSERT INTO users (full_name, email, password, status, role)
         VALUES (?, ?, ?, 'active', 'user')"
    );
    $stmt->execute([$fullName, $email, password_hash($password, PASSWORD_DEFAULT)]);
    $userId = (int)$pdo->lastInsertId();
    check('smoke user created', $userId > 0);

    // Wait for the server to accept connections.
    $up = false;
    for ($i = 0; $i < 30; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1);
        if ($s) {
            fclose($s);
            $up = true;
            break;
        }
        usleep(200000);
    }
    check('built-in server up', $up);
    if (!$up) {
        throw new RuntimeException('server did not start');
    }

    foreach (['/', '/login', '/register', '/cookie-policy', '/privacy', '/terms', '/about', '/jobs'] as $page) {
        $r = $http('GET', $page);
        check("GET {$page} renders (200, no fatal)", $r['code'] === 200 && !str_contains($r['body'], 'Fatal error'), 'HTTP ' . $r['code']);
    }

    $home = $http('GET', '/');
    check('homepage shows live network counter (no fabricated stats)', str_contains($home['body'], 'Ad networks via Zernio'));
    check('homepage has no invented success-rate/customer-count', !str_contains($home['body'], '45355') && !str_contains($home['body'], '>94%<'));

    foreach (['/server-tracking', '/google-business', '/team-manage', '/dashboard'] as $page) {
        $r = $http('GET', $page);
        check("GET {$page} redirects guests to login (302)", $r['code'] === 302 && str_contains($r['location'], 'login'), 'HTTP ' . $r['code'] . ' loc=' . $r['location']);
    }

    $loginPage = $http('GET', '/login');
    $csrf = '';
    if (preg_match('/name="csrf_token"\s+value="([^"]+)"/', $loginPage['body'], $m)) {
        $csrf = $m[1];
    }
    check('login page issues a CSRF token', $csrf !== '');

    $login = $http('POST', '/login', [
        'csrf_token' => $csrf,
        'email' => $email,
        'password' => $password,
    ]);
    check('POST /login succeeds and redirects to dashboard', $login['code'] === 302 && str_contains($login['location'], 'dashboard'), 'HTTP ' . $login['code']);

    $dash = $http('GET', '/dashboard');
    check('dashboard renders for the signed-in user', $dash['code'] === 200 && str_contains($dash['body'], $fullName), 'HTTP ' . $dash['code']);

    foreach (['/server-tracking', '/team-manage'] as $page) {
        $r = $http('GET', $page);
        check("GET {$page} renders when authenticated (200)", $r['code'] === 200, 'HTTP ' . $r['code']);
    }
} catch (Throwable $e) {
    check('http smoke completed without exceptions', false, $e->getMessage());
} finally {
    if (is_resource($proc)) {
        proc_terminate($proc);
        proc_close($proc);
    }
    @unlink($router);
    if ($userId > 0) {
        try {
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute([$userId]);
        } catch (Throwable $e) {
        }
    }
}

echo "\nResult: {$pass} passed, {$fail} failed.\n";
exit($fail > 0 ? 1 : 0);
