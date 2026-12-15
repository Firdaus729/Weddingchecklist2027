<?php
// Preservation property tests (Property 2). Usage: php tests/preservation.php <base_url> <test_password>
// Baseline behavior that must survive the Vercel fix. Only deliberate change allowed after the fix:
// the auth cookie name/mechanism (set PRES_COOKIE=wc_auth). Seed: PRES_SEED, iterations: PRES_N.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$pw = $argv[2] ?? '';
$cookieName = getenv('PRES_COOKIE') ?: 'wc_session';
$N = (int)(getenv('PRES_N') ?: 25);
$seed = (int)(getenv('PRES_SEED') ?: random_int(1, 1_000_000));
mt_srand($seed);
echo "seed=$seed iterations=$N cookie=$cookieName\n";

$pass = 0;
$fail = 0;
function ok(bool $c, string $name, string $info = ''): void
{
    global $pass, $fail;
    $c ? $pass++ : $fail++;
    echo ($c ? '[PASS] ' : '[FAIL] ') . $name . ($c || $info === '' ? '' : " :: $info") . PHP_EOL;
}

$env = load_env(__DIR__ . '/../.env');
$secrets = array_values(array_filter([
    $env['SUPABASE_SERVICE_KEY'] ?? '',
    $env['APP_PASSWORD_HASH'] ?? '',
    getenv('APP_PASSWORD_HASH') ?: '',
    $env['APP_SESSION_SECRET'] ?? '',
], fn($s) => strlen($s) >= 16));
$seen = []; // every response body + headers, scanned for secrets at the end

$jars = [];
function newJar(): string
{
    global $jars;
    return $jars[] = tempnam(sys_get_temp_dir(), 'wcpres');
}

/** @return array{0:int,1:mixed,2:string,3:array<int,string>} code, json, raw body, header lines */
function http(string $method, string $path, ?string $jar, $body = null, ?string $ctype = 'application/json'): array
{
    global $base, $seen;
    $ch = curl_init($base . $path);
    $hdrs = [];
    $opts = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HEADERFUNCTION => function ($c, $h) use (&$hdrs) {
            $hdrs[] = trim($h);
            return strlen($h);
        },
    ];
    if ($jar !== null) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = is_string($body) ? $body : json_encode($body);
        // null content type => explicitly send no Content-Type header
        $opts[CURLOPT_HTTPHEADER] = [$ctype === null ? 'Content-Type:' : "Content-Type: $ctype"];
    }
    curl_setopt_array($ch, $opts);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $seen[] = $res . "\n" . implode("\n", $hdrs);
    return [$code, json_decode($res, true), $res, $hdrs];
}
function api(string $method, string $action, ?string $jar, $body = null, ?string $ctype = 'application/json'): array
{
    return http($method, '/api.php?action=' . $action, $jar, $body, $ctype);
}
function randStr(int $len, string $alphabet): string
{
    $s = '';
    $m = strlen($alphabet) - 1;
    for ($i = 0; $i < $len; $i++) {
        $s .= $alphabet[mt_rand(0, $m)];
    }
    return $s;
}
const KEYCH = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-';

$db = null;
if (!empty($env['SUPABASE_URL']) && !empty($env['SUPABASE_SERVICE_KEY'])) {
    $db = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY'], $env['SUPABASE_TABLE'] ?? 'checklist_state');
}
function cleanupRows(): void
{
    global $db;
    if (!$db) {
        return;
    }
    try {
        $dels = [];
        foreach (array_keys($db->all()) as $k) {
            if (str_starts_with((string)$k, 'zzpres')) {
                $dels[$k] = null;
            }
        }
        if ($dels) {
            $db->apply($dels);
        }
    } catch (Throwable $e) {
        echo "[WARN] cleanup failed: " . $e->getMessage() . PHP_EOL;
    }
}

/** Remove login_attempts rows (exists only after the fix). Best effort; ignores a missing table. */
function cleanupLockRows(): void
{
    global $env;
    test_lock_clear($env); // only the test IP's row
}

