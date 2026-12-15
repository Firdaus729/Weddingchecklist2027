<?php
// Phase 2 tests over HTTP: Bayaran 1-4 and keutamaan fields, item.move, receipts, activity.list.
// Usage: php tests/phase2.php <base_url> <test_password>
// Test data: zz users, zz-labelled groups/items in real sections, HARD deleted in finally,
// plus their receipt objects in the "receipts" bucket. Receipt checks are skipped (not failed)
// while supabase/migrations/003_v2_phase2.sql has not been applied.
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/app.php';
require __DIR__ . '/lib.php';

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8099', '/');
$env = load_env(__DIR__ . '/../.env');
$db = Db::fromEnv($env);

$pass = 0;
$fail = 0;
$skip = 0;
function ok(bool $c, string $name, string $info = ''): void
{
    global $pass, $fail;
    $c ? $pass++ : $fail++;
    echo ($c ? '[PASS] ' : '[FAIL] ') . $name . ($c || $info === '' ? '' : " :: $info") . PHP_EOL;
}
function skip(string $name): void
{
    global $skip;
    $skip++;
    echo "[SKIP] $name" . PHP_EOL;
}

/** @return array{0:int,1:mixed,2:string,3:string} code, json, raw body, content-type */
function call(string $base, string $jar, string $method, string $action, ?array $body = null): array
{
    $ch = curl_init("$base/api.php?action=$action");
    $o = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_HTTPHEADER => []];
    if ($body !== null) {
        $o[CURLOPT_POSTFIELDS] = json_encode($body);
        $o[CURLOPT_HTTPHEADER] = ['Content-Type: application/json'];
    }
    curl_setopt_array($ch, $o);
    $res = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($res, true), $res, (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE)];
}

/** Smallest valid JPEG / PNG files (1x1 px). */
function tiny_jpeg(): string
{
    return base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=');
}
function tiny_png(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
}

