<?php
// Shared helpers for tests that touch the Supabase login_attempts table.
// All local test requests come from 127.0.0.1, so they share one lockout row. We only ever
// touch the row for that IP hash (derived with the test server's APP_SESSION_SECRET).
declare(strict_types=1);

/** ip_hash used by the lockout for requests from 127.0.0.1, or '' if the test secret is unknown. */
function test_lock_hash(array $env = []): string
{
    if (!function_exists('lockout_key')) {
        require_once __DIR__ . '/../src/app.php';
    }
    $secret = getenv('APP_SESSION_SECRET') ?: ($env['APP_SESSION_SECRET'] ?? '');
    return $secret === '' ? '' : lockout_key('127.0.0.1', $secret);
}

/**
 * Insert a throw-away user straight into `users` (service key). Username always starts with 'zz'.
 * Callers MUST call test_users_cleanup() in a finally block: the production DB is shared.
 * @return array{id:string,username:string,password:string}
 */
function test_user_create(Db $db, string $role): array
{
    $username = 'zz_' . $role . '_' . bin2hex(random_bytes(4));
    $password = 'pw-' . bin2hex(random_bytes(8));
    $rows = $db->post('users', [[
        'username' => $username,
        'display_name' => 'ZZ Test ' . $role,
        'role' => $role,
        'password_hash' => password_hash($password, PASSWORD_DEFAULT),
    ]]);
    return ['id' => (string)$rows[0]['id'], 'username' => $username, 'password' => $password];
}

/** Delete every zz% user and the activity_log rows they created. Never throws. */
function test_users_cleanup(Db $db): void
{
    try {
        $ids = array_column($db->get('users', 'select=id&username=ilike.zz*'), 'id');
        if ($ids) {
            $db->delete('activity_log', 'user_id=in.(' . implode(',', $ids) . ')');
        }
        $db->delete('activity_log', 'username=ilike.zz*');
        if ($ids) {
            $db->delete('users', 'id=in.(' . implode(',', $ids) . ')');
        }
    } catch (Throwable $e) {
        echo '[WARN] test user cleanup failed: ' . $e->getMessage() . PHP_EOL;
    }
}

/**
 * HARD delete every zz-labelled group/item (and items of zz groups) plus their activity_log rows.
 * Sections are a fixed set, so item/group tests use real sections with 'zz' labels. Never throws.
 * @return array{groups:int,items:int,activity:int} rows still present afterwards
 */
function test_items_cleanup(Db $db): array
{
    try {
        $gids = array_column($db->get('groups', 'select=id&label=ilike.zz*'), 'id');
        $iids = array_column($db->get('items', 'select=id&label=ilike.zz*'), 'id');
        if ($gids) {
            $iids = array_unique(array_merge($iids, array_column($db->get('items', 'select=id&group_id=in.(' . implode(',', $gids) . ')'), 'id')));
        }
        $all = array_merge($gids, $iids);
        if ($all) {
            $db->delete('activity_log', 'target_id=in.(' . implode(',', $all) . ')');
        }
        if ($iids) {
            $db->delete('items', 'id=in.(' . implode(',', $iids) . ')');
        }
        if ($gids) {
            $db->delete('groups', 'id=in.(' . implode(',', $gids) . ')');
        }
        $left = [
            'groups' => count($db->get('groups', 'select=id&label=ilike.zz*')),
            'items' => count($db->get('items', 'select=id&label=ilike.zz*')),
        ];
        $left['activity'] = $all ? count($db->get('activity_log', 'select=id&target_id=in.(' . implode(',', $all) . ')')) : 0;
        return $left;
    } catch (Throwable $e) {
        echo '[WARN] item cleanup failed: ' . $e->getMessage() . PHP_EOL;
        return ['groups' => -1, 'items' => -1, 'activity' => -1];
    }
}

/** POST login with a cookie jar. @return array{0:int,1:mixed,2:string} code, json, raw */
function test_login(string $base, string $jar, string $username, string $password): array
{
    $ch = curl_init(rtrim($base, '/') . '/api.php?action=login');
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => 'POST', CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_POSTFIELDS => json_encode(['username' => $username, 'password' => $password]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $res = (string)curl_exec($ch);
    return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), json_decode($res, true), $res];
}

/** Delete only the test IP's login_attempts row. Never throws. */
function test_lock_clear(array $env): void
{
    $h = test_lock_hash($env);
    if ($h === '' || empty($env['SUPABASE_URL']) || empty($env['SUPABASE_SERVICE_KEY'])) {
        return;
    }
    try {
        (new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY']))->lockDelete($h);
    } catch (Throwable $e) {
        echo '[WARN] login_attempts cleanup failed: ' . $e->getMessage() . PHP_EOL;
    }
}

/**
 * Hard-delete everything fn_migrate_v1 created under a test namespace (or every zz* namespace when $ns is null).
 * Never throws. @return int rows still present afterwards (-1 on error)
 */
function test_migrate_cleanup(Db $db, ?string $ns = null): int
{
    $g = $ns === null ? 'g_zz*' : "g_{$ns}_*";
    $i = $ns === null ? 'i_zz*' : "i_{$ns}_*";
    $k = $ns === null ? 'zz*:*' : "{$ns}:*";
    $m = $ns === null ? 'migrated_at:zz*' : "migrated_at:{$ns}";
    try {
        $db->delete('items', 'id=like.' . rawurlencode($i));
        $db->delete('groups', 'id=like.' . rawurlencode($g));
        $db->delete('migration_unmapped', 'key=like.' . rawurlencode($k));
        $db->delete('settings', 'key=like.' . rawurlencode($k));
        $db->delete('meta', 'key=like.' . rawurlencode($m));
        return count($db->get('items', 'select=id&id=like.' . rawurlencode($i))) + count($db->get('groups', 'select=id&id=like.' . rawurlencode($g)))
            + count($db->get('migration_unmapped', 'select=key&key=like.' . rawurlencode($k)))
            + count($db->get('settings', 'select=key&key=like.' . rawurlencode($k)))
            + count($db->get('meta', 'select=key&key=like.' . rawurlencode($m)));
    } catch (Throwable $e) {
        echo '[WARN] migrate cleanup failed: ' . $e->getMessage() . PHP_EOL;
        return -1;
    }
}
