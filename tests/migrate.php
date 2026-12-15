<?php
// Tests for the v1 -> v2 migration actions (task 8.1).
// Usage: php tests/migrate.php <base_url> <test_password>
// The REAL migration is never run: run_migration() is called in-process with a zz namespace and a
// synthetic legacy fixture. Over HTTP only the 403 / status / "not migrated" paths are exercised.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/app.php';
require __DIR__ . '/lib.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$env = load_env(__DIR__ . '/../.env');
$db = Db::fromEnv($env);

$pass = 0;
$fail = 0;
function ok(bool $c, string $name, string $info = ''): void
{
    global $pass, $fail;
    $c ? $pass++ : $fail++;
    echo ($c ? '[PASS] ' : '[FAIL] ') . $name . ($c || $info === '' ? '' : " :: $info") . PHP_EOL;
}

/** @return array{0:int,1:mixed} */
function call(string $base, string $jar, string $method, string $action, ?array $body = null): array
{
    $ch = curl_init("$base/api.php?action=$action");
    $h = [];
    $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar];
    if ($body !== null) {
        $o[CURLOPT_POSTFIELDS] = json_encode($body);
        $h[] = 'Content-Type: application/json';
    }
    $o[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $o);
    $res = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($res, true)];
}

function ns_rows(Db $db, string $ns): array
{
    return [
        'groups' => $db->get('groups', 'select=id,label&id=like.' . rawurlencode("g_{$ns}_*")),
        'items' => $db->get('items', 'select=id,group_id,position,data&id=like.' . rawurlencode("i_{$ns}_*")),
    ];
}

$legacySb = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY'], $env['SUPABASE_TABLE'] ?? 'checklist_state');
$stateBefore = $legacySb->all();
$ns1 = 'zz' . bin2hex(random_bytes(4));
$ns2 = 'zz' . bin2hex(random_bytes(4));
$jarO = tempnam(sys_get_temp_dir(), 'wcjMO');
$jarM = tempnam(sys_get_temp_dir(), 'wcjMM');
$fixture = ['pre-L-0' => true, 'dl-3' => true, 'w1-a' => '500', 'w1-d' => '100', 'v2-c' => true, 'b0-1' => true,
    'b0-1-dt' => '2027-01-01', 'b0-1-p' => '120', 'sd' => '2027-06-05', 'st' => 'Putih', 'bogus-9' => 1, 'dl-99' => true];
