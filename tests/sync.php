<?php
// Tests for the `sync` action (task 7.1) over HTTP with a throw-away zz owner.
// Usage: php tests/sync.php <base_url> <test_password>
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
    $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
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

function ids(array $rows): array
{
    $x = array_column($rows, 'id');
    sort($x);
    return $x;
}

$jar = tempnam(sys_get_temp_dir(), 'wcjY');
$before = [];
foreach ($db->get('settings', 'select=key,value,revision,updated_by') as $r) {
    $before[$r['key']] = $r;
}
$tag = 'zz' . bin2hex(random_bytes(3));
try {
    $u = test_user_create($db, 'owner');
    [$c] = test_login($base, $jar, $u['username'], $u['password']);
    ok($c === 200, 'zz owner logs in', (string)$c);

    [, $st] = call($base, $jar, 'GET', 'state');
    $pos0 = (int)($st['sync_position'] ?? -1);

    [, $j] = call($base, $jar, 'POST', 'group.add', ['section' => 'barangan', 'label' => "$tag g1"]);
    $g1 = $j['group']['id'] ?? '';
    [, $j] = call($base, $jar, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => $g1, 'label' => "$tag i1"]);
    $i1 = $j['item']['id'] ?? '';
    [, $j] = call($base, $jar, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => $g1, 'label' => "$tag i2"]);
    $i2 = $j['item']['id'] ?? '';
    call($base, $jar, 'POST', 'item.save', ['id' => $i1, 'revision' => 0, 'fields' => ['c' => true]]);
    call($base, $jar, 'POST', 'item.rename', ['id' => $i1, 'label' => "$tag i1 renamed"]);
    call($base, $jar, 'POST', 'item.delete', ['id' => $i2]);
    [$c] = call($base, $jar, 'POST', 'settings.save', ['values' => ['venue' => "$tag venue"]]);
    ok($c === 200 && $g1 !== '' && $i1 !== '' && $i2 !== '', 'changes made', (string)$c);

    [, $st2] = call($base, $jar, 'GET', 'state');
    $endPos = (int)($st2['sync_position'] ?? -1);

    // --- full sync from pos0
    [$c, $s] = call($base, $jar, 'GET', "sync&since=$pos0");
    ok($c === 200 && ($s['ok'] ?? false) === true && ($s['more'] ?? null) === false, 'sync -> 200, more=false', "$c");
    ok(ids($s['groups'] ?? []) === [$g1], 'groups: only the changed group', json_encode(ids($s['groups'] ?? [])));
    ok(ids($s['items'] ?? []) === [$i1], 'items: only the live changed item (deleted one excluded)', json_encode(ids($s['items'] ?? [])));
    ok(($s['deletions'] ?? null) === [['id' => $i2, 'type' => 'item']], 'deleted item appears in deletions', json_encode($s['deletions'] ?? null));
    $set = (array)($s['settings'] ?? []);
    ok(array_keys($set) === ['venue'] && ($set['venue']['value'] ?? '') === "$tag venue"
        && ($set['venue']['updated_by_name'] ?? '') === 'ZZ Test owner' && isset($set['venue']['revision'], $set['venue']['updated_at']),
        'settings: only venue, state-shaped', json_encode($set));
    $i1row = ($s['items'] ?? [])[0] ?? [];
    ok(($i1row['updated_by_name'] ?? '') === 'ZZ Test owner' && ($i1row['label'] ?? '') === "$tag i1 renamed" && ($i1row['data']['c'] ?? null) === true,
        'item row carries updated_by_name, label and data', json_encode($i1row));
    $max = 0;
    foreach (array_merge($s['groups'], $s['items'], array_values($set)) as $r) {
        $max = max($max, (int)($r['sync_seq'] ?? 0));
    }
    ok(($s['position'] ?? -1) === $endPos && $endPos > $pos0, 'position advances to the max', ($s['position'] ?? '?') . " vs $endPos");

    // --- caught up: empty, unchanged position
    [$c, $e] = call($base, $jar, 'GET', 'sync&since=' . $endPos);
    ok($c === 200 && ($e['groups'] ?? null) === [] && ($e['items'] ?? null) === [] && ($e['deletions'] ?? null) === []
        && (array)($e['settings'] ?? null) === [] && ($e['position'] ?? -1) === $endPos && ($e['more'] ?? null) === false,
        'sync from returned position is empty with the same position', json_encode($e));

    // --- paging with limit=1
    $seen = [];
    $since = $pos0;
    $pages = 0;
    do {
        [$c, $p] = call($base, $jar, 'GET', "sync&since=$since&limit=1");
        $n = count($p['groups'] ?? []) + count($p['items'] ?? []) + count((array)($p['settings'] ?? [])) + count($p['deletions'] ?? []);
        foreach ($p['groups'] ?? [] as $r) { $seen[] = 'g:' . $r['id']; }
        foreach ($p['items'] ?? [] as $r) { $seen[] = 'i:' . $r['id']; }
        foreach (array_keys((array)($p['settings'] ?? [])) as $k) { $seen[] = 's:' . $k; }
        foreach ($p['deletions'] ?? [] as $d) { $seen[] = 'd:' . $d['id']; }
        $bad = $c !== 200 || $n !== 1 || ($p['position'] ?? 0) <= $since;
        $since = (int)($p['position'] ?? $since);
        $pages++;
    } while (!$bad && ($p['more'] ?? false) === true && $pages < 20);
    ok(!$bad && ($p['more'] ?? true) === false, 'limit=1: one change per page, more=true until last', "pages=$pages");
    sort($seen);
    $want = ["g:$g1", "i:$i1", "d:$i2", 's:venue'];
    sort($want);
    ok($seen === $want && $since === $endPos, 'paging returns every change exactly once, ends at max position', json_encode($seen));

    // --- group delete cascades to items as deletions
    [, $j] = call($base, $jar, 'POST', 'group.add', ['section' => 'barangan', 'label' => "$tag g2"]);
    $g2 = $j['group']['id'] ?? '';
    [, $j] = call($base, $jar, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => $g2, 'label' => "$tag i3"]);
    $i3 = $j['item']['id'] ?? '';
    [, $st3] = call($base, $jar, 'GET', 'state');
    call($base, $jar, 'POST', 'group.delete', ['id' => $g2]);
    [$c, $d] = call($base, $jar, 'GET', 'sync&since=' . (int)$st3['sync_position']);
    $dels = array_map(static fn($x) => $x['type'] . ':' . $x['id'], $d['deletions'] ?? []);
    sort($dels);
    $wantD = ["group:$g2", "item:$i3"];
    sort($wantD);
    ok($c === 200 && $dels === $wantD && ($d['groups'] ?? null) === [] && ($d['items'] ?? null) === [], 'group delete: group and its items arrive as deletions', json_encode($d));

    // --- limit clamping and validation
    [$c, $l] = call($base, $jar, 'GET', "sync&since=$pos0&limit=0");
    ok($c === 200 && ($l['more'] ?? null) === true, 'limit=0 clamps to 1', "$c");
    [$c] = call($base, $jar, 'GET', "sync&since=$pos0&limit=100000");
    ok($c === 200, 'limit above 500 is clamped, not rejected', (string)$c);
    foreach (['-1', 'abc', '1.5', '', '1e3', '+1'] as $bad) {
        [$c, $j] = call($base, $jar, 'GET', 'sync&since=' . rawurlencode($bad));
        ok($c === 400 && ($j['error'] ?? '') === 'since invalid', "since=" . var_export($bad, true) . ' -> 400', "$c");
    }
    [$c] = call($base, $jar, 'GET', 'sync');
    ok($c === 400, 'missing since -> 400', (string)$c);
    [$c] = call($base, $jar, 'POST', 'sync&since=0', []);
    ok($c === 404 || $c === 405, 'POST sync is not served', (string)$c);

    // --- unauthenticated
    $anon = tempnam(sys_get_temp_dir(), 'wcjA');
    [$c] = call($base, $anon, 'GET', 'sync&since=0');
    @unlink($anon);
    ok($c === 401, 'sync needs login', (string)$c);
} catch (Throwable $e) {
    ok(false, 'sync test crashed', $e->getMessage());
} finally {
    try {
        foreach (SETTINGS_KEYS as $k) {
            if (isset($before[$k])) {
                $db->patch('settings', 'key=eq.' . rawurlencode($k), [
                    'value' => $before[$k]['value'], 'revision' => $before[$k]['revision'], 'updated_by' => $before[$k]['updated_by'],
                ], ['return=minimal']);
            } else {
                $db->delete('settings', 'key=eq.' . rawurlencode($k));
            }
        }
    } catch (Throwable $e) {
        echo '[WARN] settings restore failed: ' . $e->getMessage() . PHP_EOL;
    }
    $left = test_items_cleanup($db);
    test_users_cleanup($db);
    test_lock_clear($env);
    @unlink($jar);
    ok($left === ['groups' => 0, 'items' => 0, 'activity' => 0], 'no zz groups/items/activity remain', json_encode($left));
}
echo "\nsync.php: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
