<?php
// Final safety net: delete leftover zz test users / activity rows / zz checklist_state keys and report counts.
// Usage: php tests/cleanup.php   (never prints env values)
declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/app.php';
require __DIR__ . '/lib.php';

$env = load_env(__DIR__ . '/../.env');
$db = Db::fromEnv($env);
$left = test_items_cleanup($db); // before users: items/groups.updated_by reference users(id)
$migLeft = test_migrate_cleanup($db); // zz-namespaced migration leftovers
test_users_cleanup($db);
test_lock_clear($env);
try {
    echo 'remaining zz-namespace migration rows: ' . $migLeft . PHP_EOL;
    echo 'meta migrated_at (real) present: ' . count($db->get('meta', 'select=key&key=eq.migrated_at')) . PHP_EOL;
    echo 'non-test groups: ' . count($db->get('groups', 'select=id&id=not.like.g_zz*')) . ', non-test items: ' . count($db->get('items', 'select=id&id=not.like.i_zz*')) . PHP_EOL;
    $legacy = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY'], $env['SUPABASE_TABLE'] ?? 'checklist_state');
    $dels = [];
    foreach (array_keys($legacy->all()) as $k) {
        if (str_starts_with((string)$k, 'zz')) {
            $dels[$k] = null;
        }
    }
    if ($dels) {
        $legacy->apply($dels);
    }
    $zzState = 0;
    foreach (array_keys($legacy->all()) as $k) {
        $zzState += str_starts_with((string)$k, 'zz') ? 1 : 0;
    }
    echo 'remaining zz checklist_state rows: ' . $zzState . PHP_EOL;
    echo 'remaining zz groups: ' . $left['groups'] . ', zz items: ' . $left['items'] . ', zz item/group activity rows: ' . $left['activity'] . PHP_EOL;
    echo 'remaining zz users: ' . count($db->get('users', 'select=id&username=ilike.zz*')) . PHP_EOL;
    echo 'remaining zz activity_log rows: ' . count($db->get('activity_log', 'select=id&username=ilike.zz*')) . PHP_EOL;
    echo 'remaining test-IP login_attempts rows: ' . ((new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY']))->lockGet(test_lock_hash($env)) === null ? 0 : 1) . PHP_EOL;
    echo 'total users rows: ' . count($db->get('users', 'select=id')) . PHP_EOL;
} catch (Throwable $e) {
    echo '[WARN] cleanup report failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