$jar = tempnam(sys_get_temp_dir(), 'wcj2');
$jarAnon = tempnam(sys_get_temp_dir(), 'wcj2n');
$tag = 'zz' . bin2hex(random_bytes(3));
$paths = [];
try {
    $u = test_user_create($db, 'member');
    [$c] = test_login($base, $jar, $u['username'], $u['password']);
    ok($c === 200, 'zz member logs in', (string)$c);

    // --- setup: two tempahan groups and one item, one barangan item
    [, $j] = call($base, $jar, 'POST', 'group.add', ['section' => 'tempahan', 'label' => "$tag nikah"]);
    $g1 = $j['group']['id'] ?? '';
    [, $j] = call($base, $jar, 'POST', 'group.add', ['section' => 'tempahan', 'label' => "$tag sanding"]);
    $g2 = $j['group']['id'] ?? '';
    [, $j] = call($base, $jar, 'POST', 'group.add', ['section' => 'barangan', 'label' => "$tag barang"]);
    $g3 = $j['group']['id'] ?? '';
    [, $j] = call($base, $jar, 'POST', 'item.add', ['section' => 'tempahan', 'group_id' => $g1, 'label' => "$tag dewan"]);
    $it = $j['item']['id'] ?? '';
    [, $j] = call($base, $jar, 'POST', 'item.add', ['section' => 'barangan', 'group_id' => $g3, 'label' => "$tag kasut"]);
    $ib = $j['item']['id'] ?? '';
    ok($g1 !== '' && $g2 !== '' && $g3 !== '' && $it !== '' && $ib !== '', 'setup groups and items');

    // --- Bayaran 1-4 and keutamaan
    [$c, $j] = call($base, $jar, 'POST', 'item.save', ['id' => $it, 'revision' => 0,
        'fields' => ['a' => 5000, 'd' => 1000, 'b2' => '500.50', 'b3' => 250, 'b4' => null, 'pr' => 1]]);
    ok($c === 200 && ($j['revision'] ?? 0) === 1, 'save Jumlah, Bayaran 1-4 and keutamaan', json_encode($j));
    $row = $db->get('items', 'select=data&id=eq.' . $it)[0]['data'] ?? [];
    ok(($row['b2'] ?? null) == 500.5 && ($row['b3'] ?? null) == 250 && array_key_exists('b4', $row) && ($row['pr'] ?? null) === 1,
        'stored b2/b3/b4/pr', json_encode($row));
    [$c] = call($base, $jar, 'POST', 'item.save', ['id' => $it, 'revision' => 1, 'fields' => ['pr' => 4]]);
    ok($c === 400, 'keutamaan 4 rejected (400)', (string)$c);
    [$c] = call($base, $jar, 'POST', 'item.save', ['id' => $it, 'revision' => 1, 'fields' => ['b3' => -1]]);
    ok($c === 400, 'negative Bayaran 3 rejected (400)', (string)$c);
    [$c] = call($base, $jar, 'POST', 'item.save', ['id' => $it, 'revision' => 1, 'fields' => ['b5' => 1]]);
    ok($c === 400, 'unknown field b5 rejected (400)', (string)$c);
    [$c, $j] = call($base, $jar, 'POST', 'item.save', ['id' => $it, 'revision' => 1, 'fields' => ['pr' => null]]);
    ok($c === 200, 'keutamaan cleared with null', (string)$c);

    // --- item.move (needs fn_move_item from 003_v2_phase2.sql)
    $hasTable = true;
    try {
        $db->get('attachments', 'select=id&limit=1');
    } catch (DbError $e) {
        $hasTable = false;
    }
    if (!$hasTable) {
        skip('item.move (run supabase/migrations/003_v2_phase2.sql first)');
        goto receipts;
    }
    [$c, $j] = call($base, $jar, 'POST', 'item.move', ['id' => $it, 'group_id' => $g2]);
    $moved = $db->get('items', 'select=group_id,data,revision&id=eq.' . $it)[0] ?? [];
    ok($c === 200 && ($moved['group_id'] ?? '') === $g2, 'item.move changes the group', json_encode($j));
    ok(($moved['data']['a'] ?? null) == 5000 && ($moved['data']['d'] ?? null) == 1000, 'item.move keeps the data');
    [$c] = call($base, $jar, 'POST', 'item.move', ['id' => $it, 'group_id' => $g3]);
    ok($c === 400, 'move to a group in another section rejected (400)', (string)$c);
    [$c] = call($base, $jar, 'POST', 'item.move', ['id' => 'i_' . str_repeat('0', 32), 'group_id' => $g1]);
    ok($c === 404, 'move unknown item -> 404', (string)$c);
    [$c] = call($base, $jar, 'POST', 'item.move', ['id' => $it, 'group_id' => 'nope']);
    ok($c === 400, 'move with bad group id -> 400', (string)$c);

    // --- receipts
    receipts:
    [$c] = call($base, $jarAnon, 'POST', 'receipt.upload', ['item_id' => $it, 'name' => 'x.jpg', 'data' => base64_encode(tiny_jpeg())]);
    ok($c === 401, 'receipt.upload without login -> 401', (string)$c);
    [$c] = call($base, $jar, 'POST', 'receipt.upload', ['item_id' => $it, 'name' => 'x.gif', 'data' => base64_encode("GIF89a\x01\x00")]);
    ok($c === 415, 'non JPG/PNG content rejected (415)', (string)$c);
    [$c] = call($base, $jar, 'POST', 'receipt.upload', ['item_id' => $it, 'name' => 'big.jpg', 'data' => base64_encode("\xFF\xD8\xFF" . str_repeat('a', RECEIPT_MAX_BYTES))]);
    ok($c === 413, 'receipt over 3 MB rejected (413)', (string)$c);
    [$c] = call($base, $jar, 'POST', 'receipt.upload', ['item_id' => $it, 'name' => 'x.jpg', 'data' => '***not base64***']);
    ok($c === 400, 'bad base64 rejected (400)', (string)$c);

    if (!$hasTable) {
        skip('receipt upload/list/get/delete (run supabase/migrations/003_v2_phase2.sql first)');
    } else {
        [$c, $j] = call($base, $jar, 'POST', 'receipt.upload', ['item_id' => $it, 'name' => "../evil\x01name.jpg", 'data' => base64_encode(tiny_jpeg())]);
        $a1 = $j['attachment']['id'] ?? '';
        ok($c === 200 && str_starts_with($a1, 'a_'), 'JPG receipt uploaded', json_encode($j));
        ok(!isset($j['attachment']['path']), 'storage path not returned to the client');
        ok(($j['attachment']['name'] ?? '') === '..evilname.jpg', 'file name stored without separators/control chars', (string)($j['attachment']['name'] ?? ''));
        [$c, $j] = call($base, $jar, 'POST', 'receipt.upload', ['item_id' => $ib, 'name' => 'skrin.png', 'data' => base64_encode(tiny_png())]);
        $a2 = $j['attachment']['id'] ?? '';
        ok($c === 200 && ($j['attachment']['mime'] ?? '') === 'image/png', 'PNG receipt uploaded on a Barangan item', json_encode($j));
        foreach ($db->get('attachments', 'select=path&item_id=in.(' . $it . ',' . $ib . ')') as $r) {
            $paths[] = $r['path'];
        }
        [$c, $j] = call($base, $jar, 'GET', 'receipt.list&item_id=' . $it);
        ok($c === 200 && count($j['attachments'] ?? []) === 1 && ($j['attachments'][0]['created_by_name'] ?? '') !== '', 'receipt.list returns the receipt with uploader', json_encode($j));
        [$c, $j, $raw, $ct] = call($base, $jar, 'GET', 'receipt.get&id=' . $a1);
        ok($c === 200 && $raw === tiny_jpeg() && str_starts_with($ct, 'image/jpeg'), 'receipt.get streams the exact JPEG bytes', "$c $ct " . strlen($raw));
        [$c] = call($base, $jarAnon, 'GET', 'receipt.get&id=' . $a1);
        ok($c === 401, 'receipt.get without login -> 401', (string)$c);
        [$c, $j] = call($base, $jar, 'GET', 'state');
        ok(($j['attachment_counts'][$it] ?? 0) === 1 && ($j['attachment_counts'][$ib] ?? 0) === 1, 'state.attachment_counts', json_encode($j['attachment_counts'] ?? null));
        [$c] = call($base, $jar, 'POST', 'receipt.delete', ['id' => $a1]);
        ok($c === 200, 'receipt.delete', (string)$c);
        [$c] = call($base, $jar, 'GET', 'receipt.get&id=' . $a1);
        ok($c === 404, 'deleted receipt -> 404', (string)$c);
        [$c] = call($base, $jar, 'POST', 'receipt.delete', ['id' => $a1]);
        ok($c === 404, 'delete again -> 404', (string)$c);
        $logged = $db->get('activity_log', 'select=action&target_id=in.(' . $it . ',' . $ib . ')&action=in.(receipt_add,receipt_delete)');
        ok(count($logged) === 3, 'activity log has 2 receipt_add + 1 receipt_delete', (string)count($logged));
    }

    // --- activity.list
    [$c, $j] = call($base, $jar, 'GET', 'activity.list');
    $mine = array_values(array_filter($j['entries'] ?? [], fn($e) => str_starts_with((string)($e['label'] ?? ''), $tag)));
    ok($c === 200 && count($mine) > 0 && isset($j['more']), 'activity.list returns recent entries', $c . ' ' . count($j['entries'] ?? []));
    ok(count($j['entries'] ?? []) <= 100, 'activity.list at most 100 per page');
    $ids = array_column($j['entries'] ?? [], 'id');
    $sorted = $ids;
    rsort($sorted);
    ok($ids === $sorted, 'activity.list newest first');
    if ($ids) {
        [$c, $j2] = call($base, $jar, 'GET', 'activity.list&before=' . end($ids));
        $older = array_column($j2['entries'] ?? [], 'id');
        ok($c === 200 && ($older === [] || max($older) < min($ids)), 'activity.list paging with before', (string)$c);
    }
    [$c] = call($base, $jar, 'GET', 'activity.list&before=abc');
    ok($c === 400, 'bad before -> 400', (string)$c);
    [$c] = call($base, $jarAnon, 'GET', 'activity.list');
    ok($c === 401, 'activity.list without login -> 401', (string)$c);
} catch (Throwable $e) {
    ok(false, 'phase2 test crashed', $e->getMessage());
} finally {
    if ($paths) {
        try {
            $db->storageDelete(RECEIPT_BUCKET, $paths);
        } catch (Throwable $e) {
            echo '[WARN] receipt object cleanup failed: ' . $e->getMessage() . PHP_EOL;
        }
    }
    test_items_cleanup($db); // hard-deletes zz items (attachments rows cascade) and groups
    test_users_cleanup($db);
    test_lock_clear($env);
    @unlink($jar);
    @unlink($jarAnon);
}
echo "phase2.php: $pass passed, $fail failed, $skip skipped\n";
exit($fail ? 1 : 0);
