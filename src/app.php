<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/repo.php';
require_once __DIR__ . '/seed_data.php';

const AUTH_COOKIE = 'wc_auth';
const AUTH_LIFETIME = 60 * 60 * 24 * 30;
const SESSION_SECRET_MIN_BYTES = 32;

const MAX_BODY_BYTES = 4718592; // 4.5 MB

function send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
}

function out(array $data, int $code = 200): never
{
    send_security_headers();
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function b64url_encode(string $s): string
{
    return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
}

function b64url_decode(string $s): ?string
{
    if ($s === '' || preg_match('/^[A-Za-z0-9_-]+$/', $s) !== 1) {
        return null;
    }
    $d = base64_decode(strtr($s, '-_', '+/'), true);
    return $d === false ? null : $d;
}

/** Fixed bcrypt hash verified against when the username is unknown, so both paths cost one password_verify. */
const AUTH_DUMMY_HASH = '$2y$10$sHjJANu/j9n/FN118/KgRuyJSUF4Jq3juBgWLHNFWJxUVyxW1um/a';

/** pwc for a users row: whole-second unix time of pw_changed_at (matches fn_change_password). */
function auth_pwc(array $user): int
{
    $t = isset($user['pw_changed_at']) && is_string($user['pw_changed_at']) ? strtotime($user['pw_changed_at']) : false;
    return $t === false ? 0 : $t;
}

/**
 * Build the signed cookie value: base64url(payload) . "." . base64url(HMAC-SHA256).
 * payload = {uid, role, iat, exp, pwc}. $user needs id, role, pw_changed_at (or pass $pwc to override,
 * e.g. the pwc returned by fn_change_password).
 */
function auth_sign(string $secret, array $user, int $now, int $lifetime = AUTH_LIFETIME, ?int $pwc = null): string
{
    $payload = json_encode([
        'uid' => (string)$user['id'],
        'role' => (string)$user['role'],
        'iat' => $now,
        'exp' => $now + $lifetime,
        'pwc' => $pwc ?? auth_pwc($user),
    ], JSON_THROW_ON_ERROR);
    return b64url_encode($payload) . '.' . b64url_encode(hash_hmac('sha256', $payload, $secret, true));
}

/**
 * Check signature, shape and expiry only. Returns the payload or null.
 * The caller must still load the user (auth_current_user) to check active/pwc/role.
 * @return array{uid:string,role:string,iat:int,exp:int,pwc:int}|null
 */
function auth_verify(string $cookie, string $secret, int $now): ?array
{
    $parts = explode('.', $cookie);
    if (count($parts) !== 2) {
        return null;
    }
    $payload = b64url_decode($parts[0]);
    $sig = b64url_decode($parts[1]);
    if ($payload === null || $sig === null) {
        return null;
    }
    if (!hash_equals(hash_hmac('sha256', $payload, $secret, true), $sig)) {
        return null;
    }
    $d = json_decode($payload, true);
    if (!is_array($d) || !is_string($d['uid'] ?? null) || !is_string($d['role'] ?? null)
        || !is_int($d['iat'] ?? null) || !is_int($d['exp'] ?? null) || !is_int($d['pwc'] ?? null)) {
        return null;
    }
    if ($d['exp'] <= $now) {
        return null;
    }
    return $d;
}

/** True when the DB row still honors a cookie payload: active and pwc not older than pw_changed_at. */
function auth_payload_matches_user(array $payload, ?array $user): bool
{
    return $user !== null && ($user['active'] ?? false) === true && $payload['pwc'] >= auth_pwc($user);
}

/**
 * Verify the request cookie and load the user from the database (no password_hash in the result).
 * Returns the fresh users row, or null for any failure. Role checks must use this row, not the cookie.
 * Throws DbError on database failure.
 * @return array<string,mixed>|null
 */
function auth_current_user(Db $db, string $secret, int $now, ?string $cookie = null): ?array
{
    $cookie ??= $_COOKIE[AUTH_COOKIE] ?? '';
    if (!is_string($cookie) || $cookie === '') {
        return null;
    }
    $payload = auth_verify($cookie, $secret, $now);
    if ($payload === null) {
        return null;
    }
    $user = repo_user_by_id($db, $payload['uid']);
    return auth_payload_matches_user($payload, $user) ? $user : null;
}

/** Public user shape returned to clients. */
function auth_public_user(array $u): array
{
    return [
        'id' => (string)$u['id'],
        'username' => (string)$u['username'],
        'display_name' => (string)$u['display_name'],
        'role' => (string)$u['role'],
    ];
}
function is_https(): bool
{
    $xfp = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]));
    if ($xfp === 'https') {
        return true;
    }
    $h = $_SERVER['HTTPS'] ?? '';
    return $h !== '' && strtolower((string)$h) !== 'off';
}

/** Lowercase scheme://host[:port] with the default port for the scheme removed. Null if unparseable. */
function normalize_origin(string $scheme, string $host): ?string
{
    $scheme = strtolower(trim($scheme));
    $host = strtolower(trim($host));
    if (($scheme !== 'http' && $scheme !== 'https') || $host === '' || preg_match('/[\s\/\\\\@?#]/', $host) === 1) {
        return null;
    }
    $default = $scheme === 'https' ? ':443' : ':80';
    if (str_ends_with($host, $default)) {
        $host = substr($host, 0, -strlen($default));
    }
    return $scheme . '://' . $host;
}

/**
 * Origin check for state-changing requests (Req 14.4). Pure: reads only $server.
 * No Origin header: allowed. Origin present: must equal this request's own origin.
 */
