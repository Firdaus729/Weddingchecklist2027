<?php
// Local dev router: php -S localhost:8000 -t public dev-router.php
declare(strict_types=1);

$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = rawurldecode($path);

if ($path === '/api.php') {
    require_once __DIR__ . '/src/bootstrap.php';
    require_once __DIR__ . '/src/app.php';
    handle_request();
    return true;
}

$deny = static function (int $code = 404): bool {
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    echo $code === 403 ? 'Forbidden' : 'Not found';
    return true;
};

if (str_contains($path, "\0") || str_starts_with($path, '/src/') || $path === '/src') {
    return $deny(403);
}
foreach (explode('/', $path) as $seg) {
    if ($seg !== '' && $seg[0] === '.') {
        return $deny(404);
    }
}
if (strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php') {
    return $deny(404);
}

if ($path === '/') {
    return false; // serves public/index.html
}

$public = realpath(__DIR__ . '/public');
$real = realpath(__DIR__ . '/public' . $path);
if ($public !== false && $real !== false && is_file($real)
    && str_starts_with($real, $public . DIRECTORY_SEPARATOR)) {
    return false;
}
return $deny(404);
