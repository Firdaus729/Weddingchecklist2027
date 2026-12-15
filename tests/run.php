<?php
// End-to-end tests. Usage: php tests/run.php <base_url> <test_password>
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/lib.php';
require_once __DIR__ . '/../src/app.php';

$base = $argv[1] ?? 'http://127.0.0.1:8099';
$pw = $argv[2] ?? '';
$pass = 0;
$fail = 0;
$testStart = time() - 5;
function ok(bool $c, string $name, string $info = ''): void
{
    global $pass, $fail;
    $c ? $pass++ : $fail++;
    echo ($c ? '[PASS] ' : '[FAIL] ') . $name . ($c || $info === '' ? '' : " :: $info") . PHP_EOL;
}

$jar = tempnam(sys_get_temp_dir(), 'wcjar');
function http(string $method, string $action, $body = null, string $ctype = 'application/json', bool $cookies = true): array
{
    global $base, $jar;
    $ch = curl_init("$base/api.php?action=$action");
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30];
    if ($cookies) {
        $opts[CURLOPT_COOKIEJAR] = $jar;
        $opts[CURLOPT_COOKIEFILE] = $jar;
    }
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = is_string($body) ? $body : json_encode($body);
        $opts[CURLOPT_HTTPHEADER] = ["Content-Type: $ctype"];
    }
    curl_setopt_array($ch, $opts);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$code, json_decode($res, true), $res];
}

echo "== 1. Database (direct, service key) ==\n";
$env = load_env(__DIR__ . '/../.env');
ok(str_starts_with($env['SUPABASE_URL'] ?? '', 'https://'), '.env SUPABASE_URL is https');
ok(strlen($env['SUPABASE_SERVICE_KEY'] ?? '') > 20, '.env SUPABASE_SERVICE_KEY present');
ok(str_starts_with($env['APP_PASSWORD_HASH'] ?? '', '$2y$') || str_starts_with($env['APP_PASSWORD_HASH'] ?? '', '$argon'), '.env APP_PASSWORD_HASH looks like a password_hash()');
$db = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY'], $env['SUPABASE_TABLE'] ?? 'checklist_state');
try {
    $before = $db->all();
    ok(true, 'Table readable', '');
    echo "       rows currently in table: " . count($before) . PHP_EOL;
    $db->apply(['zztest-a' => true, 'zztest-b' => '123.5', 'zztest-c' => 'Teks ✿ ujian']);
    $s = $db->all();
    ok(($s['zztest-a'] ?? null) === true, 'Write+read bool');
    ok(($s['zztest-b'] ?? null) === '123.5', 'Write+read numeric string');
    ok(($s['zztest-c'] ?? null) === 'Teks ✿ ujian', 'Write+read unicode');
    $db->apply(['zztest-a' => false]);
    ok(($db->all()['zztest-a'] ?? null) === false, 'Upsert overwrites existing key');
    $db->apply(['zztest-a' => null, 'zztest-b' => null, 'zztest-c' => null]);
    $s = $db->all();
    ok(!isset($s['zztest-a']) && !isset($s['zztest-b']) && !isset($s['zztest-c']), 'Delete removes keys');
    ok(count($s) === count($before), 'Row count back to original');
} catch (Throwable $e) {
    ok(false, 'Database access', $e->getMessage() . ' (see PHP error log above)');
}

// Anon key check (RLS): only if SUPABASE_ANON_KEY is provided
if (!empty($env['SUPABASE_ANON_KEY'])) {
    $ch = curl_init(rtrim($env['SUPABASE_URL'], '/') . '/rest/v1/' . ($env['SUPABASE_TABLE'] ?? 'checklist_state') . '?select=key&limit=1');
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['apikey: ' . $env['SUPABASE_ANON_KEY'], 'Authorization: Bearer ' . $env['SUPABASE_ANON_KEY']]]);
    $body = (string)curl_exec($ch);
    $rc = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $r = json_decode($body, true);
    ok($r === [] || $rc === 401 || $rc === 403, 'RLS: anon key sees no rows (empty or 401/403 denied)', $rc . ' ' . json_encode($r));
}

