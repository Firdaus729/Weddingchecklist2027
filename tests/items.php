<?php
// Tests for item.* / group.* actions (task 6.1) over HTTP with throw-away zz users.
// Usage: php tests/items.php <base_url> <test_password>
// Test groups/items live in a real section ('barangan') with a 'zz' label and are HARD deleted in finally.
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

function item_row(Db $db, string $id): ?array
{
    $r = $db->get('items', 'select=*&id=eq.' . rawurlencode($id));
    return $r[0] ?? null;
}

$jarA = tempnam(sys_get_temp_dir(), 'wcjA');
$jarB = tempnam(sys_get_temp_dir(), 'wcjB');
$tag = 'zz' . bin2hex(random_bytes(3));
try {
    $ua = test_user_create($db, 'member');
    $ub = test_user_create($db, 'member');
    [$c1] = test_login($base, $jarA, $ua['username'], $ua['password']);
    [$c2] = test_login($base, $jarB, $ub['username'], $ub['password']);
    ok($c1 === 200 && $c2 === 200, 'zz users log in', "$c1/$c2");

    // --- groups
    [$c, $j] = call($base, $jarA, 'POST', 'group.add', ['section' => 'barangan', 'label' => "  $tag g1  "]);
    $g1 = $j['group']['id'] ?? '';
    ok($c === 200 && ($j['ok'] ?? false) === true && str_starts_with($g1, 'g_') && $j['group']['label'] === "$tag g1", 'group.add trims label and returns id', json_encode($j));
    [$c, $j] = call($base, $jarA, 'POST', 'group.add', ['section' => 'barangan', 'label' => "$tag g2"]);
    $g2 = $j['group']['id'] ?? '';
    ok($c === 200 && $g2 !== '' && $g2 !== $g1, 'second group has a unique id');

    // --- validation
    foreach ([[''], ['   '], [str_repeat('x', 121)]] as [$bad]) {
        [$c] = call($base, $jarA, 'POST', 'group.add', ['section' => 'barangan', 'label' => $bad]);
        ok($c === 400, 'group.add label length ' . mb_strlen($bad) . ' -> 400', (string)$c);
    }
    [$c, $j] = call($base, $jarA, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => $g1, 'label' => str_repeat('y', 121)]);
    ok($c === 400 && str_contains((string)($j['error'] ?? ''), 'label'), 'item.add 121 chars -> 400 naming label', json_encode($j));
    [$c] = call($base, $jarA, 'POST', 'item.add', ['section' => 'nope', 'label' => "$tag x"]);
    ok($c === 400, 'item.add bad section -> 400', (string)$c);
    [$c] = call($base, $jarA, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => 'g_zzmissing', 'label' => "$tag x"]);
    ok($c === 404, 'item.add unknown group -> 404', (string)$c);

    // --- items
    $ids = [];
    foreach (['a', 'b', 'c'] as $n) {
        [$c, $j] = call($base, $jarA, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => $g1, 'label' => "$tag $n"]);
        $ids[$n] = $j['item']['id'] ?? '';
        ok($c === 200 && str_starts_with($ids[$n], 'i_') && ($j['item']['position'] ?? -1) === count($ids) - 1, "item.add $n", json_encode($j));
    }
    ok(count(array_unique($ids)) === 3, 'item ids unique');

    // rename keeps id and data
    [$c, $j] = call($base, $jarA, 'POST', 'item.save', ['id' => $ids['a'], 'revision' => 0, 'fields' => ['c' => true, 'p' => '12.50']]);
    ok($c === 200 && ($j['revision'] ?? 0) === 1 && ($j['applied']['p'] ?? null) === 12.5, 'item.save current revision -> 200 rev+1', json_encode($j));
    $before = item_row($db, $ids['a']);
    [$c] = call($base, $jarA, 'POST', 'item.rename', ['id' => $ids['a'], 'label' => "$tag a2"]);
    $after = item_row($db, $ids['a']);
    ok($c === 200 && $after['label'] === "$tag a2" && $after['data'] == $before['data'] && $after['position'] === $before['position'] && $after['revision'] === $before['revision'], 'item.rename keeps id, data, position');
    [$c] = call($base, $jarA, 'POST', 'item.rename', ['id' => $ids['a'], 'label' => '']);
    ok($c === 400, 'item.rename empty -> 400');

    // reorder: only positions change
    $snap = [];
    foreach ($ids as $n => $id) {
        $snap[$n] = item_row($db, $id);
    }
    [$c, $j] = call($base, $jarA, 'POST', 'item.reorder', ['id' => $ids['b'], 'direction' => 'up']);
    $ra = item_row($db, $ids['a']);
    $rb = item_row($db, $ids['b']);
    $rc = item_row($db, $ids['c']);
    ok($c === 200 && is_array($j['positions'] ?? null), 'item.reorder 200 with positions', json_encode($j));
    ok($rb['position'] === $snap['a']['position'] && $ra['position'] === $snap['b']['position'] && $rc['position'] === $snap['c']['position'], 'reorder swaps only the two positions');
    ok($ra['label'] === $snap['a']['label'] && $ra['data'] == $snap['a']['data'] && $rb['data'] == $snap['b']['data'] && $rb['revision'] === $snap['b']['revision'], 'reorder leaves labels, data, revision');
    [$c] = call($base, $jarA, 'POST', 'item.reorder', ['id' => $ids['b'], 'direction' => 'sideways']);
    ok($c === 400, 'reorder bad direction -> 400');

    // unknown id -> 404, no change
    $cnt = count($db->get('items', 'select=id&label=ilike.zz*'));
    foreach (['item.rename' => ['label' => 'zz'], 'item.delete' => [], 'item.restore' => [], 'item.reorder' => ['direction' => 'up']] as $act => $extra) {
        [$c] = call($base, $jarA, 'POST', $act, ['id' => 'i_zz0000doesnotexist'] + $extra);
        ok($c === 404, "$act unknown id -> 404", (string)$c);
    }
    [$c] = call($base, $jarA, 'POST', 'item.save', ['id' => 'i_zz0000doesnotexist', 'revision' => 0, 'fields' => ['c' => true]]);
    ok($c === 404, 'item.save unknown id -> 404', (string)$c);
    [$c] = call($base, $jarA, 'POST', 'group.reorder', ['id' => 'g_zz0000doesnotexist', 'direction' => 'up']);
    ok($c === 404, 'group.reorder unknown id -> 404');
    ok(count($db->get('items', 'select=id&label=ilike.zz*')) === $cnt, 'unknown ids change nothing');

    // delete / restore keeps data and position
    $pre = item_row($db, $ids['a']);
    [$c] = call($base, $jarA, 'POST', 'item.delete', ['id' => $ids['a']]);
    $del = item_row($db, $ids['a']);
    ok($c === 200 && $del !== null && $del['deleted_at'] !== null, 'item.delete soft deletes');
    [$c] = call($base, $jarA, 'POST', 'item.delete', ['id' => $ids['a']]);
    ok($c === 404, 'delete twice -> 404');
    [$c, $j] = call($base, $jarA, 'POST', 'item.restore', ['id' => $ids['a']]);
    $res = item_row($db, $ids['a']);
    ok($c === 200 && $res['deleted_at'] === null && $res['data'] == $pre['data'] && $res['position'] === $pre['position'] && $res['label'] === $pre['label'], 'item.restore keeps data and position', json_encode($j));

    // save: stale revision, conflict and merge
    [$c, $j] = call($base, $jarA, 'POST', 'item.save', ['id' => $ids['c'], 'revision' => 0, 'fields' => ['a' => 100, 'dt' => '2026-01-02']]);
    $r1 = $j['revision'] ?? -1;
    ok($c === 200 && $r1 === 1, 'user A saves a,dt at rev 0 -> rev 1', json_encode($j));
    [$c, $j] = call($base, $jarB, 'POST', 'item.save', ['id' => $ids['c'], 'revision' => 0, 'fields' => ['a' => 200]]);
    $rej = $j['rejected']['a'] ?? null;
    ok($c === 409 && ($j['error'] ?? '') === 'conflict' && ($rej['value'] ?? null) === 100 && ($rej['rev'] ?? 0) === 1
        && ($rej['by_name'] ?? '') === 'ZZ Test member' && ($j['revision'] ?? -1) === 1 && array_key_exists('applied', $j), 'stale + same field changed -> 409 with rejected value/rev/by_name', json_encode($j));
    ok((item_row($db, $ids['c'])['data']['a'] ?? null) === 100, 'conflict leaves stored value unchanged');
    [$c, $j] = call($base, $jarB, 'POST', 'item.save', ['id' => $ids['c'], 'revision' => 0, 'fields' => ['c' => true]]);
    $d = item_row($db, $ids['c'])['data'];
    ok($c === 200 && ($j['revision'] ?? 0) === 2 && ($d['c'] ?? null) === true && ($d['a'] ?? null) === 100, 'stale + disjoint field -> merged 200', json_encode($j));

    // activity: one save entry per changed item
    [$c] = call($base, $jarA, 'POST', 'item.save', ['id' => $ids['b'], 'revision' => 0, 'fields' => ['c' => true, 'a' => 5, 'p' => 6]]);
    $act = $db->get('activity_log', 'select=id,action&action=eq.save&target_id=eq.' . rawurlencode($ids['b']));
    ok($c === 200 && count($act) === 1, 'multi-field save logs exactly one activity entry for the item', json_encode($act));

    // save validation
    foreach ([
        ['fields' => ['zzz' => 1], 'revision' => 0],
        ['fields' => ['c' => 'yes'], 'revision' => 0],
        ['fields' => ['a' => -1], 'revision' => 0],
        ['fields' => ['a' => 1.234], 'revision' => 0],
        ['fields' => ['dt' => '2026-13-45'], 'revision' => 0],
        ['fields' => ['c' => true], 'revision' => -1],
        ['fields' => [], 'revision' => 0],
    ] as $i => $b) {
        [$c, $j] = call($base, $jarA, 'POST', 'item.save', ['id' => $ids['c']] + $b);
        ok($c === 400, "item.save invalid payload #$i -> 400", json_encode($j));
    }

    // group reorder / delete / restore
    $p1 = $db->get('groups', 'select=position&id=eq.' . $g1)[0]['position'];
    $p2 = $db->get('groups', 'select=position&id=eq.' . $g2)[0]['position'];
    [$c] = call($base, $jarA, 'POST', 'group.reorder', ['id' => $g2, 'direction' => 'up']);
    $q1 = $db->get('groups', 'select=position&id=eq.' . $g1)[0]['position'];
    $q2 = $db->get('groups', 'select=position&id=eq.' . $g2)[0]['position'];
    ok($c === 200 && $q2 === $p1 && $q1 === $p2, 'group.reorder swaps positions');
    [$c] = call($base, $jarA, 'POST', 'group.rename', ['id' => $g2, 'label' => "$tag g2b"]);
    ok($c === 200 && $db->get('groups', 'select=label&id=eq.' . $g2)[0]['label'] === "$tag g2b", 'group.rename');
    [$c, $j] = call($base, $jarA, 'POST', 'group.delete', ['id' => $g1]);
    ok($c === 200 && ($j['item_count'] ?? -1) === 3, 'group.delete returns item_count', json_encode($j));
    $dead = $db->get('items', 'select=id&deleted_at=not.is.null&group_id=eq.' . $g1);
    ok(count($dead) === 3, 'group.delete cascades to items');
    [$c, $j] = call($base, $jarA, 'POST', 'group.restore', ['id' => $g1]);
    $live = $db->get('items', 'select=id,data&deleted_at=is.null&group_id=eq.' . $g1);
    ok($c === 200 && count($live) === 3, 'group.restore restores items', json_encode($j));
    [$c] = call($base, $jarA, 'POST', 'group.restore', ['id' => $g1]);
    ok($c === 404, 'group.restore of live group -> 404');
    [$c] = call($base, $jarA, 'GET', 'item.add');
    ok($c === 405, 'GET on item action -> 405', (string)$c);
} catch (Throwable $e) {
    ok(false, 'items test crashed', $e->getMessage());
} finally {
    $left = test_items_cleanup($db);
    test_users_cleanup($db);
    test_lock_clear($env);
    @unlink($jarA);
    @unlink($jarB);
    ok($left === ['groups' => 0, 'items' => 0, 'activity' => 0], 'no zz groups/items/activity remain', json_encode($left));
}
echo "\nitems.php: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
