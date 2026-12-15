<?php
declare(strict_types=1);

/**
 * Data access for v2 (PostgREST via Db). Plain reads live here; multi-row writes
 * are RPC functions (see supabase/migrations/002_v2_phase1.sql).
 * Password hashes are only selected by repo_user_for_login(); every other user
 * read uses the safe column list.
 */

const REPO_USER_COLS = 'id,username,display_name,role,active,pw_changed_at,created_at';
const REPO_GROUP_COLS = 'id,section,label,position,deleted_at,updated_by,updated_at,sync_seq';
const REPO_ITEM_COLS = 'id,group_id,section,kind,label,optional,position,data,field_rev,revision,deleted_at,updated_by,updated_at,sync_seq';
const REPO_SETTING_COLS = 'key,value,revision,updated_by,updated_at,sync_seq';
const REPO_ACTIVITY_COLS = 'id,user_id,username,action,target_id,label,details,at';
const REPO_SYNC_DEFAULT_LIMIT = 500;
const REPO_SYNC_MAX_LIMIT = 1000;

function repo_is_uuid(string $s): bool
{
    return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s) === 1;
}

/** Usernames follow ^[A-Za-z0-9._-]{3,30}$ (fn_create_user). */
function repo_is_username(string $s): bool
{
    return preg_match('/^[A-Za-z0-9._-]{3,30}$/', $s) === 1;
}

/** Item ids are 'i_' + hex (optionally namespaced), group ids 'g_' + hex. */
function repo_is_id(string $s): bool
{
    return preg_match('/^[gi]_[A-Za-z0-9_]{1,64}$/', $s) === 1;
}

// ---------------------------------------------------------------- users

/** @return array<string,mixed>|null user row without password_hash */
function repo_user_by_id(Db $db, string $id): ?array
{
    if (!repo_is_uuid($id)) {
        return null;
    }
    $rows = $db->get('users', 'select=' . REPO_USER_COLS . '&id=eq.' . $id . '&limit=1');
    return $rows[0] ?? null;
}

/** Case-insensitive lookup, no password hash. */
function repo_user_by_username(Db $db, string $username): ?array
{
    if (!repo_is_username($username)) {
        return null;
    }
    // '.', '_' and '-' are literal in PostgREST ilike; only '*' is a wildcard and the grammar excludes it.
    $rows = $db->get('users', 'select=' . REPO_USER_COLS . '&username=ilike.' . rawurlencode($username) . '&limit=1');
    return $rows[0] ?? null;
}

/** Login lookup: includes password_hash. Never return this row to a client. */
function repo_user_for_login(Db $db, string $username): ?array
{
    if (!repo_is_username($username)) {
        return null;
    }
    $rows = $db->get('users', 'select=' . REPO_USER_COLS . ',password_hash&username=ilike.' . rawurlencode($username) . '&limit=1');
    return $rows[0] ?? null;
}

/** Row with password_hash by id, for cookie verification and password change. */
function repo_user_with_hash_by_id(Db $db, string $id): ?array
{
    if (!repo_is_uuid($id)) {
        return null;
    }
    $rows = $db->get('users', 'select=' . REPO_USER_COLS . ',password_hash&id=eq.' . $id . '&limit=1');
    return $rows[0] ?? null;
}

/** @return list<array<string,mixed>> */
function repo_users_list(Db $db): array
{
    return $db->get('users', 'select=' . REPO_USER_COLS . '&order=created_at.asc,username.asc');
}

/**
 * display_name for many user ids in ONE query. Unknown ids are absent from the result.
 * @param list<string> $ids
 * @return array<string,string> id => display_name
 */
function repo_user_names(Db $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter($ids, static fn($i) => is_string($i) && repo_is_uuid($i))));
    if ($ids === []) {
        return [];
    }
    $map = [];
    foreach ($db->get('users', 'select=id,display_name&id=in.(' . implode(',', $ids) . ')') as $r) {
        $map[(string)$r['id']] = (string)$r['display_name'];
    }
    return $map;
}

function repo_active_owner_count(Db $db): int
{
    return count($db->get('users', 'select=id&role=eq.owner&active=eq.true'));
}

function repo_users_empty(Db $db): bool
{
    return $db->get('users', 'select=id&limit=1') === [];
}

// ---------------------------------------------------------------- groups / items / settings

/** @return list<array<string,mixed>> */
function repo_groups_list(Db $db, bool $includeDeleted = false): array
{
    $q = 'select=' . REPO_GROUP_COLS . ($includeDeleted ? '' : '&deleted_at=is.null') . '&order=section.asc,position.asc,id.asc';
    return $db->get('groups', $q);
}

/** @return list<array<string,mixed>> */
function repo_items_list(Db $db, bool $includeDeleted = false): array
{
    $q = 'select=' . REPO_ITEM_COLS . ($includeDeleted ? '' : '&deleted_at=is.null') . '&order=section.asc,position.asc,id.asc';
    return $db->get('items', $q);
}

function repo_item_get(Db $db, string $id): ?array
{
    if (!repo_is_id($id)) {
        return null;
    }
    $rows = $db->get('items', 'select=' . REPO_ITEM_COLS . '&id=eq.' . rawurlencode($id) . '&limit=1');
    return $rows[0] ?? null;
}

function repo_group_get(Db $db, string $id): ?array
{
    if (!repo_is_id($id)) {
        return null;
    }
    $rows = $db->get('groups', 'select=' . REPO_GROUP_COLS . '&id=eq.' . rawurlencode($id) . '&limit=1');
    return $rows[0] ?? null;
}

