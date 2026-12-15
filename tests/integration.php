<?php
// Integration tests for the stateless cookie + Supabase lockout mechanism.
// Usage: php tests/integration.php <base_url> <test_password>
// Needs env APP_SESSION_SECRET and APP_PASSWORD_HASH (same values the main test server uses).
// Extra throw-away servers (no .env, controlled env) are started with proc_open and always stopped.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/app.php';
require __DIR__ . '/lib.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$pw = $argv[2] ?? '';
$secret = getenv('APP_SESSION_SECRET') ?: '';
$pwHash = getenv('APP_PASSWORD_HASH') ?: ''; // only used by action=bootstrap now (Requirement 5)
$seed = (int)(getenv('UNIT_SEED') ?: random_int(1, 1_000_000));
mt_srand($seed);
echo "seed=$seed\n";

$pass = 0;
$fail = 0;
function ok(bool $c, string $name, string $info = ''): void
{
    global $pass, $fail;
    $c ? $pass++ : $fail++;
    echo ($c ? '[PASS] ' : '[FAIL] ') . $name . ($c || $info === '' ? '' : " :: $info") . PHP_EOL;
}

/** @return array{0:int,1:mixed,2:string,3:array<int,string>} */
function req(string $base, string $method, string $action, $body = null, ?string $cookie = null): array
{
    $ch = curl_init("$base/api.php?action=$action");
    $hdrs = [];
    $h = [];
    $o = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$hdrs) {
            $hdrs[] = trim($l);
            return strlen($l);
        },
    ];
    if ($body !== null) {
        $o[CURLOPT_POSTFIELDS] = is_string($body) ? $body : json_encode($body);
        $h[] = 'Content-Type: application/json';
    }
    if ($cookie !== null) {
        $o[CURLOPT_COOKIE] = AUTH_COOKIE . '=' . $cookie; // explicit cookie, no jar
    }
    $o[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $o);
    $res = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($res, true), $res, $hdrs];
}

function cookie_from(array $hdrs): string
{
    foreach ($hdrs as $l) {
        if (preg_match('/^set-cookie:\s*' . AUTH_COOKIE . '=([^;]*)/i', $l, $m)) {
            return urldecode($m[1]);
        }
    }
    return '';
}

/** Start a throw-away server running src/ copied to a temp dir WITHOUT .env. */
function start_server(int $port, array $env): array
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wcint-' . bin2hex(random_bytes(4));
    mkdir($dir . '/src', 0777, true);
    foreach (['app.php', 'bootstrap.php', 'db.php', 'repo.php', 'seed_data.php'] as $f) {
        copy(__DIR__ . '/../src/' . $f, "$dir/src/$f");
    }
    file_put_contents("$dir/router.php", '<?php require_once __DIR__ . "/src/app.php";' .
        'if (parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH) === "/api.php") { handle_request(); return true; }' .
        'http_response_code(404); echo "nf"; return true;');
    $childEnv = [];
    foreach (getenv() as $k => $v) {
        if (!preg_match('/^(SUPABASE_|APP_)/', (string)$k)) {
            $childEnv[$k] = $v;
        }
    }
    $log = "$dir/server.log";
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", "$dir/router.php"],
        [['pipe', 'r'], ['file', $log, 'w'], ['file', $log, 'a']], $pipes, $dir, array_merge($childEnv, $env));
    for ($i = 0; $i < 50; $i++) {
        $s = @fsockopen('127.0.0.1', $port, $en, $es, 0.2);
        if ($s) {
            fclose($s);
            break;
        }
        usleep(100_000);
    }
    return ['proc' => $proc, 'dir' => $dir, 'base' => "http://127.0.0.1:$port"];
}

function stop_server(array $s): void
{
    if (is_resource($s['proc'])) {
        proc_terminate($s['proc']);
        proc_close($s['proc']);
    }
    foreach (['src/app.php', 'src/bootstrap.php', 'src/db.php', 'src/repo.php', 'src/seed_data.php', 'router.php', 'server.log'] as $f) {
        @unlink($s['dir'] . '/' . $f);
    }
    @rmdir($s['dir'] . '/src');
    @rmdir($s['dir']);
}