function request_origin_allowed(array $server): bool
{
    if (!array_key_exists('HTTP_ORIGIN', $server)) {
        return true;
    }
    $origin = $server['HTTP_ORIGIN'];
    if (!is_string($origin)) {
        return false;
    }
    $origin = trim($origin);
    if ($origin === '' || strtolower($origin) === 'null') {
        return false;
    }
    $parts = parse_url($origin);
    if ($parts === false || !isset($parts['scheme'], $parts['host'])
        || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
        || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')) {
        return false;
    }
    $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    $theirs = normalize_origin($parts['scheme'], $host);

    $xfp = strtolower(trim(explode(',', (string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    $h = $server['HTTPS'] ?? '';
    $https = $xfp === 'https' || ($h !== '' && strtolower((string)$h) !== 'off');
    $onVercel = getenv('VERCEL') !== false && getenv('VERCEL') !== '';
    if (!$onVercel) {
        foreach (array_keys($server) as $k) {
            if (str_starts_with((string)$k, 'HTTP_X_VERCEL_')) {
                $onVercel = true;
                break;
            }
        }
    }
    $ownHost = '';
    if ($onVercel) {
        $ownHost = trim(explode(',', (string)($server['HTTP_X_FORWARDED_HOST'] ?? ''))[0]);
    }
    if ($ownHost === '') {
        $ownHost = trim((string)($server['HTTP_HOST'] ?? ''));
    }
    $ours = normalize_origin($https ? 'https' : 'http', $ownHost);

    return $theirs !== null && $ours !== null && $theirs === $ours;
}

function auth_set_cookie(string $value, int $expires): void
{
    setcookie(AUTH_COOKIE, $value, [
        'expires' => $expires,
        'path' => '/',
        'secure' => is_https(),
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}

const LOCKOUT_MAX_FAILS = 5;
const LOCKOUT_SECONDS = 300;

/** Client IP: first X-Forwarded-For entry on Vercel, otherwise REMOTE_ADDR. */
function client_ip(array $server): string
{
    $onVercel = getenv('VERCEL') !== false && getenv('VERCEL') !== '';
    if (!$onVercel) {
        foreach (array_keys($server) as $k) {
            if (str_starts_with((string)$k, 'HTTP_X_VERCEL_')) {
                $onVercel = true;
                break;
            }
        }
    }
    if ($onVercel) {
        $first = trim(explode(',', (string)($server['HTTP_X_FORWARDED_FOR'] ?? ''))[0]);
        if ($first !== '') {
            return $first;
        }
    }
    return (string)($server['REMOTE_ADDR'] ?? 'unknown');
}

function lockout_key(string $ip, string $secret): string
{
    return hash_hmac('sha256', $ip, $secret);
}

function env_secret(array $env, string $key): string
{
    $v = $env[$key] ?? null;
    if (!is_string($v) || $v === '') {
        $g = getenv($key);
        $v = ($g !== false && $g !== '') ? $g : ($_ENV[$key] ?? $_SERVER[$key] ?? '');
    }
    return is_string($v) ? $v : '';
}

/**
 * Validate the bootstrap owners list. Returns null when valid, otherwise an error
 * message naming the offending field (e.g. "owners[1].username invalid").
 * Exactly 2 owners; usernames distinct case-insensitively.
 */
function bootstrap_validate_owners(mixed $owners): ?string
{
    if (!is_array($owners) || !array_is_list($owners) || count($owners) !== 2) {
        return 'owners must contain exactly 2 entries';
    }
    $seen = [];
    foreach ($owners as $i => $o) {
        if (!is_array($o)) {
            return "owners[$i] invalid";
        }
        $u = $o['username'] ?? null;
        if (!is_string($u) || !repo_is_username($u)) {
            return "owners[$i].username invalid";
        }
        $d = $o['display_name'] ?? null;
        $dl = is_string($d) ? mb_strlen(trim($d)) : 0;
        if ($dl < 1 || $dl > 50) {
            return "owners[$i].display_name invalid";
        }
        $p = $o['password'] ?? null;
        if (!is_string($p) || mb_strlen($p) < 8 || mb_strlen($p) > 128) {
            return "owners[$i].password invalid";
        }
        $k = strtolower($u);
        if (isset($seen[$k])) {
            return "owners[$i].username duplicate";
        }
        $seen[$k] = true;
    }
    return null;
}

/**
 * First-run bootstrap (Req 5.3, 5.17). Unauthenticated; only works while users is empty.
 * Responses: 400 field error; 409 already_set_up (checked BEFORE the legacy password is
 * verified) or setup_unavailable (APP_PASSWORD_HASH missing); 401 wrong legacy password
 * (shares the per-IP login lockout: 500 ms delay, 429 on the 5th failure); 503 on
 * lockout/DB failure (fail closed).
 * Atomicity: two RPC calls cannot share a transaction, so everything is validated and
 * hashed up front; if owner #2 still fails, owner #1 is deleted (service-role compensation)
 * and 503 is returned.
 */
function handle_bootstrap(Db $db, array $env, string $secret, array $input): never
{
    $now = time();
    $lockKey = lockout_key(client_ip($_SERVER), $secret);
    $lockDb = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY']);
    try {
        $row = $lockDb->lockGet($lockKey);
    } catch (Throwable $e) {
        error_log($e->getMessage());
        out(['ok' => false, 'error' => 'Service unavailable'], 503);
    }
    $fails = (int)($row['fails'] ?? 0);
    $lockUntil = isset($row['lock_until']) && is_string($row['lock_until']) ? strtotime($row['lock_until']) : false;
    if ($lockUntil !== false && $lockUntil > $now) {
        $wait = max(1, min(LOCKOUT_SECONDS, $lockUntil - $now));
        header('Retry-After: ' . $wait);
        out(['ok' => false, 'error' => 'Too many attempts', 'retry_after' => $wait], 429);
    }
    if ($lockUntil !== false) {
        $fails = 0;
    }

    try {
        if (!repo_users_empty($db)) {
            out(['ok' => false, 'error' => 'already_set_up'], 409);
        }
    } catch (DbError $e) {
        out(['ok' => false, 'error' => 'Service unavailable'], 503);
    }

    $legacyHash = (string)($env['APP_PASSWORD_HASH'] ?? '');
    if ($legacyHash === '') {
        out(['ok' => false, 'error' => 'setup_unavailable'], 409);
    }

    $owners = $input['owners'] ?? null;
    $err = bootstrap_validate_owners($owners);
    if ($err !== null) {
        out(['ok' => false, 'error' => $err], 400);
    }
    $legacy = is_string($input['legacy_password'] ?? null) ? $input['legacy_password'] : '';

    if (!password_verify($legacy, $legacyHash)) {
        $locked = false;
        try {
            $fails++;
            if ($fails >= LOCKOUT_MAX_FAILS) {
                $lockDb->lockPut($lockKey, 0, gmdate('c', $now + LOCKOUT_SECONDS));
                $locked = true;
            } else {
                $lockDb->lockPut($lockKey, $fails, null);
            }
        } catch (Throwable $e) {
            error_log($e->getMessage());
            out(['ok' => false, 'error' => 'Service unavailable'], 503);
        }
        usleep(500_000);
        if ($locked) {
            header('Retry-After: ' . LOCKOUT_SECONDS);
            out(['ok' => false, 'error' => 'Too many attempts', 'retry_after' => LOCKOUT_SECONDS], 429);
        }
        out(['ok' => false, 'error' => 'Unauthorized'], 401);
    }

    $hashes = [];
    foreach ($owners as $o) {
        $hashes[] = password_hash($o['password'], PASSWORD_DEFAULT);
    }

    $created = [];
    try {
        $first = $db->rpc('fn_create_user', [
            'p_username' => $owners[0]['username'],
            'p_display_name' => trim($owners[0]['display_name']),
            'p_role' => 'owner',
            'p_password_hash' => $hashes[0],
            'p_user_id' => null,
        ]);
        $created[] = $first;
        $second = $db->rpc('fn_create_user', [
            'p_username' => $owners[1]['username'],
            'p_display_name' => trim($owners[1]['display_name']),
            'p_role' => 'owner',
            'p_password_hash' => $hashes[1],
            'p_user_id' => $first['id'],
        ]);
        $created[] = $second;
    } catch (DbError $e) {
        if ($created === []) {
            if ($e->httpStatus === 403) { // an Owner already exists (race)
                out(['ok' => false, 'error' => 'already_set_up'], 409);
            }
            out(['ok' => false, 'error' => 'Service unavailable'], 503);
        }
        // Owner #1 exists but #2 failed: compensate so setup can be retried.
        try {
            $db->delete('users', 'id=eq.' . rawurlencode((string)$created[0]['id']));
        } catch (Throwable $e2) {
            error_log('bootstrap compensation failed: ' . $e2->getMessage());
        }
        out(['ok' => false, 'error' => 'Service unavailable'], 503);
    }

    try {
        if ($row !== null) {
            $lockDb->lockDelete($lockKey);
        }
    } catch (Throwable $e) {
        error_log($e->getMessage()); // users exist now; do not fail the response
    }
    try {
        $owner1 = repo_user_by_id($db, (string)$created[0]['id']) ?? $created[0];
    } catch (Throwable $e) {
        $owner1 = $created[0]; // pw_changed_at unavailable; pwc falls back to 0 (still valid)
    }
    auth_set_cookie(auth_sign($secret, $owner1, $now), $now + AUTH_LIFETIME);
    out([
        'ok' => true,
        'user' => auth_public_user($created[0]),
        'owners' => array_map('auth_public_user', $created),
    ]);
}

const ITEM_SECTIONS = ['ringkasan' => 'step', 'dokumen' => 'checkbox', 'tempahan' => 'vendor', 'barangan' => 'barang'];
// c done, a Jumlah, d Bayaran 1 (v1 Deposit), b2..b4 Bayaran 2-4, pr keutamaan (1 Segera, 2 Penting, 3 Biasa), dt date, p Harga
const ITEM_FIELD_NAMES = ['c', 'a', 'd', 'b2', 'b3', 'b4', 'pr', 'dt', 'p'];
const ITEM_MAX_FIELDS = 100;
const ITEM_MAX_AMOUNT = 999999999.99;

/** Trim a label and check 1..120 characters. Returns [label|null, error|null]. */
function items_validate_label(mixed $v): array
{
    if (!is_string($v)) {
        return [null, 'label must be 1 to 120 characters'];
    }
    $t = trim($v);
    $n = mb_strlen($t);
    if ($n < 1 || $n > 120) {
        return [null, 'label must be 1 to 120 characters'];
    }
    return [$t, null];
}

/** Validate item.save fields. Returns [fields|null, error|null]; numeric strings are converted to numbers. */
function items_validate_fields(mixed $fields): array
{
    if (!is_array($fields) || ($fields !== [] && array_is_list($fields))) {
        return [null, 'fields must be an object'];
    }
    if ($fields === []) {
        return [null, 'fields must not be empty'];
    }
    if (count($fields) > ITEM_MAX_FIELDS) {
        return [null, 'fields must have at most ' . ITEM_MAX_FIELDS . ' entries'];
    }
    $clean = [];
    foreach ($fields as $k => $v) {
        $k = (string)$k;
        if (!in_array($k, ITEM_FIELD_NAMES, true)) {
            return [null, "field '$k' is not allowed"];
        }
        if ($k === 'c') {
            if (!is_bool($v)) {
                return [null, "field 'c' must be true or false"];
            }
            $clean[$k] = $v;
        } elseif ($k === 'dt') {
            if ($v !== '' && !(is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1
                && checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
                return [null, "field 'dt' must be YYYY-MM-DD or empty"];
            }
            $clean[$k] = $v;
        } elseif ($k === 'pr') {
            if ($v !== null && !(is_int($v) && $v >= 1 && $v <= 3)) {
                return [null, "field 'pr' must be 1, 2, 3 or null"];
            }
            $clean[$k] = $v;
        } else { // a, d, b2, b3, b4, p
            if ($v === null) {
                $clean[$k] = null;
                continue;
            }
            if (is_string($v)) {
                if (preg_match('/^\d{1,9}(\.\d{1,2})?$/', $v) !== 1) {
                    return [null, "field '$k' must be a number from 0 to 999999999.99 with at most 2 decimals"];
                }
                $v = (float)$v;
            }
            if (!(is_int($v) || is_float($v)) || !is_finite((float)$v) || $v < 0 || $v > ITEM_MAX_AMOUNT
                || abs($v * 100 - round($v * 100)) > 1e-6) {
                return [null, "field '$k' must be a number from 0 to 999999999.99 with at most 2 decimals"];
            }
            $clean[$k] = $v;
        }
    }
    return [$clean, null];
}

function items_bad(string $msg): never
{
    out(['ok' => false, 'error' => $msg], 400);
}

function items_id(array $input, string $prefix): string
{
    $id = $input['id'] ?? null;
    if (!is_string($id) || !repo_is_id($id) || !str_starts_with($id, $prefix)) {
        items_bad('id invalid');
    }
    return $id;
}

function items_direction(array $input): string
{
    $d = $input['direction'] ?? null;
    if ($d !== 'up' && $d !== 'down') {
        items_bad('direction must be up or down');
    }
    return $d;
}

function items_section(array $input): string
{
    $s = $input['section'] ?? null;
    if (!is_string($s) || !isset(ITEM_SECTIONS[$s])) {
        items_bad('section invalid');
    }
    return $s;
}

function items_label(array $input): string
{
    [$label, $err] = items_validate_label($input['label'] ?? null);
    if ($err !== null) {
        items_bad($err);
    }
    return $label;
}

/**
 * item.* / group.* actions (Requirements 1, 3, 8, 9). Returns false when $action is not one of them.
 * Every database failure is mapped to the DbError's HTTP status.
 */
function handle_item_action(Db $db, array $me, string $action, string $method, array $input): bool
{
    static $actions = ['item.add', 'item.rename', 'item.delete', 'item.restore', 'item.reorder', 'item.save',
        'item.move', 'group.add', 'group.rename', 'group.delete', 'group.restore', 'group.reorder'];
    if (!in_array($action, $actions, true)) {
        return false;
    }
    if ($method !== 'POST') {
        out(['ok' => false, 'error' => 'Method not allowed'], 405);
    }
    $uid = (string)$me['id'];
    try {
        switch ($action) {
            case 'item.add':
                $section = items_section($input);
                $label = items_validate_label($input['label'] ?? null);
                if ($label[1] !== null) {
                    items_bad($label[1]);
                }
                $gid = $input['group_id'] ?? null;
                if ($gid !== null && (!is_string($gid) || !repo_is_id($gid) || !str_starts_with($gid, 'g_'))) {
                    items_bad('group_id invalid');
                }
                $opt = $input['optional'] ?? false;
                if (!is_bool($opt)) {
                    items_bad('optional must be true or false');
                }
                $item = $db->rpc('fn_add_item', [
                    'p_user_id' => $uid, 'p_group_id' => $gid, 'p_section' => $section,
                    'p_kind' => ITEM_SECTIONS[$section], 'p_label' => $label[0],
                    'p_optional' => $section === 'dokumen' ? $opt : false,
                ]);
                out(['ok' => true, 'item' => $item]);
            case 'group.add':
                $section = items_section($input);
                $g = $db->rpc('fn_add_group', ['p_user_id' => $uid, 'p_section' => $section, 'p_label' => items_label($input)]);
                out(['ok' => true, 'group' => $g]);
            case 'item.rename':
            case 'group.rename':
                $kind = $action === 'item.rename' ? 'item' : 'group';
                $id = items_id($input, $kind === 'item' ? 'i_' : 'g_');
                $label = items_label($input);
                $opt = null;
                if ($kind === 'item' && array_key_exists('optional', $input) && $input['optional'] !== null) {
                    if (!is_bool($input['optional'])) {
                        items_bad('optional must be true or false');
                    }
                    $opt = $input['optional'];
                }
                $db->rpc('fn_rename', ['p_user_id' => $uid, 'p_kind' => $kind, 'p_id' => $id, 'p_label' => $label, 'p_optional' => $opt]);
                out(['ok' => true]);
            case 'item.delete':
            case 'group.delete':
                $kind = $action === 'item.delete' ? 'item' : 'group';
                $r = $db->rpc('fn_soft_delete', ['p_user_id' => $uid, 'p_kind' => $kind, 'p_id' => items_id($input, $kind === 'item' ? 'i_' : 'g_')]);
                out($kind === 'group' ? ['ok' => true, 'item_count' => (int)($r['item_count'] ?? 0)] : ['ok' => true]);
            case 'item.restore':
            case 'group.restore':
                $kind = $action === 'item.restore' ? 'item' : 'group';
                $id = items_id($input, $kind === 'item' ? 'i_' : 'g_');
                $r = $db->rpc('fn_restore', ['p_user_id' => $uid, 'p_kind' => $kind, 'p_id' => $id]);
                out($kind === 'item'
                    ? ['ok' => true, 'item' => ['id' => $id, 'position' => $r['position'] ?? null]]
                    : ['ok' => true, 'item_count' => (int)($r['item_count'] ?? 0), 'position' => $r['position'] ?? null]);
            case 'item.reorder':
            case 'group.reorder':
                $kind = $action === 'item.reorder' ? 'item' : 'group';
                $r = $db->rpc('fn_reorder', [
                    'p_user_id' => $uid, 'p_kind' => $kind,
                    'p_id' => items_id($input, $kind === 'item' ? 'i_' : 'g_'), 'p_direction' => items_direction($input),
                ]);
                out(['ok' => true, 'positions' => $r['positions'] ?? []]);
            case 'item.move':
                $id = items_id($input, 'i_');
                $gid = $input['group_id'] ?? null;
                if (!is_string($gid) || !repo_is_id($gid) || !str_starts_with($gid, 'g_')) {
                    items_bad('group_id invalid');
                }
                $r = $db->rpc('fn_move_item', ['p_user_id' => $uid, 'p_item_id' => $id, 'p_group_id' => $gid]);
                out(['ok' => true, 'item' => $r]);
            case 'item.save':
                $id = items_id($input, 'i_');
                $rev = $input['revision'] ?? null;
                if (!is_int($rev) || $rev < 0) {
                    items_bad('revision must be a non-negative integer');
                }
                [$fields, $err] = items_validate_fields($input['fields'] ?? null);
                if ($err !== null) {
                    items_bad($err);
                }
                $r = $db->rpc('fn_save_item', ['p_user_id' => $uid, 'p_item_id' => $id, 'p_base_revision' => $rev, 'p_fields' => $fields]);
                $applied = (object)($r['applied'] ?? []);
                $revision = (int)($r['revision'] ?? 0);
                $rejected = $r['rejected'] ?? [];
                if (is_array($rejected) && $rejected !== []) {
                    out(['ok' => false, 'error' => 'conflict', 'applied' => $applied, 'revision' => $revision, 'rejected' => (object)$rejected], 409);
                }
                out(['ok' => true, 'applied' => $applied, 'revision' => $revision]);
        }
    } catch (DbError $e) {
        out($e->toArray(), $e->httpStatus);
    }
    return true;
}

const SETTINGS_TEXT_MAX = 200;
const SETTINGS_KEYS = ['akad_date', 'recep_date', 'venue', 'theme', 'sd', 'st'];
/** Returned by `state` when a setting row does not exist yet (never written to the database). */
const SETTINGS_DEFAULTS = ['akad_date' => '2027-05-29', 'venue' => 'Balairaya TPI Larkin', 'theme' => 'All White'];

/** True for a real calendar date written exactly YYYY-MM-DD. */
function settings_is_date(mixed $v): bool
{
    return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) === 1
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * Validate settings.save values (Requirements 4.4, 4.5). Returns [values|null, error|null].
 * akad_date: required real date. recep_date: real date or "" (clears it). venue/theme/sd/st: strings <= 200 chars.
 * Only the keys in SETTINGS_KEYS are accepted; at least one is required.
 */
function settings_validate(mixed $values): array
{
    if (!is_array($values) || $values === [] || array_is_list($values)) {
        return [null, 'values must be a non-empty object'];
    }
    $clean = [];
    foreach ($values as $k => $v) {
        $k = (string)$k;
        if (!in_array($k, SETTINGS_KEYS, true)) {
            return [null, "$k invalid"];
        }
        if ($k === 'akad_date') {
            if (!settings_is_date($v)) {
                return [null, 'akad_date invalid'];
            }
        } elseif ($k === 'recep_date') {
            if ($v !== '' && !settings_is_date($v)) {
                return [null, 'recep_date invalid'];
            }
        } elseif (!is_string($v) || mb_strlen($v) > SETTINGS_TEXT_MAX) {
            return [null, "$k invalid"];
        }
        $clean[$k] = $v;
    }
    return [$clean, null];
}

/** Build the v2 `state` payload. Reads the sync position first so a later sync cannot miss a concurrent write. */
function build_state(Db $db, array $me): array
{
    $position = repo_max_sync_seq($db);
    $groups = repo_groups_list($db);
    $items = repo_items_list($db);
    $settings = repo_settings_list($db);

    $ids = [];
    foreach ([$groups, $items, $settings] as $rows) {
        foreach ($rows as $r) {
            if (is_string($r['updated_by'] ?? null)) {
                $ids[] = $r['updated_by'];
            }
        }
    }
    $names = repo_user_names($db, $ids);
    $name = static fn(array $r): ?string => is_string($r['updated_by'] ?? null) ? ($names[$r['updated_by']] ?? null) : null;

    foreach ($groups as &$g) {
        $g['updated_by_name'] = $name($g);
    }
    unset($g);
    foreach ($items as &$i) {
        $i['updated_by_name'] = $name($i);
    }
    unset($i);

    $map = [];
    foreach (SETTINGS_DEFAULTS as $k => $v) {
        $map[$k] = ['value' => $v, 'revision' => 0, 'updated_by_name' => null, 'updated_at' => null];
    }
    foreach ($settings as $s) {
        $map[(string)$s['key']] = [
            'value' => $s['value'], 'revision' => (int)$s['revision'],
            'updated_by_name' => $name($s), 'updated_at' => $s['updated_at'],
        ];
    }
    return [
        'ok' => true,
        'user' => auth_public_user($me),
        'groups' => $groups,
        'items' => $items,
        'settings' => (object)$map,
        'sync_position' => $position,
        'attachment_counts' => (object)attachment_counts($db),
    ];
}

const RECEIPT_BUCKET = 'receipts';
const RECEIPT_MAX_BYTES = 3145728; // 3 MB after browser compression (target is 1.5 MB)
const RECEIPT_MIMES = ['image/jpeg', 'image/png'];

/**
 * item_id => number of receipts. Returns [] when the attachments table is missing
 * (003_v2_phase2.sql not applied yet) so `state` and `sync` keep working.
 * @return array<string,int>
 */
function attachment_counts(Db $db): array
{
    try {
        $rows = $db->get('attachments', 'select=item_id&limit=10000');
    } catch (DbError $e) {
        return [];
    }
    $c = [];
    foreach ($rows as $r) {
        $k = (string)($r['item_id'] ?? '');
        $c[$k] = ($c[$k] ?? 0) + 1;
    }
    return $c;
}

/** Content signature check: 'image/jpeg', 'image/png' or null. Extension and declared type are ignored. */
function receipt_sniff(string $bytes): ?string
{
    if (strncmp($bytes, "\xFF\xD8\xFF", 3) === 0) {
        return 'image/jpeg';
    }
    if (strncmp($bytes, "\x89PNG\r\n\x1A\n", 8) === 0) {
        return 'image/png';
    }
    return null;
}

/** Original file name kept as metadata only: no path separators or control chars, 1..255 chars. */
function receipt_clean_name(mixed $name): string
{
    $n = is_string($name) ? $name : '';
    $n = preg_replace('/[\x00-\x1F\x7F\/\\\\]+/u', '', $n) ?? '';
    $n = trim(mb_substr($n, 0, 255));
    return $n === '' ? 'resit.jpg' : $n;
}

/**
 * receipt.* and activity.list actions (Phase 2). Any logged-in user may use them.
 * Upload is JSON with base64 data, so the JSON-only POST rule (and CSRF protection) still holds.
 */
function handle_receipt_action(Db $db, array $me, string $action, string $method, array $input): void
{
    static $routes = ['receipt.upload' => 'POST', 'receipt.list' => 'GET', 'receipt.get' => 'GET',
        'receipt.delete' => 'POST', 'activity.list' => 'GET'];
    if (!isset($routes[$action])) {
        return;
    }
    if ($routes[$action] !== $method) {
        out(['ok' => false, 'error' => 'Method not allowed'], 405);
    }
    $uid = (string)$me['id'];
    try {
        if ($action === 'receipt.upload') {
            $itemId = $input['item_id'] ?? null;
            if (!is_string($itemId) || !repo_is_id($itemId) || !str_starts_with($itemId, 'i_')) {
                items_bad('item_id invalid');
            }
            $data = $input['data'] ?? null;
            if (!is_string($data) || $data === '') {
                items_bad('data invalid');
            }
            if (strlen($data) > (int)ceil(RECEIPT_MAX_BYTES * 4 / 3) + 8) {
                out(['ok' => false, 'error' => 'File too large'], 413);
            }
            $bytes = base64_decode($data, true);
            if ($bytes === false || $bytes === '') {
                items_bad('data must be base64');
            }
            if (strlen($bytes) > RECEIPT_MAX_BYTES) {
                out(['ok' => false, 'error' => 'File too large'], 413);
            }
            $mime = receipt_sniff($bytes);
            if ($mime === null) {
                out(['ok' => false, 'error' => 'Only JPG or PNG images are accepted'], 415);
            }
            $item = repo_item_get($db, $itemId);
            if ($item === null || ($item['deleted_at'] ?? null)) {
                out(['ok' => false, 'error' => 'not_found'], 404);
            }
            $path = $itemId . '/' . bin2hex(random_bytes(16)) . ($mime === 'image/png' ? '.png' : '.jpg');
            try {
                $db->storageUpload(RECEIPT_BUCKET, $path, $bytes, $mime);
            } catch (DbError $e) {
                if ($e->httpStatus !== 404) {
                    throw $e;
                }
                // Bucket missing (fresh project): create it private, then retry once.
                $db->storageEnsureBucket(RECEIPT_BUCKET, RECEIPT_MAX_BYTES, RECEIPT_MIMES);
                $db->storageUpload(RECEIPT_BUCKET, $path, $bytes, $mime);
            }
            try {
                $row = $db->rpc('fn_add_attachment', [
                    'p_user_id' => $uid, 'p_item_id' => $itemId, 'p_path' => $path,
                    'p_name' => receipt_clean_name($input['name'] ?? ''), 'p_size' => strlen($bytes), 'p_mime' => $mime,
                ]);
            } catch (DbError $e) {
                try {
                    $db->storageDelete(RECEIPT_BUCKET, [$path]); // no record -> no orphan object
                } catch (DbError $e2) {
                    error_log('receipt compensation failed: ' . $e2->getMessage());
                }
                throw $e;
            }
            unset($row['path']);
            $row['created_by_name'] = $me['display_name'] ?? null;
            out(['ok' => true, 'attachment' => $row]);
        }

        if ($action === 'receipt.list') {
            $itemId = $_GET['item_id'] ?? null;
            if (!is_string($itemId) || !repo_is_id($itemId)) {
                items_bad('item_id invalid');
            }
            $rows = $db->get('attachments', 'select=id,item_id,name,size,mime,created_by,created_at&item_id=eq.'
                . rawurlencode($itemId) . '&order=created_at.asc');
            $names = repo_user_names($db, array_map(static fn($r) => $r['created_by'] ?? null, $rows));
            foreach ($rows as &$r) {
                $r['created_by_name'] = is_string($r['created_by'] ?? null) ? ($names[$r['created_by']] ?? null) : null;
                unset($r['created_by']);
            }
            unset($r);
            out(['ok' => true, 'attachments' => $rows]);
        }

        if ($action === 'receipt.get') {
            $id = $_GET['id'] ?? null;
            if (!is_string($id) || preg_match('/^a_[0-9a-f]{32}$/', $id) !== 1) {
                items_bad('id invalid');
            }
            $rows = $db->get('attachments', 'select=path,mime,name&id=eq.' . $id);
            if ($rows === []) {
                out(['ok' => false, 'error' => 'not_found'], 404);
            }
            $bytes = $db->storageGet(RECEIPT_BUCKET, (string)$rows[0]['path']);
            $mime = receipt_sniff($bytes) ?? 'application/octet-stream';
            header_remove('Content-Type');
            header('Content-Type: ' . $mime);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: private, max-age=300');
            header("Content-Security-Policy: default-src 'none'");
            header('Content-Disposition: inline; filename="resit' . ($mime === 'image/png' ? '.png' : '.jpg') . '"');
            header('Content-Length: ' . strlen($bytes));
            echo $bytes;
            exit;
        }

        if ($action === 'receipt.delete') {
            $id = $input['id'] ?? null;
            if (!is_string($id) || preg_match('/^a_[0-9a-f]{32}$/', $id) !== 1) {
                items_bad('id invalid');
            }
            $rows = $db->get('attachments', 'select=path&id=eq.' . $id);
            if ($rows === []) {
                out(['ok' => false, 'error' => 'not_found'], 404);
            }
            $db->storageDelete(RECEIPT_BUCKET, [(string)$rows[0]['path']]); // object first; on failure the record stays
            $db->rpc('fn_delete_attachment', ['p_user_id' => $uid, 'p_id' => $id]);
            out(['ok' => true]);
        }

        // activity.list: newest first, 100 per page, ?before=<id> for older entries.
        $before = $_GET['before'] ?? null;
        if ($before !== null && (!is_string($before) || preg_match('/^\d{1,18}$/', $before) !== 1)) {
            items_bad('before invalid');
        }
        $rows = repo_activity_list($db, 101, $before === null ? null : (int)$before);
        $more = count($rows) > 100;
        $rows = array_slice($rows, 0, 100);
        $names = repo_user_names($db, array_map(static fn($r) => $r['user_id'] ?? null, $rows));
        $entries = [];
        foreach ($rows as $r) {
            $entries[] = [
                'id' => (int)$r['id'], 'action' => (string)$r['action'], 'label' => $r['label'],
                'target_id' => $r['target_id'], 'details' => $r['details'] ?? (object)[], 'at' => $r['at'],
                'user' => is_string($r['user_id'] ?? null) ? ($names[$r['user_id']] ?? $r['username']) : $r['username'],
            ];
        }
        out(['ok' => true, 'entries' => $entries, 'more' => $more]);
    } catch (DbError $e) {
        out($e->toArray(), $e->httpStatus);
    }
}

const SYNC_MAX_LIMIT = 500;

/**
 * Build the `sync` payload: changes with sync_seq > $since, oldest first, at most $limit rows.
 * Soft-deleted groups/items are returned as deletions [{id, type}] instead of rows.
 */
function build_sync(Db $db, int $since, int $limit): array
{
    $r = repo_sync_read($db, $since, max(1, min(SYNC_MAX_LIMIT, $limit)));
    $ids = [];
    foreach ([$r['groups'], $r['items'], $r['settings']] as $rows) {
        foreach ($rows as $row) {
            if (is_string($row['updated_by'] ?? null)) {
                $ids[] = $row['updated_by'];
            }
        }
    }
    $names = $ids === [] ? [] : repo_user_names($db, $ids);
    $name = static fn(array $row): ?string => is_string($row['updated_by'] ?? null) ? ($names[$row['updated_by']] ?? null) : null;

    $groups = [];
    $items = [];
    $deletions = [];
    foreach ($r['groups'] as $g) {
        if ($g['deleted_at'] ?? null) {
            $deletions[] = ['id' => (string)$g['id'], 'type' => 'group'];
        } else {
            $g['updated_by_name'] = $name($g);
            $groups[] = $g;
        }
    }
    foreach ($r['items'] as $i) {
        if ($i['deleted_at'] ?? null) {
            $deletions[] = ['id' => (string)$i['id'], 'type' => 'item'];
        } else {
            $i['updated_by_name'] = $name($i);
            $items[] = $i;
        }
    }
    $map = [];
    foreach ($r['settings'] as $s) {
        $map[(string)$s['key']] = [
            'value' => $s['value'], 'revision' => (int)$s['revision'],
            'updated_by_name' => $name($s), 'updated_at' => $s['updated_at'],
        ];
    }
    return [
        'ok' => true,
        'groups' => $groups,
        'items' => $items,
        'settings' => (object)$map,
        'deletions' => $deletions,
        'position' => (int)$r['position'],
        'more' => (bool)$r['more'],
        'attachment_counts' => (object)attachment_counts($db),
    ];
}

const MIGRATION_FAILED_MESSAGE = 'Migrasi gagal. Tiada perubahan dibuat.';

/**
 * Build the legacy payload from checklist_state (or $legacyOverride) and run the single atomic
 * fn_migrate_v1 RPC. checklist_state is only read, never modified. Throws on any failure; since the
 * RPC is one transaction, a failure means nothing was applied.
 * @return array<string,mixed> fn_migrate_v1 result (groups_created, items_created, mapped, unmapped, unmapped_keys, ...)
 */
function run_migration(Db $db, array $env, ?string $userId, bool $dryRun, ?string $namespace = null, ?array $legacyOverride = null): array
{
    if ($legacyOverride !== null) {
        $legacy = $legacyOverride;
    } else {
        $sb = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY'], $env['SUPABASE_TABLE'] ?? 'checklist_state');
        $legacy = $sb->all();
    }
    $r = repo_migrate_v1($db, $legacy, $dryRun, $userId, $namespace);
    return is_array($r) ? $r : [];
}

/** migrate / migrate.confirm / migrate.status (Requirements 2.1-2.8, 2.10). Owner only. Returns false for other actions. */
function handle_migrate_action(Db $db, array $env, array $me, string $action, string $method, array $input): bool
{
    $routes = ['migrate' => 'POST', 'migrate.confirm' => 'POST', 'migrate.status' => 'GET'];
    if (!isset($routes[$action]) || $routes[$action] !== $method) {
        return false;
    }
    if (($me['role'] ?? '') !== 'owner') {
        out(['ok' => false, 'error' => 'forbidden'], 403);
    }
    try {
        if ($action === 'migrate') {
            $dry = ($input['dry_run'] ?? false) === true;
            try {
                $result = run_migration($db, $env, (string)$me['id'], $dry);
            } catch (Throwable $e) {
                error_log('migrate failed: ' . $e->getMessage());
                out(['ok' => false, 'error' => 'migration_failed', 'message' => MIGRATION_FAILED_MESSAGE], 502);
            }
            out(['ok' => true, 'result' => $result]);
        }
        $rows = $db->get('meta', 'select=key,value&key=in.(migrated_at,migration_confirmed)');
        $meta = [];
        foreach ($rows as $r) {
            $meta[$r['key']] = $r['value'];
        }
        if ($action === 'migrate.status') {
            $unmapped = $db->get('migration_unmapped', 'select=key&key=not.like.*:*');
            out(['ok' => true, 'migrated_at' => $meta['migrated_at'] ?? null, 'confirmed' => $meta['migration_confirmed'] ?? null,
                'unmapped_count' => count($unmapped)]);
        }
        // migrate.confirm
        if (!array_key_exists('migrated_at', $meta)) {
            out(['ok' => false, 'error' => 'not_migrated'], 409);
        }
        if (isset($meta['migration_confirmed']) && is_array($meta['migration_confirmed'])) {
            out(['ok' => true, 'confirmed_at' => $meta['migration_confirmed']['at'] ?? null]); // idempotent
        }
        $at = gmdate('c');
        $db->post('meta', [['key' => 'migration_confirmed', 'value' => ['at' => $at, 'by' => (string)($me['username'] ?? '')]]],
            'on_conflict=key', ['resolution=merge-duplicates', 'return=minimal']);
        out(['ok' => true, 'confirmed_at' => $at]);
    } catch (DbError $e) {
        out($e->toArray(), $e->httpStatus);
    }
}

/** Validate a display name (trimmed, 1..50 chars). Returns [name|null, error|null]. */
function users_validate_display_name(mixed $v): array
{
    $n = is_string($v) ? mb_strlen(trim($v)) : 0;
    return $n < 1 || $n > 50 ? [null, 'display_name invalid'] : [trim($v), null];
}

/** Validate a password (8..128 chars, not trimmed). */
function users_validate_password(mixed $v): ?string
{
    return is_string($v) && mb_strlen($v) >= 8 && mb_strlen($v) <= 128 ? null : 'password invalid';
}

function users_bad(string $msg): never
{
    out(['ok' => false, 'error' => $msg], 400);
}

function users_username(array $input): string
{
    $u = $input['username'] ?? null;
    if (!is_string($u) || !repo_is_username($u)) {
        users_bad('username invalid');
    }
    return $u;
}

function users_password(array $input): string
{
    $err = users_validate_password($input['password'] ?? null);
    if ($err !== null) {
        users_bad($err);
    }
    return $input['password'];
}

/**
 * users.* actions (Requirements 5.4-5.6, 5.9-5.12, 8.2). Owner only, role from the fresh database row.
 * Returns false when $action is not one of them. Responses never contain a password or hash.
 */
function handle_user_action(Db $db, array $me, string $action, string $method, array $input): bool
{
    static $routes = ['users.list' => 'GET', 'users.create' => 'POST', 'users.reset_password' => 'POST',
        'users.deactivate' => 'POST', 'users.delete' => 'POST'];
    if (!isset($routes[$action])) {
        return false;
    }
    if ($routes[$action] !== $method) {
        out(['ok' => false, 'error' => 'Method not allowed'], 405);
    }
    if (($me['role'] ?? '') !== 'owner') {
        out(['ok' => false, 'error' => 'forbidden'], 403);
    }
    $uid = (string)$me['id'];
    try {
        switch ($action) {
            case 'users.list':
                $users = array_map(static fn(array $u): array => [
                    'id' => (string)$u['id'], 'username' => (string)$u['username'], 'display_name' => (string)$u['display_name'],
                    'role' => (string)$u['role'], 'active' => (bool)$u['active'], 'created_at' => $u['created_at'] ?? null,
                ], repo_users_list($db));
                out(['ok' => true, 'users' => $users]);
            case 'users.create':
                $username = users_username($input);
                [$dn, $err] = users_validate_display_name($input['display_name'] ?? null);
                if ($err !== null) {
                    users_bad($err);
                }
                $role = $input['role'] ?? null;
                if ($role !== 'owner' && $role !== 'member') {
                    users_bad('role invalid');
                }
                $pw = users_password($input);
                $u = $db->rpc('fn_create_user', [
                    'p_username' => $username, 'p_display_name' => $dn, 'p_role' => $role,
                    'p_password_hash' => password_hash($pw, PASSWORD_DEFAULT), 'p_user_id' => $uid,
                ]);
                out(['ok' => true, 'user' => [
                    'id' => (string)$u['id'], 'username' => (string)$u['username'], 'display_name' => (string)$u['display_name'],
                    'role' => (string)$u['role'], 'active' => (bool)$u['active'],
                ]]);
            case 'users.reset_password':
                $username = users_username($input);
                $pw = users_password($input);
                $db->rpc('fn_user_action', ['p_user_id' => $uid, 'p_username' => $username, 'p_action' => 'reset_password',
                    'p_new_hash' => password_hash($pw, PASSWORD_DEFAULT), 'p_role' => null]);
                out(['ok' => true]);
            default: // users.deactivate, users.delete
                $username = users_username($input);
                $db->rpc('fn_user_action', ['p_user_id' => $uid, 'p_username' => $username,
                    'p_action' => substr($action, 6), 'p_new_hash' => null, 'p_role' => null]);
                out(['ok' => true]);
        }
    } catch (DbError $e) {
        out($e->toArray(), $e->httpStatus);
    }
}

/**
 * password.change (Requirements 5.7, 5.8, 5.16), any role. Requires the correct current password (403 otherwise,
 * 500 ms delay, not counted toward the IP lockout because the caller is already authenticated). The hash that was
 * verified is passed to fn_change_password as a compare-and-swap guard. The caller's cookie is reissued with the
 * returned pwc so this session stays valid; other sessions (older pwc) become 401.
 * Known 1-second window: pwc has whole-second resolution and auth_payload_matches_user accepts pwc >= floor(pw_changed_at),
 * so another session issued within the same second as the change stays valid. Accepted; the rule is unchanged.
 */
function handle_password_change(Db $db, array $me, string $secret, array $input): never
{
    $cur = $input['current_password'] ?? null;
    $new = $input['new_password'] ?? null;
    try {
        $row = repo_user_with_hash_by_id($db, (string)$me['id']);
        $hash = is_array($row) && is_string($row['password_hash'] ?? null) ? $row['password_hash'] : '';
        if ($hash === '' || !is_string($cur) || !password_verify($cur, $hash)) {
            usleep(500_000);
            out(['ok' => false, 'error' => 'wrong_password'], 403);
        }
        if (!is_string($new) || mb_strlen($new) < 8 || mb_strlen($new) > 128) {
            out(['ok' => false, 'error' => 'new_password invalid'], 400);
        }
        if ($new === $cur) {
            out(['ok' => false, 'error' => 'new_password must differ'], 400);
        }
        $r = $db->rpc('fn_change_password', [
            'p_user_id' => (string)$me['id'],
            'p_new_hash' => password_hash($new, PASSWORD_DEFAULT),
            'p_old_hash' => $hash,
        ]);
    } catch (DbError $e) {
        if ($e->httpStatus === 403) {
            usleep(500_000);
            out(['ok' => false, 'error' => 'wrong_password'], 403);
        }
        out($e->toArray(), $e->httpStatus);
    }
    $now = time();
    auth_set_cookie(auth_sign($secret, $me, $now, AUTH_LIFETIME, (int)$r['pwc']), $now + AUTH_LIFETIME);
    out(['ok' => true]);
}

function handle_request(): void
{
    send_security_headers();

    $env = load_env(dirname(__DIR__) . '/.env');
    $env['APP_SESSION_SECRET'] = env_secret($env, 'APP_SESSION_SECRET');

    $missing = [];
    foreach (['SUPABASE_URL', 'SUPABASE_SERVICE_KEY', 'APP_SESSION_SECRET'] as $k) {
        if (empty($env[$k])) {
            $missing[] = $k;
        }
    }
    if ($missing) {
        out(['ok' => false, 'error' => 'Server not configured', 'missing' => $missing], 500);
    }
    if (strlen($env['APP_SESSION_SECRET']) < SESSION_SECRET_MIN_BYTES) {
        out(['ok' => false, 'error' => 'Server not configured', 'invalid' => ['APP_SESSION_SECRET']], 500);
    }
    $secret = $env['APP_SESSION_SECRET'];

    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $input = [];
    if ($method !== 'GET' && $method !== 'HEAD' && !request_origin_allowed($_SERVER)) {
        out(['ok' => false, 'error' => 'Forbidden origin'], 403);
    }
    if ($method === 'POST') {
        // JSON content type blocks simple cross-site form posts (plus SameSite=Strict cookie).
        if (!str_starts_with(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'application/json')) {
            out(['ok' => false, 'error' => 'Unsupported media type'], 415);
        }
        $len = $_SERVER['CONTENT_LENGTH'] ?? null;
        if (is_string($len) && ctype_digit($len) && (int)$len > MAX_BODY_BYTES) {
            out(['ok' => false, 'error' => 'Request too large'], 413);
        }
        $raw = file_get_contents('php://input', false, null, 0, MAX_BODY_BYTES + 1);
        if ($raw !== false && strlen($raw) > MAX_BODY_BYTES) {
            out(['ok' => false, 'error' => 'Request too large'], 413);
        }
        $input = json_decode($raw ?: '', true);
        if (!is_array($input)) {
            out(['ok' => false, 'error' => 'Bad JSON'], 400);
        }
    }

    $db = Db::fromEnv($env);

    if ($action === 'login' && $method === 'POST') {
        $now = time();
        $lockKey = lockout_key(client_ip($_SERVER), $secret);
        $lockDb = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY']);
        try {
            $row = $lockDb->lockGet($lockKey);
        } catch (Throwable $e) {
            error_log($e->getMessage());
            out(['ok' => false, 'error' => 'Service unavailable'], 503);
        }
        $fails = (int)($row['fails'] ?? 0);
        $lockUntil = isset($row['lock_until']) && is_string($row['lock_until']) ? strtotime($row['lock_until']) : false;
        if ($lockUntil !== false && $lockUntil > $now) {
            $wait = max(1, min(LOCKOUT_SECONDS, $lockUntil - $now));
            header('Retry-After: ' . $wait);
            out(['ok' => false, 'error' => 'Too many attempts', 'retry_after' => $wait], 429);
        }
        if ($lockUntil !== false) {
            $fails = 0; // expired lock
        }

        $username = is_string($input['username'] ?? null) ? $input['username'] : '';
        $pw = is_string($input['password'] ?? null) ? $input['password'] : '';
        try {
            $user = repo_user_for_login($db, $username);
        } catch (Throwable $e) {
            error_log($e->getMessage());
            out(['ok' => false, 'error' => 'Service unavailable'], 503);
        }
        // Exactly one password_verify on every path (dummy hash for unknown users).
        $hash = is_array($user) && is_string($user['password_hash'] ?? null) && $user['password_hash'] !== ''
            ? $user['password_hash'] : AUTH_DUMMY_HASH;
        $pwOk = password_verify($pw, $hash);
        if ($pwOk && $hash !== AUTH_DUMMY_HASH && ($user['active'] ?? false) === true) {
            try {
                if ($row !== null) {
                    $lockDb->lockDelete($lockKey);
                }
            } catch (Throwable $e) {
                error_log($e->getMessage());
                out(['ok' => false, 'error' => 'Service unavailable'], 503);
            }
            auth_set_cookie(auth_sign($secret, $user, $now), $now + AUTH_LIFETIME);
            out(['ok' => true, 'user' => auth_public_user($user)]);
        }
        $locked = false;
        try {
            $fails++;
            if ($fails >= LOCKOUT_MAX_FAILS) {
                $lockDb->lockPut($lockKey, 0, gmdate('c', $now + LOCKOUT_SECONDS));
                $locked = true;
            } else {
                $lockDb->lockPut($lockKey, $fails, null);
            }
        } catch (Throwable $e) {
            error_log($e->getMessage());
            out(['ok' => false, 'error' => 'Service unavailable'], 503);
        }
        usleep(500_000);
        if ($locked) {
            // Requirement 6 AC1: the 5th failure sets the lock and already returns 429.
            header('Retry-After: ' . LOCKOUT_SECONDS);
            out(['ok' => false, 'error' => 'Too many attempts', 'retry_after' => LOCKOUT_SECONDS], 429);
        }
        out(['ok' => false, 'error' => 'Unauthorized'], 401);
    }

    if ($action === 'bootstrap' && $method === 'POST') {
        handle_bootstrap($db, $env, $secret, $input);
    }

    if ($action === 'logout' && $method === 'POST') {
        auth_set_cookie('', time() - 3600);
        out(['ok' => true]);
    }

    try {
        $me = auth_current_user($db, $secret, time());
        if ($me === null && $action === 'me' && $method === 'GET') {
            out(['ok' => false, 'error' => 'Unauthorized', 'setup_required' => repo_users_empty($db)], 401);
        }
    } catch (Throwable $e) {
        error_log($e->getMessage());
        out(['ok' => false, 'error' => 'Service unavailable'], 503);
    }
    if ($me === null) {
        out(['ok' => false, 'error' => 'Unauthorized'], 401);
    }

    if ($action === 'me' && $method === 'GET') {
        out(['ok' => true, 'user' => auth_public_user($me)]);
    }

    handle_item_action($db, $me, (string)$action, $method, $input);
    handle_user_action($db, $me, (string)$action, $method, $input);
    handle_receipt_action($db, $me, (string)$action, $method, $input);

    if ($action === 'password.change') {
        if ($method !== 'POST') {
            out(['ok' => false, 'error' => 'Method not allowed'], 405);
        }
        handle_password_change($db, $me, $secret, $input);
    }

    if ($action === 'state' && $method === 'GET') {
        try {
            out(build_state($db, $me));
        } catch (DbError $e) {
            out($e->toArray(), $e->httpStatus);
        }
    }

    if ($action === 'sync' && $method === 'GET') {
        $since = $_GET['since'] ?? null;
        if (!is_string($since) || preg_match('/^\d{1,15}$/', $since) !== 1) {
            out(['ok' => false, 'error' => 'since invalid'], 400);
        }
        $limit = SYNC_MAX_LIMIT;
        if (isset($_GET['limit'])) {
            $l = $_GET['limit'];
            if (!is_string($l) || preg_match('/^-?\d{1,15}$/', $l) !== 1) {
                out(['ok' => false, 'error' => 'limit invalid'], 400);
            }
            $limit = max(1, min(SYNC_MAX_LIMIT, (int)$l));
        }
        try {
            out(build_sync($db, (int)$since, $limit));
        } catch (DbError $e) {
            out($e->toArray(), $e->httpStatus);
        }
    }

    if ($action === 'settings.save' && $method === 'POST') {
        [$values, $err] = settings_validate($input['values'] ?? null);
        if ($err !== null) {
            out(['ok' => false, 'error' => $err], 400);
        }
        try {
            $r = $db->rpc('fn_save_settings', ['p_user_id' => (string)$me['id'], 'p_values' => $values]);
        } catch (DbError $e) {
            out($e->toArray(), $e->httpStatus);
        }
        out(['ok' => true, 'values' => (object)($r['values'] ?? []), 'revisions' => (object)($r['revisions'] ?? [])]);
    }

    handle_migrate_action($db, $env, $me, (string)$action, $method, $input);

    // Legacy v1 checklist_state actions, kept as legacy.state / legacy.save until the new UI (task 11) replaces them.
    $legacy = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY'], $env['SUPABASE_TABLE'] ?? 'checklist_state');
    try {
        if ($action === 'legacy.state' && $method === 'GET') {
            out(['ok' => true, 'state' => (object)$legacy->all()]);
        }

        if ($action === 'legacy.save' && $method === 'POST') {
            $changes = $input['changes'] ?? null;
            if (!is_array($changes) || count($changes) > 500) {
                out(['ok' => false, 'error' => 'Invalid changes'], 400);
            }
            $clean = [];
            foreach ($changes as $k => $v) {
                $k = (string)$k;
                if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $k)) {
                    out(['ok' => false, 'error' => 'Invalid key'], 400);
                }
                if ($v !== null && !is_bool($v) && !is_int($v) && !is_float($v) && !(is_string($v) && mb_strlen($v) <= 200)) {
                    out(['ok' => false, 'error' => 'Invalid value'], 400);
                }
                $clean[$k] = $v;
            }
            if ($clean) {
                $legacy->apply($clean);
            }
            out(['ok' => true]);
        }
    } catch (Throwable $e) {
        error_log($e->getMessage());
        out(['ok' => false, 'error' => 'Database error'], 502);
    }

    out(['ok' => false, 'error' => 'Not found'], 404);
}
