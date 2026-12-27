<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
try {
    $result = hudson_automation_run('monitor');
    fwrite(STDOUT, date('c') . ' monitor ' . $result['status'] . PHP_EOL);
    exit($result['status'] === 'failed' ? 1 : 0);
} catch (Throwable $exception) {
    fwrite(STDERR, date('c') . ' monitor failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
