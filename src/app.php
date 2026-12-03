<?php
declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

const AUTH_COOKIE = 'wc_auth';
const AUTH_LIFETIME = 60 * 60 * 24 * 30;
const SESSION_SECRET_MIN_BYTES = 32;

function out(array $data, int $code = 200): never
{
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

/** Short fingerprint of the password hash; changing the password invalidates cookies. */
function auth_fingerprint(string $pwHash, string $secret): string
{
    return substr(hash_hmac('sha256', $pwHash, $secret), 0, 16);
}

/** Build the signed cookie value: base64url(payload) . "." . base64url(HMAC-SHA256). */
function auth_sign(string $secret, string $pwHash, int $now, int $lifetime = AUTH_LIFETIME): string
{
    $payload = json_encode(
        ['exp' => $now + $lifetime, 'iat' => $now, 'v' => auth_fingerprint($pwHash, $secret)],
        JSON_THROW_ON_ERROR,
    );
    return b64url_encode($payload) . '.' . b64url_encode(hash_hmac('sha256', $payload, $secret, true));
}

function auth_verify(string $cookie, string $secret, string $pwHash, int $now): bool
{
    $parts = explode('.', $cookie);
    if (count($parts) !== 2) {
        return false;
    }
    $payload = b64url_decode($parts[0]);
    $sig = b64url_decode($parts[1]);
    if ($payload === null || $sig === null) {
        return false;
    }
    if (!hash_equals(hash_hmac('sha256', $payload, $secret, true), $sig)) {
        return false;
    }
    $data = json_decode($payload, true);
    if (!is_array($data) || !is_int($data['exp'] ?? null) || !is_string($data['v'] ?? null)) {
        return false;
    }
    if ($data['exp'] <= $now) {
        return false;
    }
    return hash_equals(auth_fingerprint($pwHash, $secret), $data['v']);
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

function handle_request(): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');

    $env = load_env(dirname(__DIR__) . '/.env');
    $env['APP_SESSION_SECRET'] = env_secret($env, 'APP_SESSION_SECRET');

    $missing = [];
    foreach (['SUPABASE_URL', 'SUPABASE_SERVICE_KEY', 'APP_PASSWORD_HASH', 'APP_SESSION_SECRET'] as $k) {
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
    $pwHash = $env['APP_PASSWORD_HASH'];

    $action = $_GET['action'] ?? '';
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $input = [];
    if ($method === 'POST') {
        // JSON content type blocks simple cross-site form posts (plus SameSite=Strict cookie).
        if (!str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
            out(['ok' => false], 415);
        }
        $input = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($input)) {
            out(['ok' => false, 'error' => 'Bad JSON'], 400);
        }
    }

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
            header('Retry-After: ' . ($lockUntil - $now));
            out(['ok' => false, 'error' => 'Too many attempts'], 429);
        }
        if ($lockUntil !== false) {
            $fails = 0; // expired lock
        }

        $pw = is_string($input['password'] ?? null) ? $input['password'] : '';
        if ($pw !== '' && password_verify($pw, $pwHash)) {
            try {
                if ($row !== null) {
                    $lockDb->lockDelete($lockKey);
                }
            } catch (Throwable $e) {
                error_log($e->getMessage());
                out(['ok' => false, 'error' => 'Service unavailable'], 503);
            }
            auth_set_cookie(auth_sign($secret, $pwHash, $now), $now + AUTH_LIFETIME);
            out(['ok' => true]);
        }
        try {
            $fails++;
            if ($fails >= LOCKOUT_MAX_FAILS) {
                $lockDb->lockPut($lockKey, 0, gmdate('c', $now + LOCKOUT_SECONDS));
            } else {
                $lockDb->lockPut($lockKey, $fails, null);
            }
        } catch (Throwable $e) {
            error_log($e->getMessage());
            out(['ok' => false, 'error' => 'Service unavailable'], 503);
        }
        usleep(500_000);
        out(['ok' => false], 401);
    }

    if ($action === 'logout' && $method === 'POST') {
        auth_set_cookie('', time() - 3600);
        out(['ok' => true]);
    }

    $cookie = $_COOKIE[AUTH_COOKIE] ?? '';
    if (!is_string($cookie) || !auth_verify($cookie, $secret, $pwHash, time())) {
        out(['ok' => false, 'error' => 'Unauthorized'], 401);
    }

    $db = new Supabase($env['SUPABASE_URL'], $env['SUPABASE_SERVICE_KEY'], $env['SUPABASE_TABLE'] ?? 'checklist_state');

    try {
        if ($action === 'state' && $method === 'GET') {
            out(['ok' => true, 'state' => (object)$db->all()]);
        }

        if ($action === 'save' && $method === 'POST') {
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
                $db->apply($clean);
            }
            out(['ok' => true]);
        }
    } catch (Throwable $e) {
        error_log($e->getMessage());
        out(['ok' => false, 'error' => 'Database error'], 502);
    }

    out(['ok' => false, 'error' => 'Not found'], 404);
}
