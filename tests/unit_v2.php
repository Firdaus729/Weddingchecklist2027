<?php
// v2 data-layer unit + property tests (no server, no network): seed data, legacy-key grammar, sync merge.
// Usage: php tests/unit_v2.php   (PBT seed: UNIT_SEED, cases: UNIT_N)
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/app.php';

$seed = (int)(getenv('UNIT_SEED') ?: random_int(1, 1_000_000));
$N = (int)(getenv('UNIT_N') ?: 200);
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

echo "\n== 1. Seed data ==\n";
$groups = seed_groups();
// Phase 2: Tempahan split by majlis adds two empty groups (x-sanding, x-tandang).
ok(count($groups) === 16, '16 groups (pre-L, pre-P, dl, dp, w, x-sanding, x-tandang, v, b0..b7)', (string)count($groups));
ok(array_column($groups, 'legacy') === ['pre-L', 'pre-P', 'dl', 'dp', 'w', 'x-sanding', 'x-tandang', 'v', 'b0', 'b1', 'b2', 'b3', 'b4', 'b5', 'b6', 'b7'], 'legacy prefixes in order');
$counts = array_map(fn($g) => count($g['items']), $groups);
ok($counts === [6, 6, 13, 19, 4, 0, 0, 22, 5, 7, 7, 7, 8, 7, 7, 7], 'item counts match v1 arrays', json_encode($counts));
$kindsOk = true;
$lenOk = true;
$starOk = true;
foreach ($groups as $g) {
    $kindsOk = $kindsOk && in_array($g['kind'], ['checkbox', 'vendor', 'barang', 'step'], true);
    foreach ($g['items'] as $it) {
        $len = mb_strlen($it['label']);
        $lenOk = $lenOk && $len >= 1 && $len <= 120;
        $starOk = $starOk && $it['label'][0] !== '*';
    }
}
ok($kindsOk, 'all kinds accepted by fn_add_item');
ok($lenOk, 'all item labels are 1..120 chars');
ok($starOk, "no label keeps a leading '*'");
$opt = array_sum(array_map(fn($g) => count(array_filter($g['items'], fn($i) => $i['optional'])), $groups));
ok($opt === 4 + 7 + 0, 'optional count = 4 (docl) + 7 (docp)', (string)$opt);
ok($groups[2]['items'][7]['optional'] === true && $groups[2]['items'][7]['label'] === 'Sijil Akuan Menganut Islam (jika daftar di luar negara) – Asal & 2 salinan', 'DOCL[7] stripped and optional');
$js = seed_json();
ok(is_array(json_decode($js, true)) && str_contains($js, '–') && !str_contains($js, '\u'), 'seed JSON is valid, unescaped unicode');
ok($groups[4]['kind'] === 'vendor' && $groups[7]['kind'] === 'vendor' && $groups[8]['kind'] === 'barang', 'vendor / barang kinds');

echo "\n== 2. Legacy key grammar ==\n";
ok(legacy_key_candidates('step', 'pre-L', 3) === ['pre-L-3' => 'c'], 'step key');
ok(legacy_key_candidates('checkbox', 'dp', 12) === ['dp-12' => 'c'], 'doc key');
ok(legacy_key_candidates('vendor', 'w', 2) === ['w2-c' => 'c', 'w2-a' => 'a', 'w2-d' => 'd'], 'vendor keys');
ok(legacy_key_candidates('vendor', 'v', 21) === ['v21-c' => 'c', 'v21-a' => 'a', 'v21-d' => 'd'], 'vendor keys v21');
ok(legacy_key_candidates('barang', 'b3', 4) === ['b3-4' => 'c', 'b3-4-dt' => 'dt', 'b3-4-p' => 'p'], 'barang keys');
ok(legacy_key_parse('sd')['kind'] === 'setting' && legacy_key_parse('st')['kind'] === 'setting', 'sd/st are settings');
foreach (['', 'x', 'pre-X-1', 'pre-L-', 'w-1-c', 'w1-x', 'b-1', 'b1-', 'sd2', 'dl-1-p', 'v1-c-d'] as $bad) {
    ok(legacy_key_parse($bad) === null, 'unmapped: ' . json_encode($bad));
}
// Property: every key generated for a seeded item parses back to the same (prefix, idx, field).
$bad = 0;
$info = '';
foreach (seed_groups() as $g) {
    foreach (array_keys($g['items']) as $i) {
        foreach (legacy_key_candidates($g['kind'], $g['legacy'], $i) as $key => $field) {
            $p = legacy_key_parse($key);
            if ($p === null || $p['prefix'] !== $g['legacy'] || $p['idx'] !== $i || $p['field'] !== $field) {
                $bad++;
                $info = $key;
            }
        }
    }
}
ok($bad === 0, 'round trip: every candidate key parses back to its item/field', $info);
$bad = 0;
for ($n = 0; $n < $N; $n++) {
    $kind = ['vendor', 'barang', 'step', 'checkbox'][mt_rand(0, 3)];
    $prefix = ['w', 'v', 'b' . mt_rand(0, 7), 'pre-L', 'pre-P', 'dl', 'dp'][mt_rand(0, 6)];
    $idx = mt_rand(0, 40);
    $c = legacy_key_candidates($kind, $prefix, $idx);
    if (count($c) !== count(array_unique(array_keys($c))) || array_unique(array_values($c)) !== array_values($c)) {
        $bad++;
    }
}
ok($bad === 0, "candidates are distinct per item ($N cases)");

