<?php
// Tests for settings.save and the v2 `state` action (task 6.2) over HTTP with throw-away zz users.
// Usage: php tests/settings.php <base_url> <test_password>
// Setting keys are fixed, so the original rows are read first and restored in finally
// (rows that did not exist are deleted; value/revision/updated_by of existing rows are put back).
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

function settings_snapshot(Db $db): array
{
    $m = [];
    foreach ($db->get('settings', 'select=key,value,revision,updated_by&order=key.asc') as $r) {
        $m[$r['key']] = $r;
    }
    return $m;
}

$jar = tempnam(sys_get_temp_dir(), 'wcjS');
$jarB = tempnam(sys_get_temp_dir(), 'wcjT');
$before = settings_snapshot($db);
$countBefore = count($before);
$tag = 'zz' . bin2hex(random_bytes(3));
try {
    $u = test_user_create($db, 'member');
    $ub = test_user_create($db, 'member');
    [$c] = test_login($base, $jar, $u['username'], $u['password']);
    [$c2] = test_login($base, $jarB, $ub['username'], $ub['password']);
    ok($c === 200 && $c2 === 200, 'zz users log in', "$c/$c2");

    // --- invalid input: 400 naming the field, nothing changes
    $snap = settings_snapshot($db);
    $bad = [
        'akad_date 2027-02-30' => [['akad_date' => '2027-02-30'], 'akad_date'],
        'akad_date 29-05-2027' => [['akad_date' => '29-05-2027'], 'akad_date'],
        'akad_date empty' => [['akad_date' => ''], 'akad_date'],
        'akad_date number' => [['akad_date' => 20270529], 'akad_date'],
        'recep_date 2027-13-01' => [['recep_date' => '2027-13-01'], 'recep_date'],
        'recep_date trailing space' => [['recep_date' => '2027-06-01 '], 'recep_date'],
        'venue 201 chars' => [['venue' => str_repeat('v', 201)], 'venue'],
        'theme 201 multibyte chars' => [['theme' => str_repeat('✿', 201)], 'theme'],
        'unknown key' => [['evil' => 'x'], 'evil'],
        'valid + invalid mixed' => [['venue' => "$tag ok", 'akad_date' => '2027-02-30'], 'akad_date'],
    ];
    foreach ($bad as $name => [$vals, $field]) {
        [$c, $j] = call($base, $jar, 'POST', 'settings.save', ['values' => $vals]);
        ok($c === 400 && ($j['ok'] ?? true) === false && str_contains((string)($j['error'] ?? ''), $field), "$name -> 400 naming $field", "$c " . json_encode($j));
    }
    foreach ([['values' => []], ['values' => 'x'], ['values' => ['a', 'b']], []] as $i => $b) {
        [$c] = call($base, $jar, 'POST', 'settings.save', $b);
        ok($c === 400, "empty/non-object values #$i -> 400", (string)$c);
    }
    ok(settings_snapshot($db) === $snap, 'invalid saves change nothing');
    [$c] = call($base, $jar, 'GET', 'settings.save');
    ok($c === 404 || $c === 405, 'GET settings.save is not served', (string)$c);

    // --- valid save returns stored values; revision increments
    $vals = ['akad_date' => '2028-02-29', 'recep_date' => '2028-03-05', 'venue' => "$tag venue ✿", 'theme' => str_repeat('t', 200), 'sd' => "$tag sd", 'st' => "$tag st"];
    [$c, $j] = call($base, $jar, 'POST', 'settings.save', ['values' => $vals]);
    ok($c === 200 && ($j['ok'] ?? false) === true && (array)($j['values'] ?? []) == $vals, 'valid save -> 200 with stored values', "$c " . json_encode($j));
    $rev1 = (array)($j['revisions'] ?? []);
    $vals2 = ['venue' => "$tag venue2"];
    [$c, $j] = call($base, $jar, 'POST', 'settings.save', ['values' => $vals2]);
    $rev2 = (array)($j['revisions'] ?? []);
    ok($c === 200 && ($j['values']['venue'] ?? '') === "$tag venue2" && ($rev2['venue'] ?? 0) === ($rev1['venue'] ?? -1) + 1, 'second save increments revision', json_encode($j));
    [$c, $j] = call($base, $jar, 'POST', 'settings.save', ['values' => ['recep_date' => '']]);
    ok($c === 200 && ($j['values']['recep_date'] ?? null) === '', 'recep_date "" clears it', json_encode($j));

    // --- state
    [$c, $j] = call($base, $jarB, 'GET', 'state');
    ok($c === 200 && ($j['ok'] ?? false) === true && is_array($j['groups'] ?? null) && is_array($j['items'] ?? null)
        && is_int($j['sync_position'] ?? null) && ($j['user']['username'] ?? '') === $ub['username'], 'state has groups, items, sync_position, user', "$c");
    $s = $j['settings'] ?? [];
    ok(($s['venue']['value'] ?? '') === "$tag venue2" && ($s['akad_date']['value'] ?? '') === '2028-02-29'
        && ($s['venue']['updated_by_name'] ?? '') === 'ZZ Test member' && ($s['venue']['revision'] ?? 0) >= 2, 'state returns saved settings with updated_by_name (another user sees them)', json_encode($s['venue'] ?? null));
    ok(!str_contains(json_encode($j), 'password_hash'), 'state never contains password_hash');
    $deletedSeen = array_filter(array_merge($j['groups'] ?? [], $j['items'] ?? []), static fn($r) => ($r['deleted_at'] ?? null) !== null);
    ok($deletedSeen === [], 'state excludes deleted rows');
    $max = 0;
    foreach (array_merge($j['groups'] ?? [], $j['items'] ?? [], array_values((array)$s)) as $r) {
        $max = max($max, (int)($r['sync_seq'] ?? 0));
    }
    ok(($j['sync_position'] ?? -1) >= $max, 'sync_position >= every returned row sync_seq', ($j['sync_position'] ?? '?') . " vs $max");

    // updated_by_name for an item changed by user A
    [$c, $j] = call($base, $jar, 'POST', 'group.add', ['section' => 'barangan', 'label' => "$tag g"]);
    $gid = $j['group']['id'] ?? '';
    [$c, $j] = call($base, $jar, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => $gid, 'label' => "$tag i"]);
    $iid = $j['item']['id'] ?? '';
    [$c] = call($base, $jar, 'POST', 'item.save', ['id' => $iid, 'revision' => 0, 'fields' => ['c' => true]]);
    [$c, $j] = call($base, $jarB, 'GET', 'state');
    ok(in_array($gid, array_column($j['groups'] ?? [], 'id'), true), 'state includes a newly added group');
    $mine = null;
    foreach ($j['items'] ?? [] as $it) {
        if (($it['id'] ?? '') === $iid) {
            $mine = $it;
        }
    }
    ok($c === 200 && $mine !== null && $mine['updated_by_name'] === 'ZZ Test member' && !empty($mine['updated_at']) && ($mine['data']['c'] ?? null) === true,
        'state item has updated_by_name and updated_at', json_encode($mine));
    $pos = $j['sync_position'] ?? 0;
    call($base, $jar, 'POST', 'item.delete', ['id' => $iid]);
    [, $j] = call($base, $jarB, 'GET', 'state');
    $still = array_filter($j['items'] ?? [], static fn($r) => ($r['id'] ?? '') === $iid);
    ok($still === [] && ($j['sync_position'] ?? 0) > $pos, 'deleted item leaves state and sync_position advances');

    // --- unauthenticated
    $anon = tempnam(sys_get_temp_dir(), 'wcjA');
    [$c1] = call($base, $anon, 'GET', 'state');
    [$c2] = call($base, $anon, 'POST', 'settings.save', ['values' => ['venue' => 'x']]);
    @unlink($anon);
    ok($c1 === 401 && $c2 === 401, 'state and settings.save need login', "$c1/$c2");

} catch (Throwable $e) {
    ok(false, 'settings test crashed', $e->getMessage());
} finally {
    // Restore settings before removing zz users (settings.updated_by references users).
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
    @unlink($jarB);
    $after = settings_snapshot($db);
    ok($after === $before, 'settings restored to original (' . $countBefore . ' rows before, ' . count($after) . ' after)');
    ok($left === ['groups' => 0, 'items' => 0, 'activity' => 0], 'no zz groups/items/activity remain', json_encode($left));
}
echo "\nsettings.php: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
