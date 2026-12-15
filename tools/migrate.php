<?php
// CLI migration of v1 checklist_state into v2 tables.
// Usage: php tools/migrate.php (--dry-run | --apply | --status | --confirm) [--namespace=<alnum>]
declare(strict_types=1);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    echo "CLI only.\n";
    exit(1);
}

require __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/app.php';

$usage = "Usage: php tools/migrate.php (--dry-run | --apply | --status | --confirm) [--namespace=<alnum>]\n";
$flags = [];
$namespace = null;
foreach (array_slice($argv, 1) as $a) {
    if (in_array($a, ['--dry-run', '--apply', '--status', '--confirm'], true)) {
        $flags[$a] = true;
    } elseif (preg_match('/^--namespace=([A-Za-z0-9]+)$/', $a, $m)) {
        $namespace = $m[1];
    } else {
        fwrite(STDERR, $usage);
        exit(2);
    }
}
if (count($flags) !== 1) {
    fwrite(STDERR, $usage);
    exit(2);
}

$line = static function (string $k, $v): void {
    if (is_bool($v)) {
        $v = $v ? 'true' : 'false';
    } elseif ($v === null) {
        $v = '-';
    } elseif (is_array($v)) {
        $v = json_encode($v);
    }
    echo $k . ': ' . $v . PHP_EOL;
};

try {
    $env = load_env(__DIR__ . '/../.env');
    $db = Db::fromEnv($env);

    if (isset($flags['--dry-run']) || isset($flags['--apply'])) {
        $dry = isset($flags['--dry-run']);
        try {
            $r = run_migration($db, $env, null, $dry, $namespace);
        } catch (Throwable $e) {
            error_log('migrate failed: ' . get_class($e));
            fwrite(STDERR, "Migrasi gagal. Tiada perubahan dibuat.\n");
            exit(1);
        }
        foreach (['groups_created', 'items_created', 'mapped', 'unmapped'] as $k) {
            $line($k, $r[$k] ?? 0);
        }
        $keys = $r['unmapped_keys'] ?? [];
        $line('unmapped_keys', is_array($keys) ? count($keys) : 0);
        if (is_array($keys)) {
            foreach ($keys as $k) {
                echo '  ' . (is_scalar($k) ? (string)$k : json_encode($k)) . PHP_EOL;
            }
        }
        $line('already_migrated', (bool)($r['already_migrated'] ?? false));
        $line('dry_run', (bool)($r['dry_run'] ?? $dry));
        $line('rolled_back', (bool)($r['rolled_back'] ?? false));
        exit(0);
    }

    $rows = $db->get('meta', 'select=key,value&key=in.(migrated_at,migration_confirmed)');
    $meta = [];
    foreach ($rows as $row) {
        $meta[$row['key']] = $row['value'];
    }

    if (isset($flags['--status'])) {
        $unmapped = $db->get('migration_unmapped', 'select=key&key=not.like.*:*');
        $line('migrated_at', $meta['migrated_at'] ?? null);
        $c = $meta['migration_confirmed'] ?? null;
        $line('confirmed', is_array($c));
        $line('unmapped_count', count($unmapped));
        exit(0);
    }

    // --confirm
    if (!array_key_exists('migrated_at', $meta)) {
        fwrite(STDERR, "Belum dimigrasi (migrated_at tiada).\n");
        exit(1);
    }
    if (isset($meta['migration_confirmed']) && is_array($meta['migration_confirmed'])) {
        $line('confirmed_at', $meta['migration_confirmed']['at'] ?? null);
        exit(0);
    }
    $at = gmdate('c');
    $db->post('meta', [['key' => 'migration_confirmed', 'value' => ['at' => $at, 'by' => 'system']]],
        'on_conflict=key', ['resolution=merge-duplicates', 'return=minimal']);
    $line('confirmed_at', $at);
    exit(0);
} catch (Throwable $e) {
    error_log('migrate cli error: ' . get_class($e));
    fwrite(STDERR, "Ralat. Tiada perubahan dibuat.\n");
    exit(1);
}
