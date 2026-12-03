<?php
// Usage: php hash-password.php "your password"
if (PHP_SAPI !== 'cli' || empty($argv[1])) {
    fwrite(STDERR, "Usage: php hash-password.php \"your password\"\n");
    exit(1);
}
echo 'APP_PASSWORD_HASH=' . password_hash($argv[1], PASSWORD_DEFAULT) . PHP_EOL;
