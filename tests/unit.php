<?php
// Unit + property tests (no server, no network): cookie sign/verify, load_env precedence, client_ip.
// Usage: php tests/unit.php   (PBT seed: UNIT_SEED, cases: UNIT_N)
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/app.php';

$seed = (int)(getenv('UNIT_SEED') ?: random_int(1, 1_000_000));
$N = (int)(getenv('UNIT_N') ?: 300);
mt_srand($seed);
echo "seed=$seed cases=$N\n";

$pass = 0;
$fail = 0;
function ok(bool $c, string $name, string $info = ''): void
{
    global $pass, $fail;
    $c ? $pass++ : $fail++;
    echo ($c ? '[PASS] ' : '[FAIL] ') . $name . ($c || $info === '' ? '' : " :: $info") . PHP_EOL;
}

$secret = str_repeat('s3cr3t', 11);
$hash = password_hash('pw', PASSWORD_DEFAULT);
$now = 1_800_000_000;

echo "\n== 1. Cookie sign/verify ==\n";
$good = auth_sign($secret, $hash, $now);
ok(substr_count($good, '.') === 1, 'cookie has payload.signature shape');
ok(auth_verify($good, $secret, $hash, $now + 10), 'valid cookie accepted');
ok(auth_verify($good, $secret, $hash, $now + AUTH_LIFETIME - 1), 'valid cookie accepted just before expiry');
ok(!auth_verify($good, $secret, $hash, $now + AUTH_LIFETIME), 'expired cookie rejected (exp == now)');
ok(!auth_verify($good, $secret, $hash, $now + AUTH_LIFETIME + 5000), 'expired cookie rejected (past exp)');

[$p, $s] = explode('.', $good);
$payload = (string)b64url_decode($p);
$forged = json_decode($payload, true);
$forged['exp'] += 99999;
ok(!auth_verify(b64url_encode(json_encode($forged)) . '.' . $s, $secret, $hash, $now), 'tampered payload rejected');
$sigBytes = (string)b64url_decode($s);
$sigBytes[0] = chr(ord($sigBytes[0]) ^ 1);
ok(!auth_verify($p . '.' . b64url_encode($sigBytes), $secret, $hash, $now), 'tampered signature rejected');
ok(!auth_verify($p, $secret, $hash, $now), 'unsigned cookie (payload only) rejected');
ok(!auth_verify($p . '.', $secret, $hash, $now), 'empty signature rejected');
ok(!auth_verify(b64url_encode('{"alg":"none","exp":' . ($now + 999) . ',"v":"x"}') . '.', $secret, $hash, $now), 'alg-none style cookie rejected');
foreach (['', '.', 'a.b.c', '!!.!!', 'abc', str_repeat('A', 500), "\0.\0", $p . '.' . $s . '.' . $s] as $m) {
    ok(!auth_verify($m, $secret, $hash, $now), 'malformed cookie rejected: ' . json_encode(strlen($m) > 20 ? substr($m, 0, 20) . '...' : $m));
}
// Correctly signed but unusable payloads
foreach (['not json', '[]', '{"exp":"x","v":"y"}', '{"exp":' . ($now + 99) . '}'] as $bad) {
    $c = b64url_encode($bad) . '.' . b64url_encode(hash_hmac('sha256', $bad, $secret, true));
    ok(!auth_verify($c, $secret, $hash, $now), 'signed but invalid payload rejected: ' . $bad);
}
ok(!auth_verify($good, $secret, password_hash('other', PASSWORD_DEFAULT), $now), 'wrong password fingerprint rejected (password changed)');
ok(!auth_verify($good, $secret . 'x', $hash, $now), 'wrong secret rejected');
ok(auth_fingerprint('a', $secret) !== auth_fingerprint('b', $secret), 'fingerprint differs per password hash');
ok(strlen($good) < 4096 && strpos($good, $hash) === false, 'cookie does not embed the password hash');

echo "\n== 2. Property: random mutations of a valid cookie ==\n";
/** Decoded (payload, signature) pair, to recognise base64 trailing-bit variants that decode identically. */
$decoded = fn(string $c) => (count($x = explode('.', $c)) === 2) ? [b64url_decode($x[0]), b64url_decode($x[1])] : null;
$orig = $decoded($good);
$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_.';
$bad = 0;
$info = '';
$mutated = 0;
for ($i = 0; $i < $N; $i++) {
    $c = $good;
    $len = strlen($c);
    switch (mt_rand(0, 4)) {
        case 0: $pos = mt_rand(0, $len - 1); $c[$pos] = chr(mt_rand(0, 255)); break;                  // random byte
        case 1: $pos = mt_rand(0, $len - 1); $c[$pos] = $alphabet[mt_rand(0, strlen($alphabet) - 1)]; break; // random cookie char
        case 2: $c = substr($c, 0, mt_rand(0, $len - 1)); break;                                      // truncate
        case 3: $pos = mt_rand(0, $len); $c = substr($c, 0, $pos) . chr(mt_rand(0, 255)) . substr($c, $pos); break; // insert
        default: $pos = mt_rand(0, $len - 1); $c = substr($c, 0, $pos) . substr($c, $pos + 1); break;  // delete
    }
    if ($c === $good) {
        continue;
    }
    $mutated++;
    // A mutation of unused trailing base64 bits decodes to the same payload+signature; that is the same cookie.
    if ($decoded($c) !== null && $decoded($c) === $orig) {
        continue;
    }
    if (auth_verify($c, $secret, $hash, $now)) {
        $bad++;
        $info = 'accepted: ' . bin2hex($c);
    }
}
ok($bad === 0, "mutated cookies never verify ($mutated mutations)", $info);

