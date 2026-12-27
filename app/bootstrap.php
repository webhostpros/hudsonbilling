<?php
declare(strict_types=1);

define('HUDSON_ROOT', dirname(__DIR__));
define('HUDSON_BILLING_VERSION', trim((string) @file_get_contents(HUDSON_ROOT . '/VERSION')) ?: '0.0.0');

if (is_file(HUDSON_ROOT . '/storage/maintenance.flag') && !defined('HUDSON_UPDATER')) {
    // A stale flag from an interrupted update must never keep the store closed.
    if ((time() - (int) filemtime(HUDSON_ROOT . '/storage/maintenance.flag')) < 900) {
        http_response_code(503);
        header('Retry-After: 60');
        header('Content-Type: text/plain; charset=UTF-8');
        exit('We are applying an update. Please try again in a minute.');
    }
}

if (!is_file(HUDSON_ROOT . '/config/local.php')) {
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, "HudsonBilling is not installed yet. Open /install/ in a browser first.\n");
        exit(1);
    }
    header('Location: /install/', true, 302);
    exit;
}

foreach ([
    'settings', 'helpers', 'database', 'mail', 'auth', 'client_admin', 'sms', 'verification', 'help_center',
    'support_email', 'announcements', 'knowledge_base', 'downloads', 'network_issues', 'domains', 'orders',
    'billing', 'renewals', 'addons', 'client_accounts', 'domain_commerce', 'cart', 'paypal', 'vps', 'servers',
    'hosting', 'monitors', 'automation', 'daily_report', 'updates',
] as $hudsonSupportFile) {
    require_once HUDSON_ROOT . '/app/Support/' . $hudsonSupportFile . '.php';
}
unset($hudsonSupportFile);

date_default_timezone_set(hudson_timezone());
// Keep NOW() in the database on the same clock as PHP.
hudson_database()->exec("SET time_zone='" . date('P') . "'");
if (PHP_SAPI !== 'cli') hudson_session_start();