try {
    $seed = seed_groups();
    $seedItems = array_sum(array_map(static fn($g) => count($g['items']), $seed));

    // --- real run in a namespace
    $r = run_migration($db, $env, null, false, $ns1, $fixture);
    // Phase 2 seed has 16 groups (two empty majlis groups in Tempahan).
    ok(($r['groups_created'] ?? 0) === 16 && count($seed) === 16, 'groups_created = 16', json_encode($r));
    ok(($r['items_created'] ?? 0) === $seedItems, "items_created = seed item count ($seedItems)", json_encode($r));
    ok(($r['mapped'] ?? 0) === 10 && ($r['unmapped'] ?? 0) === 2, 'mapped 10 / unmapped 2', json_encode($r));
    $um = (array)($r['unmapped_keys'] ?? []);
    sort($um);
    ok($um === ['bogus-9', 'dl-99'], 'unmapped_keys = bogus-9, dl-99', json_encode($um));
    ok(($r['already_migrated'] ?? true) === false && ($r['rolled_back'] ?? true) === false, 'not already_migrated, not rolled back');

    $rows = ns_rows($db, $ns1);
    ok(count($rows['groups']) === 16 && count($rows['items']) === $seedItems, 'rows exist in DB for the namespace');
    // round trip: locate items by (legacy group label, position)
    $gidByLabel = [];
    foreach ($rows['groups'] as $g) {
        $gidByLabel[$g['label']] = $g['id'];
    }
    $dataOf = static function (string $legacyPrefix, int $pos) use ($seed, $gidByLabel, $rows) {
        foreach ($seed as $g) {
            if ($g['legacy'] === $legacyPrefix) {
                foreach ($rows['items'] as $it) {
                    if ($it['group_id'] === ($gidByLabel[$g['label']] ?? null) && (int)$it['position'] === $pos) {
                        return $it['data'];
                    }
                }
            }
        }
        return null;
    };
    ok(($dataOf('pre-L', 0)['c'] ?? null) === true, 'pre-L item 0 data.c = true');
    ok(($dataOf('dl', 3)['c'] ?? null) === true, 'dl item 3 data.c = true');
    $w1 = $dataOf('w', 1);
    ok(($w1['a'] ?? null) === '500' && ($w1['d'] ?? null) === '100', 'w item 1 data a/d round trip', json_encode($w1));
    ok(($dataOf('v', 2)['c'] ?? null) === true, 'v item 2 data.c = true');
    $b = $dataOf('b0', 1);
    ok(($b['c'] ?? null) === true && ($b['dt'] ?? null) === '2027-01-01' && ($b['p'] ?? null) === '120', 'b0 item 1 data c/dt/p round trip', json_encode($b));
    ok(count($db->get('migration_unmapped', 'select=key&key=in.(' . "$ns1:bogus-9,$ns1:dl-99" . ')')) === 2, 'unmapped keys stored as <ns>:<key>');
    $st = $db->get('settings', 'select=key,value&key=in.(' . "$ns1:sd,$ns1:st" . ')');
    ok(count($st) === 2, 'sd/st copied to namespaced settings rows', json_encode($st));
    ok(count($db->get('meta', 'select=key&key=eq.' . rawurlencode("migrated_at:$ns1"))) === 1, 'namespaced migrated_at set');

    // --- second run is a no-op
    $r2 = run_migration($db, $env, null, false, $ns1, $fixture);
    ok(($r2['already_migrated'] ?? false) === true && ($r2['groups_created'] ?? -1) === 0 && ($r2['items_created'] ?? -1) === 0
        && ($r2['mapped'] ?? -1) === 0 && ($r2['unmapped'] ?? -1) === 0, 'second run: already_migrated with zero counts', json_encode($r2));
    ok(count(ns_rows($db, $ns1)['groups']) === 16, 'second run created nothing');

    // --- dry run in a fresh namespace
    $d = run_migration($db, $env, null, true, $ns2, $fixture);
    ok(($d['rolled_back'] ?? false) === true && ($d['dry_run'] ?? false) === true && ($d['groups_created'] ?? 0) === 16, 'dry run reports counts and rolled_back', json_encode($d));
    $dr = ns_rows($db, $ns2);
    ok($dr['groups'] === [] && $dr['items'] === [], 'dry run created no rows');
    ok(count($db->get('meta', 'select=key&key=eq.' . rawurlencode("migrated_at:$ns2"))) === 0, 'dry run left no migrated_at');

    // --- failure -> exception (invalid namespace), nothing created
    try {
        run_migration($db, $env, null, false, 'bad ns!', $fixture);
        ok(false, 'invalid namespace throws');
    } catch (DbError $e) {
        ok(true, 'invalid namespace throws DbError (nothing applied)');
    }

    // --- checklist_state untouched
    ok($legacySb->all() == $stateBefore, 'checklist_state unchanged (' . count($stateBefore) . ' rows)');

    // --- HTTP: Member -> 403; Owner status works; confirm before migration -> 409
    $owner = test_user_create($db, 'owner');
    $member = test_user_create($db, 'member');
    [$c1] = test_login($base, $jarO, $owner['username'], $owner['password']);
    [$c2] = test_login($base, $jarM, $member['username'], $member['password']);
    ok($c1 === 200 && $c2 === 200, 'zz owner and member log in', "$c1/$c2");
    foreach ([['POST', 'migrate', ['dry_run' => true]], ['POST', 'migrate.confirm', []], ['GET', 'migrate.status', null]] as [$m, $a, $body]) {
        [$c, $j] = call($base, $jarM, $m, $a, $body);
        ok($c === 403 && ($j['error'] ?? '') === 'forbidden', "Member $a -> 403", "$c " . json_encode($j));
    }
    $real = count($db->get('meta', 'select=key&key=eq.migrated_at')) > 0;
    [$c, $j] = call($base, $jarO, 'GET', 'migrate.status');
    ok($c === 200 && ($j['ok'] ?? false) === true && array_key_exists('migrated_at', $j) && array_key_exists('confirmed', $j)
        && is_int($j['unmapped_count'] ?? null), 'Owner migrate.status -> 200 with shape', "$c " . json_encode($j));
    if (!$real) {
        ok(array_key_exists('migrated_at', $j) && $j['migrated_at'] === null, 'status: migrated_at null before migration');
        [$c, $j] = call($base, $jarO, 'POST', 'migrate.confirm', []);
        ok($c === 409 && ($j['error'] ?? '') === 'not_migrated', 'Owner migrate.confirm before migration -> 409 not_migrated', "$c " . json_encode($j));
        ok(count($db->get('meta', 'select=key&key=eq.migration_confirmed')) === 0, 'migration_confirmed not written');
    } else {
        echo "[SKIP] real migration already done; 409 check skipped\n";
    }
    [$c] = call($base, $jarO, 'GET', 'migrate');
    ok($c === 404, 'GET migrate is not served', (string)$c);
    $anon = tempnam(sys_get_temp_dir(), 'wcjMA');
    [$c] = call($base, $anon, 'POST', 'migrate', ['dry_run' => true]);
    @unlink($anon);
    ok($c === 401, 'unauthenticated migrate -> 401', (string)$c);
} catch (Throwable $e) {
    ok(false, 'migrate test crashed', $e->getMessage());
} finally {
    $left = test_migrate_cleanup($db, $ns1) + test_migrate_cleanup($db, $ns2);
    test_users_cleanup($db);
    test_lock_clear($env);
    @unlink($jarO);
    @unlink($jarM);
    ok($left === 0, 'no namespaced migration rows remain', (string)$left);
    ok(count($db->get('meta', 'select=key&key=eq.migration_confirmed')) === 0, 'meta has no migration_confirmed');
}
echo "\nmigrate.php: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