$bad = 0;
$info = '';
for ($i = 0; $i < $N; $i++) {
    $past = -mt_rand(0, 100_000_000);
    $c = auth_sign($secret, $hash, $now, $past);
    if (auth_verify($c, $secret, $hash, $now)) {
        $bad++;
        $info = "past lifetime $past accepted";
    }
}
ok($bad === 0, "random past exp always rejected ($N cases)", $info);
$bad = 0;
$info = '';
for ($i = 0; $i < $N; $i++) {
    $fut = mt_rand(1, 100_000_000);
    $c = auth_sign($secret, $hash, $now, $fut);
    if (!auth_verify($c, $secret, $hash, $now)) {
        $bad++;
        $info = "future lifetime $fut rejected";
    }
}
ok($bad === 0, "random future exp always accepted ($N cases)", $info);

echo "\n== 3. load_env precedence ==\n";
$keys = ['SUPABASE_URL', 'SUPABASE_TABLE', 'APP_SESSION_SECRET'];
$saved = [];
foreach ($keys as $k) {
    $saved[$k] = ['getenv' => getenv($k), 'env' => $_ENV[$k] ?? null, 'server' => $_SERVER[$k] ?? null];
}
$tmp = tempnam(sys_get_temp_dir(), 'wcenv');
file_put_contents($tmp, "# comment\nSUPABASE_URL=https://file.example\nSUPABASE_TABLE=\"file_table\"\nEXTRA_ONLY=extra\n");
$reset = function () use ($keys, $saved) {
    foreach ($keys as $k) {
        $saved[$k]['getenv'] === false ? putenv($k) : putenv("$k=" . $saved[$k]['getenv']);
        unset($_ENV[$k], $_SERVER[$k]);
        if ($saved[$k]['env'] !== null) {
            $_ENV[$k] = $saved[$k]['env'];
        }
        if ($saved[$k]['server'] !== null) {
            $_SERVER[$k] = $saved[$k]['server'];
        }
    }
};
try {
    // Clear everything first so the real environment cannot leak in.
    foreach ($keys as $k) {
        putenv($k);
        unset($_ENV[$k], $_SERVER[$k]);
    }
    $e = load_env($tmp);
    ok(($e['SUPABASE_URL'] ?? '') === 'https://file.example' && ($e['SUPABASE_TABLE'] ?? '') === 'file_table' && ($e['EXTRA_ONLY'] ?? '') === 'extra', '.env values loaded (quotes stripped, comments skipped)');
    ok(!isset($e['APP_SESSION_SECRET']), 'unset key stays absent');
    $_SERVER['SUPABASE_URL'] = 'https://server.example';
    ok(load_env($tmp)['SUPABASE_URL'] === 'https://server.example', '$_SERVER overrides .env');
    $_ENV['SUPABASE_URL'] = 'https://env.example';
    ok(load_env($tmp)['SUPABASE_URL'] === 'https://env.example', '$_ENV overrides $_SERVER');
    putenv('SUPABASE_URL=https://getenv.example');
    ok(load_env($tmp)['SUPABASE_URL'] === 'https://getenv.example', 'getenv overrides $_ENV');
    putenv('SUPABASE_URL=');
    ok(load_env($tmp)['SUPABASE_URL'] === 'https://env.example', 'empty getenv falls through to $_ENV');
    unset($_ENV['SUPABASE_URL'], $_SERVER['SUPABASE_URL']);
    ok(load_env($tmp)['SUPABASE_URL'] === 'https://file.example', 'all empty falls back to .env');
    putenv('APP_SESSION_SECRET=fromgetenv');
    ok((load_env($tmp)['APP_SESSION_SECRET'] ?? '') === 'fromgetenv', 'APP_SESSION_SECRET read from environment');
    ok(!isset(load_env($tmp . '.missing')['EXTRA_ONLY']), 'missing .env file does not fail');
} finally {
    $reset();
    @unlink($tmp);
}

echo "\n== 4. client_ip ==\n";
$savedVercel = getenv('VERCEL');
try {
    putenv('VERCEL');
    ok(client_ip(['REMOTE_ADDR' => '10.0.0.1']) === '10.0.0.1', 'local: REMOTE_ADDR used');
    ok(client_ip(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6']) === '10.0.0.1', 'local: spoofed X-Forwarded-For ignored');
    ok(client_ip([]) === 'unknown', 'no address -> "unknown"');
    putenv('VERCEL=1');
    ok(client_ip(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 5.6.7.8']) === '1.2.3.4', 'vercel (env): first X-Forwarded-For entry');
    ok(client_ip(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '  9.9.9.9 ']) === '9.9.9.9', 'vercel: entry is trimmed');
    ok(client_ip(['REMOTE_ADDR' => '10.0.0.1']) === '10.0.0.1', 'vercel without X-Forwarded-For -> REMOTE_ADDR');
    ok(client_ip(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '']) === '10.0.0.1', 'vercel with empty X-Forwarded-For -> REMOTE_ADDR');
    putenv('VERCEL');
    ok(client_ip(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_VERCEL_ID' => 'x', 'HTTP_X_FORWARDED_FOR' => '2.2.2.2']) === '2.2.2.2', 'vercel (X-Vercel-* header): X-Forwarded-For used');
} finally {
    $savedVercel === false ? putenv('VERCEL') : putenv('VERCEL=' . $savedVercel);
}
ok(lockout_key('1.2.3.4', $secret) === lockout_key('1.2.3.4', $secret) && lockout_key('1.2.3.4', $secret) !== lockout_key('1.2.3.5', $secret)
    && strpos(lockout_key('1.2.3.4', $secret), '1.2.3.4') === false, 'lockout_key is deterministic, per-IP and hides the IP');

echo "\nRESULT: $pass passed, $fail failed (seed=$seed)\n";
exit($fail ? 1 : 0);