test_lock_clear($env); // start from a clean lockout row for the test IP
// v2 auth: log in with a throw-away zz owner row (inserted directly); always removed on exit (shared prod DB).
$authDb = Db::fromEnv($env);
register_shutdown_function(fn() => test_users_cleanup($authDb));
test_users_cleanup($authDb);
// APP_PASSWORD_HASH's password ($pw from argv) is now only meaningful for action=bootstrap (replaced by Requirement 5).
$u = test_user_create($authDb, 'owner');
$legacyPw = $pw;
$pw = $u['password']; // from here on $pw is the zz owner's password
echo "\n== 2. API over HTTP ($base) ==\n";
[$c, $j, $raw] = http('GET', 'state', null, '', false);
ok($c === 401, 'state without login -> 401', "$c $raw");
[$c] = http('POST', 'save', ['changes' => ['x' => true]], 'application/json', false);
ok($c === 401, 'save without login -> 401', (string)$c);
[$c] = http('POST', 'login', 'password=x', 'application/x-www-form-urlencoded');
ok($c === 415, 'form-encoded POST rejected (CSRF guard) -> 415', (string)$c);
[$c] = http('POST', 'login', '{bad json');
ok($c === 400, 'bad JSON -> 400', (string)$c);
// v1 body {password} replaced by Requirement 5: login takes {username, password}.
[$c, $j, $raw401] = http('POST', 'login', ['username' => $u['username'], 'password' => 'wrong-password']);
ok($c === 401, 'wrong password -> 401 (replaced by Requirement 5)', (string)$c);
[$c, , $rawUnknown] = http('POST', 'login', ['username' => 'zz_nobody_' . bin2hex(random_bytes(3)), 'password' => 'wrong-password']);
ok($c === 401 && $rawUnknown === $raw401, 'unknown username -> identical 401 body (Requirement 5)', "$c $rawUnknown vs $raw401");
[$c] = http('POST', 'login', ['password' => $pw]);
ok($c === 401, 'v1 body {password} only (no username) -> 401 (replaced by Requirement 5)', (string)$c);
[$c, $j] = http('POST', 'login', ['username' => $u['username'], 'password' => $pw]);
ok($c === 200 && ($j['ok'] ?? false) && ($j['user']['username'] ?? '') === $u['username'], 'correct username+password -> 200 with user (replaced by Requirement 5)', (string)$c);
[$c, $j] = http('GET', 'me');
ok($c === 200 && ($j['user']['role'] ?? '') === 'owner', 'me after login -> 200 owner (Requirement 5)', (string)$c);
[$c, $j] = http('POST', 'bootstrap', ['legacy_password' => $legacyPw, 'owners' => [
    ['username' => 'zz_boot_a', 'display_name' => 'A', 'password' => 'abcdefghijkl1'],
    ['username' => 'zz_boot_b', 'display_name' => 'B', 'password' => 'abcdefghijkl2']]], 'application/json', false);
ok($c === 409 && ($j['error'] ?? '') === 'already_set_up', 'bootstrap while a user exists -> 409 already_set_up (Requirement 5)', "$c " . json_encode($j));
// v1 behaviour now lives under legacy.state / legacy.save; replaced by Requirements 4.4-4.7 and 8.1 (state, settings.save) until task 11 removes it.
[$c, $j] = http('GET', 'legacy.state');
ok($c === 200 && is_array($j['state'] ?? null), 'state after login -> 200 with state', (string)$c);
$orig = $j['state'] ?? [];
[$c, $j] = http('POST', 'legacy.save', ['changes' => ['zzapi-1' => true, 'zzapi-2' => '450']]);
ok($c === 200 && ($j['ok'] ?? false), 'save changes -> 200', (string)$c);
[, $j] = http('GET', 'legacy.state');
ok(($j['state']['zzapi-1'] ?? null) === true && ($j['state']['zzapi-2'] ?? null) === '450', 'saved values come back from state');
[$c] = http('POST', 'legacy.save', ['changes' => ['bad key!' => true]]);
ok($c === 400, 'invalid key rejected -> 400', (string)$c);
[$c] = http('POST', 'legacy.save', ['changes' => ['k' => str_repeat('a', 201)]]);
ok($c === 400, 'over-long value rejected -> 400', (string)$c);
[$c] = http('POST', 'legacy.save', ['changes' => ['k' => ['nested' => 1]]]);
ok($c === 400, 'array value rejected -> 400', (string)$c);
[$c] = http('POST', 'legacy.save', ['changes' => ['zzapi-1' => null, 'zzapi-2' => null]]);
ok($c === 200, 'delete via null -> 200', (string)$c);
[, $j] = http('GET', 'legacy.state');
ok(is_array($j['state'] ?? null) && !isset($j['state']['zzapi-1']) && count($j['state']) === count($orig), 'test keys cleaned up, state unchanged');
[$c] = http('GET', 'nope');
ok($c === 404, 'unknown action -> 404', (string)$c);
[$c] = http('POST', 'logout', []);
ok($c === 200, 'logout -> 200', (string)$c);
[$c] = http('GET', 'state');
ok($c === 401, 'state after logout -> 401', (string)$c);

