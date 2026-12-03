<?php
// Live smoke test, no password needed. Usage: php tests/smoke-live.php <base_url>
declare(strict_types=1);

$base = rtrim($argv[1] ?? '', '/');
if ($base === '') {
    fwrite(STDERR, "Usage: php tests/smoke-live.php <base_url>\n");
    exit(2);
}
$pass = 0;
$fail = 0;
function ok(bool $c, string $name, string $info = ''): void
{
    global $pass, $fail;
    $c ? $pass++ : $fail++;
    echo ($c ? '[PASS] ' : '[FAIL] ') . $name . ($c || $info === '' ? '' : " :: $info") . PHP_EOL;
}
function req(string $method, string $path, ?string $body = null, ?string $ctype = null): array
{
    global $base;
    $ch = curl_init($base . $path);
    $h = [];
    $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HEADER => true];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = $body;
        if ($ctype) {
            $h[] = "Content-Type: $ctype";
        }
    }
    $opts[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opts);
    $res = (string)curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $hs = (int)curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    $head = substr($res, 0, $hs);
    $ct = preg_match('/^content-type:\s*([^\r\n]*)/mi', $head, $m) ? trim($m[1]) : '';
    return [$code, $ct, substr($res, $hs)];
}
function snip(string $s): string
{
    return substr(preg_replace('/\s+/', ' ', $s), 0, 60);
}

echo "== Live smoke test: $base ==\n";

[$c, $ct, $b] = req('GET', '/api.php?action=state');
ok(!str_contains($b, '<?php'), 'GET /api.php?action=state body has no PHP source', "$c $ct :: " . snip($b));
ok($c === 401, 'GET /api.php?action=state -> 401', "$c $ct");
ok(str_starts_with(strtolower($ct), 'application/json'), 'state response Content-Type is application/json', $ct);
ok(is_array(json_decode($b, true)), 'state response body is JSON', snip($b));

[$c, $ct, $b] = req('POST', '/api.php?action=login', 'password=x', 'application/x-www-form-urlencoded');
ok($c === 415, 'POST login form-encoded -> 415 (not 405)', "$c $ct");
ok(!str_contains($b, '<?php'), 'POST login body has no PHP source');

foreach (['/public/api.php', '/api/index.php', '/src/bootstrap.php', '/.env'] as $p) {
    [$c, $ct, $b] = req('GET', $p);
    ok(!str_contains($b, '<?php') && !str_contains($b, 'SUPABASE_SERVICE_KEY'), "GET $p never shows source", "$c $ct :: " . snip($b));
}

[$c, $ct, $b] = req('GET', '/');
ok($c === 200 && str_contains(strtolower($ct), 'text/html'), 'GET / -> 200 HTML', "$c $ct");
ok(!str_contains($b, '<?php'), 'GET / has no PHP source');

echo "\nRESULT: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