echo "\n== 3. Sync merge ==\n";
$row = fn(int $s, string $k = 'id') => [$k => 'x' . $s, 'sync_seq' => $s];
$r = repo_sync_merge([$row(3)], [$row(1), $row(4)], [$row(2, 'key')], 0, 500);
ok($r['position'] === 4 && !$r['more'] && count($r['items']) === 2 && count($r['groups']) === 1 && count($r['settings']) === 1, 'merges all tables, position = max');
$r = repo_sync_merge([], [], [], 7, 500);
ok($r['position'] === 7 && !$r['more'], 'no rows: position stays at since');
$r = repo_sync_merge([$row(2), $row(5)], [$row(1), $row(4)], [$row(3, 'key')], 0, 3);
ok($r['more'] && $r['position'] === 3 && count($r['groups']) === 1 && count($r['items']) === 1 && count($r['settings']) === 1, 'cut at limit, more=true, position = 3rd seq');
$r = repo_sync_merge([$row(1)], [$row(2)], [], 0, 2);
ok(!$r['more'] && $r['position'] === 2, 'exactly limit rows: more=false');
ok(repo_sync_query('a,b', 5, 501) === 'select=a,b&sync_seq=gt.5&order=sync_seq.asc&limit=501', 'sync query string');
// Property: paging by position visits every row exactly once, in order.
$bad = 0;
for ($n = 0; $n < $N; $n++) {
    $total = mt_rand(0, 40);
    $seqs = range(1, $total * 2);
    shuffle($seqs);
    $seqs = array_slice($seqs, 0, $total);
    $t = ['groups' => [], 'items' => [], 'settings' => []];
    $names = array_keys($t);
    foreach ($seqs as $s) {
        $t[$names[mt_rand(0, 2)]][] = ['sync_seq' => $s];
    }
    $limit = mt_rand(1, 10);
    $pos = 0;
    $seen = [];
    for ($guard = 0; $guard < 100; $guard++) {
        $page = [];
        foreach ($t as $name => $rows) {
            $f = array_values(array_filter($rows, fn($x) => $x['sync_seq'] > $pos));
            usort($f, fn($a, $b) => $a['sync_seq'] <=> $b['sync_seq']);
            $page[$name] = array_slice($f, 0, $limit + 1);
        }
        $m = repo_sync_merge($page['groups'], $page['items'], $page['settings'], $pos, $limit);
        foreach (['groups', 'items', 'settings'] as $name) {
            foreach ($m[$name] as $x) {
                $seen[] = $x['sync_seq'];
            }
        }
        $pos = $m['position'];
        if (!$m['more']) {
            break;
        }
    }
    sort($seen);
    $want = $seqs;
    sort($want);
    if ($seen !== $want) {
        $bad++;
    }
}
ok($bad === 0, "paging with limit+1 fetch returns every row exactly once ($N cases)");

echo "\nRESULT: $pass passed, $fail failed (seed=$seed)\n";
exit($fail ? 1 : 0);