echo "\n== EXPLORATION (bug condition): stateless auth cookie + config ==\n";
// Expected to FAIL on unfixed code (session cookie, no vercel config).
$ch = curl_init("$base/api.php?action=login");
curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
    CURLOPT_POSTFIELDS => json_encode(['username' => $u['username'], 'password' => $pw]), // v1 body {password} replaced by Requirement 5
    CURLOPT_HTTPHEADER => ['Content-Type: application/json']]);
$resp = (string)curl_exec($ch);
$hdrs = substr($resp, 0, (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE));
preg_match_all('/^set-cookie:\s*([^=;\s]+)=([^;\r\n]*)/mi', $hdrs, $cm);
$cookieNames = $cm[1] ?? [];
ok(in_array('wc_auth', $cookieNames, true), 'login sets signed stateless cookie wc_auth', 'cookies set: ' . implode(',', $cookieNames));
$wcVal = $cm[2][array_search('wc_auth', $cookieNames, true)] ?? '';
ok($wcVal !== '' && substr_count($wcVal, '.') === 1, 'wc_auth value is payload.signature', 'value shape: ' . ($wcVal === '' ? '(none)' : 'unexpected'));
$root = dirname(__DIR__);
$vj = is_file("$root/vercel.json") ? (string)file_get_contents("$root/vercel.json") : '';
$vjd = json_decode($vj, true);
ok($vj !== '' && ($vjd['functions']['api/*.php']['runtime'] ?? null) === 'vercel-php@0.9.0', 'vercel.json configures vercel-php@0.9.0 for api/*.php', $vj === '' ? 'vercel.json missing' : 'runtime not configured');
ok(is_file("$root/api/index.php"), 'api/index.php exists', 'missing');

echo "\n== 3. Brute-force lock ==\n";
@unlink($jar);
$codes = [];
// v1: 6th attempt returned 429; replaced by Requirement 6 AC1: the 5th failure already returns 429.
for ($i = 0; $i < 5; $i++) {
    [$codes[]] = http('POST', 'login', ['username' => $u['username'], 'password' => 'bad' . $i]);
}
ok($codes === [401, 401, 401, 401, 429], '5th failed attempt -> 429 (replaced by Requirement 6)', implode(',', $codes));
[$c] = http('POST', 'login', ['username' => $u['username'], 'password' => $pw]);
ok($c === 429, 'even correct password blocked while locked', (string)$c);

echo "\n== EXPLORATION (bug condition): lockout survives a fresh cookie jar ==\n";
// Expected to FAIL on unfixed code (counter lives in the session). Cleans up login_attempts rows it creates.
$freshJar = tempnam(sys_get_temp_dir(), 'wcjar');
$saveJar = $jar;
$jar = $freshJar;
[$c] = http('POST', 'login', ['username' => $u['username'], 'password' => 'bad-fresh-jar']);
ok($c === 429, 'after 5 failures, a fresh cookie jar still gets 429', (string)$c);
$jar = $saveJar;
@unlink($freshJar);
// Cleanup: delete only the login_attempts row of the test IP.
test_lock_clear($env);

echo "\n== 4. Static page ==\n";
$ch = curl_init("$base/");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$html = (string)curl_exec($ch);
ok(str_contains($html, 'Husna') && str_contains($html, 'api.php?action='), 'index.html served and wired to API');
ok(!str_contains($html, $env['SUPABASE_SERVICE_KEY']), 'service key not exposed in page');
$ch = curl_init("$base/../.env");
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
$e = (string)curl_exec($ch);
ok(!str_contains($e, 'SUPABASE_SERVICE_KEY'), '.env not reachable over HTTP');

@unlink($jar);
echo "\nRESULT: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
