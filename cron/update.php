<?php
declare(strict_types=1);
/* Command line updates: "php cron/update.php" installs the newest version, "--check" only looks. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('HUDSON_UPDATER', true);
require dirname(__DIR__) . '/app/bootstrap.php';
try {
    $release = hudson_update_check(true);
    if (!$release || version_compare($release['version'], HUDSON_BILLING_VERSION, '<=')) {
        $finished = in_array('--check', $argv, true) ? 0 : hudson_update_migrate();
        exit('Version ' . HUDSON_BILLING_VERSION . ' is the newest version.' . ($finished ? ' The database was updated.' : '') . PHP_EOL);
    }
    if (in_array('--check', $argv, true)) exit('Version ' . $release['version'] . ' is available.' . PHP_EOL);
    echo 'Updating to ' . $release['version'] . PHP_EOL;
    echo 'Version ' . hudson_update_install($release['version']) . ' is installed.' . PHP_EOL;
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