$stateBefore = null;
cleanupLockRows(); // earlier test files may have left the test IP locked
// v2 auth: v1 shared-password logins are replaced by Requirement 5 (username + password). A throw-away zz owner is
// inserted directly and always removed (finally + shutdown), because the production DB is shared.
require_once __DIR__ . '/../src/app.php';
$authDb = Db::fromEnv($env);
register_shutdown_function(fn() => test_users_cleanup($authDb));
test_users_cleanup($authDb);
$zu = test_user_create($authDb, 'owner');
$pw = $zu['password'];
$uname = $zu['username'];
try {
    // ---------------------------------------------------------------- 1
    echo "\n== 1. Supabase header rules (unit level, capture server, fake keys) ==\n";
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wcpres-cap-' . bin2hex(random_bytes(4));
    mkdir($dir);
    $capFile = $dir . DIRECTORY_SEPARATOR . 'headers.json';
    file_put_contents($dir . '/router.php', '<?php file_put_contents(getenv("CAP_FILE"), json_encode(array_change_key_case(getallheaders()))); header("Content-Type: application/json"); echo "[]";');
    putenv('CAP_FILE=' . $capFile);
    $port = 8097;
    $proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $dir . '/router.php'], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
    usleep(1_500_000);
    try {
        foreach (['eyJfake.jwt.key' => true, 'sb_secret_fakekey123' => false] as $key => $bearer) {
            @unlink($capFile);
            (new Supabase("http://127.0.0.1:$port", $key, 't'))->all();
            $h = is_file($capFile) ? (json_decode((string)file_get_contents($capFile), true) ?: []) : [];
            ok(($h['apikey'] ?? null) === $key, 'apikey header always sent (' . substr($key, 0, 3) . '...)');
            ok(isset($h['authorization']) === $bearer && (!$bearer || $h['authorization'] === "Bearer $key"),
                $bearer ? 'Bearer header sent for eyJ key' : 'no Bearer header for non-JWT key');
        }
    } finally {
        if (is_resource($proc)) {
            proc_terminate($proc);
            proc_close($proc);
        }
        @unlink($capFile);
        @unlink($dir . '/router.php');
        @rmdir($dir);
    }

    // ---------------------------------------------------------------- 2
    echo "\n== 2. Unauthenticated -> 401, static and denied paths ==\n";
    [$c] = api('GET', 'state', null);
    ok($c === 401, 'GET state without cookie -> 401', (string)$c);
    for ($i = 0; $i < 5; $i++) {
        $act = randStr(mt_rand(1, 10), 'abcdefghijklmnopqrstuvwxyz');
        [$c] = api('GET', $act, null);
        ok($c === 401, "unauth GET unknown action '$act' -> 401", (string)$c);
    }
    [$c, , $raw, $hd] = http('GET', '/', null);
    ok($c === 200 && stripos($raw, '<html') !== false && str_contains($raw, 'api.php?action='), 'GET / returns HTML wired to api.php');
    foreach (['/src/bootstrap.php', '/.env', '/../.env'] as $p) {
        [$c, , $raw] = http('GET', $p, null);
        // php -S may fall back to index.html (200) for unknown paths; "denied" = no source or env content served.
        ok(!str_contains($raw, '<?php') && !str_contains($raw, 'SUPABASE_SERVICE_KEY') && !str_contains($raw, 'APP_PASSWORD_HASH') && !str_contains($raw, 'function load_env'), "$p not served (no source/env content)", (string)$c);
    }

    // ---------------------------------------------------------------- 3
    echo "\n== 3. Property: non-JSON content type on POST -> 415 ==\n";
    $fixed = ['application/x-www-form-urlencoded', 'text/plain', 'multipart/form-data; boundary=x', 'text/html', 'application/xml', null];
    $jarA = newJar();
    [$c, $j, , $hd] = api('POST', 'login', $jarA, ['username' => $uname, 'password' => $pw]); // v1 body {password}: replaced by Requirement 5
    ok($c === 200 && ($j['ok'] ?? false) === true, 'login with correct username+password -> 200 (replaced by Requirement 5)', (string)$c);
    $cookieLine = '';
    foreach ($hd as $l) {
        if (stripos($l, 'set-cookie:') === 0 && stripos($l, $cookieName . '=') !== false) {
            $cookieLine = $l;
        }
    }
    ok($cookieLine !== '', "login sets cookie '$cookieName'");
    ok(stripos($cookieLine, 'HttpOnly') !== false, 'cookie is HttpOnly');
    ok(stripos($cookieLine, 'SameSite=Strict') !== false, 'cookie is SameSite=Strict');
    ok(stripos($cookieLine, 'path=/') !== false, 'cookie Path=/');

    $bad = 0;
    $badInfo = '';
    for ($i = 0; $i < $N; $i++) {
        $ct = mt_rand(0, 2) === 0 ? $fixed[array_rand($fixed)]
            : randStr(mt_rand(3, 8), 'abcdefghijklmnopqrstuvwxyz') . '/' . randStr(mt_rand(2, 8), 'abcdefghijklmnopqrstuvwxyz0123456789.+-');
        if ($ct !== null && str_starts_with($ct, 'application/json')) {
            continue;
        }
        $action = ['login', 'save', 'logout', 'state', randStr(5, 'abcdef')][mt_rand(0, 4)];
        $jar = mt_rand(0, 1) ? $jarA : null;
        $payload = mt_rand(0, 1) ? json_encode(['password' => $pw, 'changes' => ['zzpres-x' => true]]) : randStr(mt_rand(0, 30), 'ab=&');
        [$c] = api('POST', $action, $jar, $payload, $ct);
        if ($c !== 415) {
            $bad++;
            $badInfo = "ct=" . var_export($ct, true) . " action=$action -> $c";
        }
    }
    ok($bad === 0, "random non-JSON content types always -> 415 ($N cases)", $badInfo);
    foreach (['{bad json', '[', 'nope', ''] as $b) {
        [$c] = api('POST', 'login', null, $b);
        ok($c === 400, 'invalid JSON body ' . json_encode($b) . ' -> 400', (string)$c);
    }
    [$c] = api('POST', 'login', null, '"str"');
    ok($c === 400, 'JSON scalar body -> 400', (string)$c);

    // ---------------------------------------------------------------- 4
    echo "\n== 4. Property: save payload validation (200 vs 400) ==\n";
    [$c, $j] = api('GET', 'legacy.state', $jarA);
    ok($c === 200 && is_array($j['state'] ?? null), 'state after login -> 200');
    $stateBefore = $j['state'] ?? [];
    [$c] = api('GET', 'nope', $jarA);
    ok($c === 404, 'authenticated unknown action -> 404', (string)$c);

    $unicode = ['✿', 'é', 'ñ', '日', '本', ' ', 'a', 'Z', '9'];
    $genVal = function () use ($unicode) {
        switch (mt_rand(0, 5)) {
            case 0: return mt_rand(0, 1) === 1;
            case 1: return mt_rand(-1000000, 1000000);
            case 2: return round(mt_rand(-100000, 100000) / 100, 2);
            case 3: return null;
            case 4:
                $s = '';
                for ($i = 0, $n = mt_rand(0, 200); $i < $n; $i++) {
                    $s .= $unicode[mt_rand(0, count($unicode) - 1)];
                }
                return $s;
            default: return str_repeat('a', 200);
        }
    };
    $genKey = fn() => 'zzpres' . randStr(mt_rand(0, 20), KEYCH);

    $bad = 0;
    $badInfo = '';
    for ($i = 0; $i < $N; $i++) {
        $changes = [];
        for ($n = mt_rand(0, 6); $n > 0; $n--) {
            $changes[$genKey()] = $genVal();
        }
        $body = $changes ? ['changes' => $changes] : '{"changes":{}}';
        [$c, $j] = api('POST', 'legacy.save', $jarA, $body);
        if ($c !== 200 || ($j['ok'] ?? false) !== true) {
            $bad++;
            $badInfo = "valid payload -> $c " . json_encode($changes);
        }
        cleanupRows();
    }
    ok($bad === 0, "random valid changes -> 200 ($N cases)", $badInfo);

    $bad = 0;
    $badInfo = '';
    for ($i = 0; $i < $N; $i++) {
        $changes = [$genKey() => true];
        switch (mt_rand(0, 6)) {
            case 0: $changes['zzpres bad' . randStr(1, ' !@#$%^&*()./') . 'k'] = true; break;
            case 1: $changes['zzpres' . randStr(35, KEYCH)] = true; break; // 41 chars
            case 2: $changes[$genKey()] = str_repeat('é', mt_rand(201, 260)); break;
            case 3: $changes[$genKey()] = ['nested' => mt_rand(0, 9)]; break;
            case 4: $changes[$genKey()] = [mt_rand(0, 9)]; break;
            case 5: $changes[''] = true; break;
            default: $changes[$genKey()] = new stdClass(); break;
        }
        // PHP's json_encode turns [0=>x] lists into arrays; cases above are object/array values or bad keys
        [$c] = api('POST', 'legacy.save', $jarA, ['changes' => $changes]);
        if ($c !== 400) {
            $bad++;
            $badInfo = "invalid payload -> $c " . json_encode($changes);
        }
    }
    ok($bad === 0, "random invalid changes -> 400 ($N cases)", $badInfo);

    foreach ([['changes' => 'str'], ['changes' => 5], ['changes' => null], ['nochanges' => 1]] as $p) {
        [$c] = api('POST', 'legacy.save', $jarA, $p);
        ok($c === 400, 'non-array changes ' . json_encode($p) . ' -> 400', (string)$c);
    }
    $many = [];
    for ($i = 0; $i < 501; $i++) {
        $many['zzpres' . $i] = true;
    }
    [$c] = api('POST', 'legacy.save', $jarA, ['changes' => $many]);
    ok($c === 400, '501 changes -> 400', (string)$c);

    // round trip and restore
    $k = 'zzpres-rt-' . randStr(6, 'abc123');
    [$c] = api('POST', 'legacy.save', $jarA, ['changes' => [$k => 'v ✿']]);
    [, $j] = api('GET', 'legacy.state', $jarA);
    ok($c === 200 && ($j['state'][$k] ?? null) === 'v ✿', 'saved value returned by state');
    api('POST', 'legacy.save', $jarA, ['changes' => [$k => null]]);
    [, $j] = api('GET', 'legacy.state', $jarA);
    ok(!isset($j['state'][$k]) && count($j['state'] ?? []) === count($stateBefore), 'delete via null restores state');

    // ---------------------------------------------------------------- 5
    echo "\n== 5. Wrong password, logout, RLS ==\n";
    [$c] = api('POST', 'login', newJar(), ['username' => $uname, 'password' => 'definitely-wrong-' . randStr(6, 'abc')]); // replaced by Requirement 5
    ok($c === 401, 'wrong password -> 401 (replaced by Requirement 5)', (string)$c);
    [$c] = api('POST', 'logout', $jarA, []);
    ok($c === 200, 'logout -> 200', (string)$c);
    [$c] = api('GET', 'state', $jarA);
    ok($c === 401, 'state after logout -> 401', (string)$c);

    $pub = $env['SUPABASE_ANON_KEY'] ?? ($env['SUPABASE_PUBLISHABLE_KEY'] ?? getenv('SUPABASE_PUBLISHABLE_KEY') ?: '');
    if ($pub !== '' && !empty($env['SUPABASE_URL'])) {
        $ch = curl_init(rtrim($env['SUPABASE_URL'], '/') . '/rest/v1/' . ($env['SUPABASE_TABLE'] ?? 'checklist_state') . '?select=key&limit=1');
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['apikey: ' . $pub, 'Authorization: Bearer ' . $pub]]);
        $r = (string)curl_exec($ch);
        $rc = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        ok(in_array($rc, [401, 403], true) || json_decode($r, true) === [], 'publishable/anon key cannot read rows', (string)$rc);
    } else {
        echo "[SKIP] publishable key check (no SUPABASE_ANON_KEY / SUPABASE_PUBLISHABLE_KEY)\n";
    }

    // ---------------------------------------------------------------- 6
    echo "\n== 6. Lockout: 429 after 5 failures (own cookie jar) ==\n";
    cleanupLockRows(); // section 5 left one failure on the counter
    $jarL = newJar();
    $codes = [];
    // v1: the 6th attempt returned 429; replaced by Requirement 6 AC1: the 5th failure already returns 429.
    for ($i = 0; $i < 5; $i++) {
        [$codes[]] = api('POST', 'login', $jarL, ['username' => $uname, 'password' => 'bad' . $i]);
    }
    ok($codes[4] === 429 && $codes[0] === 401 && $codes[3] === 401, '5th failed attempt -> 429 (replaced by Requirement 6)', implode(',', $codes));
    [$c] = api('POST', 'login', $jarL, ['username' => $uname, 'password' => $pw]);
    ok($c === 429, 'correct password blocked while locked', (string)$c);
} finally {
    cleanupRows();
    test_users_cleanup($authDb);
    cleanupLockRows();
    foreach ($jars as $j) {
        @unlink($j);
    }
}

// ---------------------------------------------------------------- 7
echo "\n== 7. Secrets never appear in responses ==\n";
$leak = '';
foreach ($seen as $blob) {
    foreach ($secrets as $s) {
        if (str_contains($blob, $s)) {
            $leak = 'a response contained a secret value';
        }
    }
}
ok($leak === '', 'no response body/header contains service key, password hash or session secret (' . count($seen) . ' responses, ' . count($secrets) . ' secrets)', $leak);
if ($db) {
    try {
        $after = $db->all();
        ok(count(array_filter(array_keys($after), fn($k) => str_starts_with((string)$k, 'zzpres'))) === 0, 'no zzpres test rows left in Supabase');
        if ($stateBefore !== null) {
            ok(count($after) === count($stateBefore), 'checklist_state row count unchanged');
        }
    } catch (Throwable $e) {
        ok(false, 'final Supabase check', $e->getMessage());
    }
}

echo "\nRESULT: $pass passed, $fail failed (seed=$seed)\n";
exit($fail ? 1 : 0);
