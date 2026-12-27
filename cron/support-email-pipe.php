#!/usr/bin/env php
<?php
declare(strict_types=1);
/* Point a support mailbox at: |/usr/bin/php /path/to/site/cron/support-email-pipe.php general */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit(1); }
require dirname(__DIR__) . '/app/bootstrap.php';
try {
    $result = hudson_import_support_email((string) ($argv[1] ?? 'general'), (string) file_get_contents('php://stdin'));
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . PHP_EOL);
    exit(in_array($result['status'] ?? '', ['accepted', 'blocked', 'duplicate'], true) ? 0 : 75);
} catch (Throwable $exception) {
    error_log('HudsonBilling support email import failed: ' . $exception->getMessage());
    exit(75);
}