/** @return list<array<string,mixed>> */
function repo_settings_list(Db $db): array
{
    return $db->get('settings', 'select=' . REPO_SETTING_COLS . '&order=key.asc');
}

/** @return array<string,mixed> key => value */
function repo_settings_map(Db $db): array
{
    $map = [];
    foreach (repo_settings_list($db) as $row) {
        $map[(string)$row['key']] = $row['value'];
    }
    return $map;
}

/** Current global sync position: highest sync_seq over groups, items and settings (0 if empty). */
function repo_max_sync_seq(Db $db): int
{
    $max = 0;
    foreach (['groups', 'items', 'settings'] as $t) {
        $rows = $db->get($t, 'select=sync_seq&order=sync_seq.desc&limit=1');
        if ($rows !== []) {
            $max = max($max, (int)$rows[0]['sync_seq']);
        }
    }
    return $max;
}

// ---------------------------------------------------------------- sync

/** PostgREST query for one table: rows after $since, oldest first, at most $limit rows. */
function repo_sync_query(string $cols, int $since, int $limit): string
{
    return 'select=' . $cols . '&sync_seq=gt.' . $since . '&order=sync_seq.asc&limit=' . $limit;
}

/** Clamp a client-supplied limit into 1..REPO_SYNC_MAX_LIMIT. */
function repo_sync_clamp_limit(int $limit): int
{
    return max(1, min(REPO_SYNC_MAX_LIMIT, $limit));
}

/**
 * Merge the (already sync_seq-ordered, limit+1 long at most) rows of the three tables,
 * sort by sync_seq, cut to $limit and report whether rows remain.
 * position = highest sync_seq returned, or $since when nothing is returned.
 * Because sync_seq values are unique across tables, cutting the merged list at $limit
 * never skips a row below the returned position.
 * @return array{groups:list<array>,items:list<array>,settings:list<array>,position:int,more:bool}
 */
function repo_sync_merge(array $groups, array $items, array $settings, int $since, int $limit): array
{
    $limit = repo_sync_clamp_limit($limit);
    $all = [];
    foreach (['groups' => $groups, 'items' => $items, 'settings' => $settings] as $table => $rows) {
        foreach ($rows as $row) {
            $all[] = [(int)$row['sync_seq'], $table, $row];
        }
    }
    usort($all, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    $more = count($all) > $limit;
    $all = array_slice($all, 0, $limit);

    $out = ['groups' => [], 'items' => [], 'settings' => []];
    $position = $since;
    foreach ($all as [$seq, $table, $row]) {
        $out[$table][] = $row;
        $position = max($position, $seq);
    }
    return $out + ['position' => $position, 'more' => $more];
}

/**
 * Read changes after $since from groups, items and settings (deleted rows included
 * so clients can remove them). Fetches limit+1 per table, then merges.
 * @return array{groups:list<array>,items:list<array>,settings:list<array>,position:int,more:bool}
 */
function repo_sync_read(Db $db, int $since, int $limit = REPO_SYNC_DEFAULT_LIMIT): array
{
    $since = max(0, $since);
    $limit = repo_sync_clamp_limit($limit);
    $fetch = $limit + 1;
    return repo_sync_merge(
        $db->get('groups', repo_sync_query(REPO_GROUP_COLS, $since, $fetch)),
        $db->get('items', repo_sync_query(REPO_ITEM_COLS, $since, $fetch)),
        $db->get('settings', repo_sync_query(REPO_SETTING_COLS, $since, $fetch)),
        $since,
        $limit,
    );
}

// ---------------------------------------------------------------- activity

/** Write one activity_log row via fn_log_activity (null user = 'system'). Details must never hold secrets. */
function repo_log_activity(Db $db, ?string $userId, string $action, ?string $targetId, ?string $label, array $details = []): void
{
    $db->rpc('fn_log_activity', [
        'p_user_id' => $userId,
        'p_action' => $action,
        'p_target_id' => $targetId,
        'p_label' => $label,
        'p_details' => (object)$details,
    ]);
}

/**
 * Newest-first activity page. $beforeId pages backwards (id < beforeId).
 * @return list<array<string,mixed>>
 */
function repo_activity_list(Db $db, int $limit = 50, ?int $beforeId = null, ?string $userId = null, ?string $targetId = null): array
{
    $q = 'select=' . REPO_ACTIVITY_COLS . '&order=id.desc&limit=' . max(1, min(200, $limit));
    if ($beforeId !== null) {
        $q .= '&id=lt.' . $beforeId;
    }
    if ($userId !== null && repo_is_uuid($userId)) {
        $q .= '&user_id=eq.' . $userId;
    }
    if ($targetId !== null && repo_is_id($targetId)) {
        $q .= '&target_id=eq.' . rawurlencode($targetId);
    }
    return $db->get('activity_log', $q);
}

// ---------------------------------------------------------------- migration

/** Run fn_migrate_v1 with the PHP seed; $legacy is {v1key: value} (empty object when none). */
function repo_migrate_v1(Db $db, array $legacy, bool $dryRun, ?string $userId, ?string $namespace = null): array
{
    return $db->rpc('fn_migrate_v1', [
        'p_seed' => seed_groups(),
        'p_legacy' => (object)$legacy,
        'p_dry_run' => $dryRun,
        'p_user_id' => $userId,
        'p_namespace' => $namespace,
    ]);
}
