<?php
// Tests for users.list/create/reset_password/deactivate/delete (task 9.1) over HTTP with throw-away zz users.
// Usage: php tests/users.php <base_url> <test_password>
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

/** @return array{0:int,1:mixed,2:string} */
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
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($res, true), $res];
}

function users_snapshot(Db $db): array
{
    return $db->get('users', 'select=id,username,display_name,role,active,password_hash,pw_changed_at&username=ilike.zz*&order=username.asc');
}

$jars = [];
function jar(): string
{
    global $jars;
    return $jars[] = tempnam(sys_get_temp_dir(), 'wcjU');
}

$tag = 'zz' . bin2hex(random_bytes(3));
try {
    $owner = test_user_create($db, 'owner');
    $member = test_user_create($db, 'member');
    $jo = jar();
    $jm = jar();
    [$c1] = test_login($base, $jo, $owner['username'], $owner['password']);
    [$c2] = test_login($base, $jm, $member['username'], $member['password']);
    ok($c1 === 200 && $c2 === 200, 'zz owner and member log in', "$c1/$c2");

    // --- Member: 403 on every action, nothing changes
    $snap = users_snapshot($db);
    $acts = [
        ['GET', 'users.list', null],
        ['POST', 'users.create', ['username' => "{$tag}m", 'display_name' => 'X', 'role' => 'member', 'password' => 'password123']],
        ['POST', 'users.reset_password', ['username' => $owner['username'], 'password' => 'hijacked123']],
        ['POST', 'users.deactivate', ['username' => $owner['username']]],
        ['POST', 'users.delete', ['username' => $owner['username']]],
    ];
    foreach ($acts as [$m, $a, $b]) {
        [$c, $j] = call($base, $jm, $m, $a, $b);
        ok($c === 403 && ($j['error'] ?? '') === 'forbidden', "Member $a -> 403", "$c " . json_encode($j));
    }
    ok(users_snapshot($db) === $snap, 'Member attempts change nothing');

    // --- anonymous
    $anon = jar();
    [$c] = call($base, $anon, 'GET', 'users.list');
    ok($c === 401, 'anonymous users.list -> 401', (string)$c);

    // --- list
    [$c, $j, $raw] = call($base, $jo, 'GET', 'users.list');
    $names = array_column($j['users'] ?? [], 'username');
    $u0 = $j['users'][0] ?? [];
    ok($c === 200 && in_array($owner['username'], $names, true) && in_array($member['username'], $names, true)
        && isset($u0['id'], $u0['display_name'], $u0['role'], $u0['active'], $u0['created_at']), 'Owner users.list -> 200 with users', "$c");
    ok(!str_contains($raw, 'password') && !str_contains($raw, '$2y$'), 'list has no password or hash');
    [$c] = call($base, $jo, 'POST', 'users.list', []);
    ok($c === 405, 'POST users.list -> 405', (string)$c);

    // --- create
    $newName = "{$tag}New";
    [$c, $j, $raw] = call($base, $jo, 'POST', 'users.create', ['username' => $newName, 'display_name' => '  Zed  ', 'role' => 'member', 'password' => 'password123']);
    ok($c === 200 && ($j['ok'] ?? false) === true && ($j['user']['username'] ?? '') === $newName && ($j['user']['display_name'] ?? '') === 'Zed'
        && ($j['user']['role'] ?? '') === 'member' && ($j['user']['active'] ?? null) === true, 'Owner create -> 200', "$c $raw");
    ok(!str_contains($raw, 'password') && !str_contains($raw, '$2y$'), 'create response has no password or hash');
    $jn = jar();
    [$c] = test_login($base, $jn, $newName, 'password123');
    ok($c === 200, 'created user can log in', (string)$c);

    [$c, $j] = call($base, $jo, 'POST', 'users.create', ['username' => strtoupper($newName), 'display_name' => 'Dup', 'role' => 'member', 'password' => 'password123']);
    ok($c === 409, 'duplicate username in other case -> 409', "$c " . json_encode($j));

    $before = users_snapshot($db);
    $ok = ['username' => "{$tag}Ok", 'display_name' => 'Fine', 'role' => 'member', 'password' => 'password123'];
    $bad = [
        'username too short' => ['username', ['username' => 'zz']],
        'username bad chars' => ['username', ['username' => "{$tag} x"]],
        'username 31 chars' => ['username', ['username' => 'zz' . str_repeat('a', 29)]],
        'username not string' => ['username', ['username' => 123456]],
        'display_name empty' => ['display_name', ['display_name' => '   ']],
        'display_name 51 chars' => ['display_name', ['display_name' => str_repeat('d', 51)]],
        'password 7 chars' => ['password', ['password' => '1234567']],
        'password 129 chars' => ['password', ['password' => str_repeat('p', 129)]],
        'password missing' => ['password', ['password' => null]],
        'role invalid' => ['role', ['role' => 'admin']],
    ];
    foreach ($bad as $name => [$field, $over]) {
        [$c, $j] = call($base, $jo, 'POST', 'users.create', array_merge($ok, $over));
        ok($c === 400 && str_contains((string)($j['error'] ?? ''), $field), "create: $name -> 400 naming $field", "$c " . json_encode($j));
    }
    [$c] = call($base, $jo, 'POST', 'users.reset_password', ['username' => $newName, 'password' => 'short']);
    ok($c === 400, 'reset_password short password -> 400', (string)$c);
    [$c] = call($base, $jo, 'POST', 'users.deactivate', ['username' => 'a b']);
    ok($c === 400, 'deactivate bad username -> 400', (string)$c);
    ok(users_snapshot($db) === $before, 'invalid requests change nothing');
    [$c] = call($base, $jo, 'POST', 'users.delete', ['username' => "{$tag}Nobody"]);
    ok($c === 404, 'delete unknown user -> 404', (string)$c);

    test_lock_clear($env);

    // --- reset_password: old cookie dies, new password works
    sleep(2); // pwc has whole-second resolution; make sure pw_changed_at moves to a later second
    [$c] = call($base, $jn, 'GET', 'me');
    ok($c === 200, 'target cookie valid before reset', (string)$c);
    [$c, $j, $raw] = call($base, $jo, 'POST', 'users.reset_password', ['username' => strtolower($newName), 'password' => 'newpassword456']);
    ok($c === 200 && ($j['ok'] ?? false) === true && !str_contains($raw, '$2y$'), 'reset_password -> 200', "$c $raw");
    [$c] = call($base, $jn, 'GET', 'me');
    ok($c === 401, 'target old cookie -> 401 after reset', (string)$c);
    [$c] = test_login($base, jar(), $newName, 'password123');
    ok($c === 401, 'old password no longer logs in', (string)$c);
    $jn2 = jar();
    [$c] = test_login($base, $jn2, $newName, 'newpassword456');
    ok($c === 200, 'new password logs in', (string)$c);
    test_lock_clear($env);

    // --- deactivate
    [$c] = call($base, $jn2, 'GET', 'me');
    ok($c === 200, 'target cookie valid before deactivate', (string)$c);
    [$c, $j] = call($base, $jo, 'POST', 'users.deactivate', ['username' => $newName]);
    ok($c === 200 && ($j['ok'] ?? false) === true, 'deactivate -> 200', "$c " . json_encode($j));
    [$c] = call($base, $jn2, 'GET', 'me');
    ok($c === 401, 'deactivated user cookie -> 401', (string)$c);
    [$c] = test_login($base, jar(), $newName, 'newpassword456');
    ok($c === 401, 'deactivated user cannot log in', (string)$c);
    [, $j] = call($base, $jo, 'GET', 'users.list');
    $row = array_values(array_filter($j['users'] ?? [], static fn($u) => $u['username'] === $newName))[0] ?? null;
    ok($row !== null && $row['active'] === false, 'list shows user inactive');
    test_lock_clear($env);

    // --- delete
    $del = "{$tag}Del";
    call($base, $jo, 'POST', 'users.create', ['username' => $del, 'display_name' => 'Del', 'role' => 'member', 'password' => 'password123']);
    $jd = jar();
    [$c] = test_login($base, $jd, $del, 'password123');
    [$c2, $j] = call($base, $jo, 'POST', 'users.delete', ['username' => $del]);
    ok($c === 200 && $c2 === 200 && ($j['ok'] ?? false) === true, 'delete -> 200', "$c $c2");
    [$c] = call($base, $jd, 'GET', 'me');
    ok($c === 401, 'deleted user cookie -> 401', (string)$c);
    ok($db->get('users', 'select=id&username=eq.' . rawurlencode($del)) === [], 'deleted user row is gone');

    // --- last-owner protection (only zz owner is the only active owner: users table is otherwise empty)
    // Real Owners (Husna, Firdaus) exist after first-run setup. The test never touches real users, so the
    // last-owner checks only run while the zz owner is the only active Owner; otherwise they are skipped.
    $owners = $db->get('users', 'select=id&role=eq.owner&active=eq.true');
    $realOwners = count($db->get('users', 'select=id&role=eq.owner&active=eq.true&username=not.ilike.zz*'));
    if ($realOwners > 0) {
        echo "[SKIP] last-owner protection: real Owners exist, test would need to deactivate them\n";
    } elseif (count($owners) === 1) {
        [$c1] = call($base, $jo, 'POST', 'users.deactivate', ['username' => $owner['username']]);
        [$c2] = call($base, $jo, 'POST', 'users.delete', ['username' => $owner['username']]);
        [$c3] = call($base, $jo, 'GET', 'me');
        ok($c1 === 409 && $c2 === 409 && $c3 === 200, 'only active Owner cannot deactivate or delete self -> 409', "$c1/$c2/$c3");
    } else {
        ok(false, 'precondition: exactly one active owner for last-owner test', 'found ' . count($owners));
    }
    // two owners: the second may be removed, afterwards the first is protected again
    $o2 = "{$tag}Own2";
    [$c, $j] = call($base, $jo, 'POST', 'users.create', ['username' => $o2, 'display_name' => 'Owner 2', 'role' => 'owner', 'password' => 'password123']);
    ok($c === 200 && ($j['user']['role'] ?? '') === 'owner', 'Owner creates a second Owner', "$c");
    [$c] = call($base, $jo, 'POST', 'users.deactivate', ['username' => $o2]);
    if ($realOwners === 0) {
        [$c2] = call($base, $jo, 'POST', 'users.deactivate', ['username' => $owner['username']]);
        ok($c === 200 && $c2 === 409, 'deactivating one of two Owners ok, then last Owner -> 409', "$c/$c2");
    } else {
        ok($c === 200, 'Owner deactivates another zz Owner', (string)$c);
    }

    // --- password.change (task 9.2), zz member on two jars
    test_lock_clear($env);
    $ja = jar();
    $jb = jar();
    [$c1] = test_login($base, $ja, $member['username'], $member['password']);
    [$c2] = test_login($base, $jb, $member['username'], $member['password']);
    ok($c1 === 200 && $c2 === 200, 'member logs in on jars A and B', "$c1/$c2");
    $pwBefore = users_snapshot($db);
    [$c, $j] = call($base, $ja, 'POST', 'password.change', ['current_password' => 'wrong-password', 'new_password' => 'brandnew789']);
    ok($c === 403 && ($j['error'] ?? '') === 'wrong_password', 'wrong current password -> 403', "$c " . json_encode($j));
    ok(users_snapshot($db) === $pwBefore, 'wrong current password changes nothing');
    [$c] = call($base, $ja, 'POST', 'password.change', ['current_password' => $member['password'], 'new_password' => 'short7']);
    [$c2, $j2] = call($base, $ja, 'POST', 'password.change', ['current_password' => $member['password'], 'new_password' => str_repeat('p', 129)]);
    [$c3, $j3] = call($base, $ja, 'POST', 'password.change', ['current_password' => $member['password'], 'new_password' => $member['password']]);
    ok($c === 400 && $c2 === 400 && $c3 === 400 && str_contains((string)($j2['error'] ?? ''), 'new_password'), 'bad new_password -> 400', "$c/$c2/$c3");
    ok(users_snapshot($db) === $pwBefore, 'invalid new password changes nothing');
    [$c] = call($base, $anon, 'POST', 'password.change', ['current_password' => 'x', 'new_password' => 'brandnew789']);
    ok($c === 401, 'anonymous password.change -> 401', (string)$c);
    [$c] = call($base, $ja, 'GET', 'password.change');
    ok($c === 405, 'GET password.change -> 405', (string)$c);
    test_lock_clear($env);
    sleep(2); // whole-second pwc: move pw_changed_at to a later second than the logins
    [$c, $j, $raw] = call($base, $ja, 'POST', 'password.change', ['current_password' => $member['password'], 'new_password' => 'brandnew789']);
    ok($c === 200 && ($j['ok'] ?? false) === true && !str_contains($raw, '$2y$'), 'password.change -> 200', "$c $raw");
    [$c] = call($base, $ja, 'GET', 'me');
    ok($c === 200, 'jar A still valid after change', (string)$c);
    [$c] = call($base, $jb, 'GET', 'me');
    ok($c === 401, 'jar B -> 401 after change', (string)$c);
    [$c] = test_login($base, jar(), $member['username'], 'brandnew789');
    ok($c === 200, 'new password logs in', (string)$c);
    [$c] = test_login($base, jar(), $member['username'], $member['password']);
    ok($c === 401, 'old password no longer logs in', (string)$c);
    test_lock_clear($env);

    // --- activity log has no secrets
    $logs = $db->get('activity_log', 'select=action,target_id,label,details&action=like.user_*&username=ilike.zz*');
    $blob = json_encode($logs);
    ok(count($logs) >= 5 && !str_contains($blob, '$2y$') && !stripos($blob, 'password_hash') && !str_contains($blob, 'password123') && !str_contains($blob, 'newpassword456'),
        'activity log entries contain no secrets', 'rows=' . count($logs));
} catch (Throwable $e) {
    ok(false, 'users test crashed', $e->getMessage());
} finally {
    test_users_cleanup($db);
    test_lock_clear($env);
    foreach ($jars as $j) {
        @unlink($j);
    }
    $left = count($db->get('users', 'select=id&username=ilike.zz*'));
    ok($left === 0, 'no zz users remain', (string)$left);
}
echo "\nusers.php: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
