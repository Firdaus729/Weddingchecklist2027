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
