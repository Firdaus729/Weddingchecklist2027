<?php
declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

$env = load_env(__DIR__ . '/../.env');
if (empty($env['SUPABASE_URL']) || empty($env['SUPABASE_SERVICE_KEY']) || empty($env['APP_PASSWORD_HASH'])) {
    out(['ok' => false, 'error' => 'Server not configured'], 500);
}

session_set_cookie_params([
    'lifetime' => 60 * 60 * 24 * 30,
    'path' => '/',
    'secure' => !empty($_SERVER['HTTPS']),
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_name('wc_session');
session_start();

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'];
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
    if (($_SESSION['lock_until'] ?? 0) > $now) {
        out(['ok' => false], 429);
    }
    $pw = is_string($input['password'] ?? null) ? $input['password'] : '';
    if ($pw !== '' && password_verify($pw, $env['APP_PASSWORD_HASH'])) {
        session_regenerate_id(true);
        $_SESSION = ['auth' => true];
        out(['ok' => true]);
    }
    $_SESSION['fails'] = ($_SESSION['fails'] ?? 0) + 1;
    if ($_SESSION['fails'] >= 5) {
        $_SESSION['fails'] = 0;
        $_SESSION['lock_until'] = $now + 300;
    }
    usleep(500_000);
    out(['ok' => false], 401);
}

if ($action === 'logout' && $method === 'POST') {
    $_SESSION = [];
    session_destroy();
    out(['ok' => true]);
}

if (empty($_SESSION['auth'])) {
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