$env = load_env(__DIR__ . '/../.env');
$lockHash = test_lock_hash($env);
$db = new Supabase($env['SUPABASE_URL'] ?? '', $env['SUPABASE_SERVICE_KEY'] ?? '');
$servers = [];
if ($secret === '' || $lockHash === '') {
    echo "[FAIL] APP_SESSION_SECRET must be set in the environment\n";
    exit(1);
}
test_lock_clear($env);
// v2 auth: throw-away zz owner inserted directly; removed in finally and on shutdown (shared prod DB).
$adb = Db::fromEnv($env);
register_shutdown_function(fn() => test_users_cleanup($adb));
test_users_cleanup($adb);
$zu = test_user_create($adb, 'owner');
$pw = $zu['password']; // $argv[2] (legacy password) is no longer used for login (replaced by Requirement 5)
$uname = $zu['username'];
$login = fn(string $p) => ['username' => $uname, 'password' => $p];

try {
    echo "\n== 1. Cookie checks over HTTP (main server) ==\n";
    [$c, $j, , $h] = req($base, 'POST', 'login', $login($pw));
    $cookie = cookie_from($h);
    ok($c === 200 && $cookie !== '', 'login returns wc_auth cookie', (string)$c);
    [$c] = req($base, 'GET', 'state', null, $cookie);
    ok($c === 200, 'valid cookie -> state 200', (string)$c);
    $zrow = repo_user_by_id($adb, $zu['id']);
    $own = auth_sign($secret, $zrow, time()); // v1: auth_sign($secret, $pwHash, ...); replaced by Requirement 5
    [$c] = req($base, 'GET', 'state', null, $own);
    ok($c === 200, 'cookie signed by the test with the shared secret -> 200', (string)$c);
    [$c] = req($base, 'GET', 'state', null, 'x' . substr($own, 1));
    ok($c === 401, 'tampered payload -> 401', (string)$c);
    $dot = strpos($own, '.');
    $t = $own;
    $t[$dot + 3] = $t[$dot + 3] === 'A' ? 'B' : 'A';
    [$c] = req($base, 'GET', 'state', null, $t);
    ok($c === 401, 'tampered signature -> 401', (string)$c);
    [$c] = req($base, 'GET', 'state', null, auth_sign($secret, $zrow, time() - 100000, 10));
    ok($c === 401, 'expired cookie -> 401', (string)$c);
    [$c] = req($base, 'GET', 'state', null, substr($own, 0, $dot));
    ok($c === 401, 'unsigned cookie -> 401', (string)$c);
    [$c] = req($base, 'GET', 'state', null, 'garbage..');
    ok($c === 401, 'malformed cookie -> 401', (string)$c);
    // Replaced by Requirement 5: the password-fingerprint check became DB-backed checks (pwc, active, user exists).
    [$c] = req($base, 'GET', 'state', null, auth_sign($secret, $zrow, time(), AUTH_LIFETIME, 0));
    ok($c === 401, 'cookie with stale pwc (older than pw_changed_at) -> 401 (replaced by Requirement 5)', (string)$c);
    [$c] = req($base, 'GET', 'state', null, auth_sign($secret, array_merge($zrow, ['id' => '99999999-9999-4999-8999-999999999999']), time()));
    ok($c === 401, 'validly signed cookie for a non-existent user -> 401 (Requirement 5)', (string)$c);
    $adb->patch('users', 'id=eq.' . $zu['id'], ['pw_changed_at' => gmdate('c', time() + 3600)]);
    [$c] = req($base, 'GET', 'state', null, $own);
    ok($c === 401, 'password changed after the cookie was issued -> old cookie 401 (replaced by Requirement 5)', (string)$c);
    $adb->patch('users', 'id=eq.' . $zu['id'], ['pw_changed_at' => $zrow['pw_changed_at'], 'active' => false]);
    [$c] = req($base, 'GET', 'state', null, $own);
    ok($c === 401, 'deactivated user -> cookie 401 (Requirement 5)', (string)$c);
    [$c] = req($base, 'POST', 'login', $login($pw));
    ok($c === 401, 'deactivated user cannot log in -> 401 (Requirement 5)', (string)$c);
    $adb->patch('users', 'id=eq.' . $zu['id'], ['active' => true]);
    test_lock_clear($env);
    [$c] = req($base, 'GET', 'state', null, $own);
    ok($c === 200, 'reactivated user with matching pwc -> cookie accepted again', (string)$c);

    echo "\n== 2. Property over HTTP: mutated cookies -> 401, past exp -> 401, future exp -> 200 ==\n";
    $alpha = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    $dec = fn(string $c) => (count($x = explode('.', $c)) === 2) ? [b64url_decode($x[0]), b64url_decode($x[1])] : null;
    $bad = 0;
    $info = '';
    $n = 0;
    for ($i = 0; $i < 20; $i++) {
        $m = $own;
        $pos = mt_rand(0, strlen($m) - 1);
        $m[$pos] = $alpha[mt_rand(0, strlen($alpha) - 1)];
        if ($m === $own || ($dec($m) !== null && $dec($m) === $dec($own))) {
            continue; // same cookie after base64 decoding
        }
        $n++;
        [$c] = req($base, 'GET', 'state', null, $m);
        if ($c !== 401) {
            $bad++;
            $info = "pos=$pos -> $c";
        }
    }
    ok($bad === 0, "random character mutations always -> 401 ($n cases)", $info);
    $bad = 0;
    $info = '';
    for ($i = 0; $i < 8; $i++) {
        $past = -mt_rand(0, 10_000_000);
        [$c] = req($base, 'GET', 'state', null, auth_sign($secret, $zrow, time(), $past - 5));
        [$f] = req($base, 'GET', 'state', null, auth_sign($secret, $zrow, time(), mt_rand(60, 10_000_000)));
        if ($c !== 401 || $f !== 200) {
            $bad++;
            $info = "past=$past -> $c, future -> $f";
        }
    }
    ok($bad === 0, 'random past exp -> 401 and future exp -> 200 (8 cases)', $info);

    echo "\n== 3. Lockout counter (direct DB checks, test IP row only) ==\n";
    test_lock_clear($env);
    req($base, 'POST', 'login', $login('bad1'));
    req($base, 'POST', 'login', $login('bad2'));
    $row = $db->lockGet($lockHash);
    ok((int)($row['fails'] ?? -1) === 2, 'counter increments per failure (2 failures -> fails=2)', json_encode($row));
    req($base, 'POST', 'login', $login('bad3'));
    req($base, 'POST', 'login', $login('bad4'));
    ok((int)($db->lockGet($lockHash)['fails'] ?? -1) === 4, '4 failures -> fails=4, not locked');
    [$c, , , $h] = req($base, 'POST', 'login', $login($pw));
    ok($c === 200, 'correct password with 4 prior failures -> 200', (string)$c);
    ok($db->lockGet($lockHash) === null, 'success resets (deletes) the counter row');
    [$c] = req($base, 'POST', 'login', $login('bad-after-reset'));
    ok($c === 401, 'first failure after reset -> 401, not 429', (string)$c);
    ok((int)($db->lockGet($lockHash)['fails'] ?? -1) === 1, 'counter restarted at 1');
    // v1: the 5th failure returned 401 and the 6th 429; replaced by Requirement 6 AC1: the 5th failure returns 429.
    $codes = [];
    for ($i = 0; $i < 3; $i++) {
        [$codes[]] = req($base, 'POST', 'login', $login('bad-lock' . $i));
    }
    [$c5, $j5, , $h5] = req($base, 'POST', 'login', $login('bad-lock-5th'));
    $row = $db->lockGet($lockHash);
    $retryHdr = '';
    foreach ($h5 as $l) {
        if (stripos($l, 'retry-after:') === 0) {
            $retryHdr = trim(substr($l, 12));
        }
    }
    ok($codes === [401, 401, 401] && $c5 === 429 && ($j5['retry_after'] ?? 0) === 300 && $retryHdr === '300'
        && !empty($row['lock_until']) && strtotime((string)$row['lock_until']) > time()
        && (int)$row['fails'] === 0, '5th failure sets lock_until, resets fails and returns 429 + Retry-After (replaced by Requirement 6)', json_encode([$codes, $c5, $retryHdr, $row]));
    [$c] = req($base, 'POST', 'login', $login('bad-locked'));
    ok($c === 429, 'locked -> 429 (new connection, no cookie jar)', (string)$c);
    [$c] = req($base, 'POST', 'login', $login($pw));
    ok($c === 429, 'correct password blocked while locked', (string)$c);
    test_lock_clear($env);

    echo "\n== 4. Fail closed (503) and config errors on throw-away servers ==\n";
    $servers[] = $s503 = start_server(8098, [
        'SUPABASE_URL' => 'http://127.0.0.1:9', 'SUPABASE_SERVICE_KEY' => 'fake-service-key-xyz',
        'APP_PASSWORD_HASH' => $pwHash, 'APP_SESSION_SECRET' => $secret,
    ]);
    [$c, , $raw] = req($s503['base'], 'POST', 'login', $login($pw));
    ok($c === 503, 'counter call fails -> login (correct password) -> 503', "$c $raw");
    [$c] = req($s503['base'], 'POST', 'login', $login('wrong'));
    ok($c === 503, 'counter call fails -> login (wrong password) -> 503', (string)$c);
    [$c] = req($s503['base'], 'GET', 'state');
    ok($c === 401, 'counter failure does not affect unauthenticated state -> 401', (string)$c);
    [$c] = req($s503['base'], 'GET', 'state', null, $cookie);
    // v1: 502 (cookie needed no DB, then state failed). Replaced by Requirement 5: the user is loaded from the DB
    // on every request, so an unreachable DB makes authentication itself fail closed with 503.
    ok($c === 503, 'control: validly signed cookie but DB unreachable -> 503 fail closed (replaced by Requirement 5)', (string)$c);
    // v1 check "changing APP_PASSWORD_HASH invalidates an existing cookie" is replaced by the pwc/active DB checks in section 1 (Requirement 5).

    echo "\n-- missing / invalid config lists names only --\n";
    $servers[] = $sMiss = start_server(8095, ['SUPABASE_URL' => 'http://missing-sentinel-value.invalid']);
    [$c, $j, $raw] = req($sMiss['base'], 'GET', 'state');
    ok($c === 500 && ($j['error'] ?? '') === 'Server not configured', 'missing config -> 500 Server not configured', "$c $raw");
    ok(($j['missing'] ?? []) === ['SUPABASE_SERVICE_KEY', 'APP_SESSION_SECRET'], 'missing list holds the absent variable names (APP_PASSWORD_HASH no longer required: Requirement 5)', $raw);
    ok(!str_contains($raw, 'missing-sentinel-value'), 'present values are not echoed');
    $servers[] = $sShort = start_server(8094, [
        'SUPABASE_URL' => 'http://127.0.0.1:9', 'SUPABASE_SERVICE_KEY' => 'fake-service-key-xyz',
        'APP_PASSWORD_HASH' => $pwHash, 'APP_SESSION_SECRET' => 'short-secret-sentinel',
    ]);
    [$c, $j, $raw] = req($sShort['base'], 'GET', 'state');
    ok($c === 500 && ($j['invalid'] ?? []) === ['APP_SESSION_SECRET'], 'too-short APP_SESSION_SECRET -> 500 invalid name', "$c $raw");
    ok(!str_contains($raw, 'short-secret-sentinel') && !str_contains($raw, 'fake-service-key-xyz') && !str_contains($raw, $pwHash), 'no secret value in the error body');
} finally {
    foreach ($servers as $s) {
        stop_server($s);
    }
    test_users_cleanup($adb);
    test_lock_clear($env);
}

echo "\nRESULT: $pass passed, $fail failed (seed=$seed)\n";
exit($fail ? 1 : 0);
