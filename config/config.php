<?php
declare(strict_types=1);

/*
 * Connection details used by the application. Nothing is stored here: the
 * database login lives in config/local.php (written by the installer) and all
 * other values come from Admin > Settings.
 */
return [
    'paths' => ['admin' => trim((string) (hudson_local_config()['admin_path'] ?? 'admin'), '/')],
    'paypal' => [
        'client_id' => hudson_setting('paypal_client_id'),
        'client_secret' => hudson_setting('paypal_client_secret'),
        'webhook_id' => hudson_setting('paypal_webhook_id'),
        'base_url' => hudson_setting('paypal_mode') === 'live' ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com',
    ],
    'api' => [
        'enom_user' => '',
        'enom_key' => '',
        'powerdns_url' => hudson_setting('powerdns_url'),
        'powerdns_key' => hudson_setting('powerdns_key'),
        'hudsonpanel_url' => '',
        'hudsonpanel_key' => '',
    ],
];
