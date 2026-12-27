<?php
declare(strict_types=1);

/* Values written by the installer: database login, app key and admin address. */
function hudson_local_config(): array
{
    static $config = null;
    if ($config === null) {
        $loaded = is_file(HUDSON_ROOT . '/config/local.php') ? require HUDSON_ROOT . '/config/local.php' : [];
        $config = is_array($loaded) ? $loaded : [];
    }
    return $config;
}

/*
 * Every setting the software understands. The admin Settings page is built from
 * this list, so a new setting only has to be added here.
 * type: text, email, url, textarea, number, select, toggle, secret, color
 */
function hudson_setting_groups(): array
{
    return [
        'company' => ['label' => 'Company', 'fields' => [
            'company_name' => ['Company name', 'text', 'My Hosting Company'],
            'site_url' => ['Website address', 'url', '', 'The full address of this billing site, such as https://billing.example.com'],
            'support_email' => ['Support email', 'email', '', 'Customers see this address and all email is sent from it.'],
            'admin_email' => ['Notice email', 'email', '', 'Where new order and problem notices go. Leave empty to use the support email.'],
            'company_address' => ['Mailing address', 'textarea', ''],
            'company_phone' => ['Phone number', 'text', ''],
            'main_site_url' => ['Main website', 'url', '', 'Optional. Adds a link back to your main website.'],
            'timezone' => ['Time zone', 'timezone', 'America/New_York'],
        ]],
        'look' => ['label' => 'Look', 'fields' => [
            'site_headline' => ['Front page heading', 'text', 'Reliable hosting for your website'],
            'site_intro' => ['Front page text', 'textarea', 'Choose a plan and get online today.'],
            'logo_url' => ['Logo address', 'text', '', 'Optional. A full address or a path such as /uploads/logo.png. Your company name is shown when empty.'],
            'accent_color' => ['Accent color', 'color', '#fa8705'],
            'menu_links' => ['Extra menu links', 'textarea', '', 'One per line, such as: About | https://example.com/about'],
            'terms_text' => ['Terms of service', 'textarea', '', 'Shown on the Terms page. Have your own terms reviewed before you sell.'],
            'privacy_text' => ['Privacy policy', 'textarea', '', 'Shown on the Privacy page.'],
        ]],
        'orders' => ['label' => 'Orders and billing', 'fields' => [
            'order_prefix' => ['Order number prefix', 'text', 'HB'],
            'currency' => ['Currency', 'select', 'USD', '', ['USD' => 'US dollar', 'EUR' => 'Euro', 'GBP' => 'British pound', 'CAD' => 'Canadian dollar', 'AUD' => 'Australian dollar', 'NZD' => 'New Zealand dollar']],
            'allow_pay_later' => ['Let customers pay later by invoice', 'toggle', '1'],
            'pay_later_days' => ['Days to pay a pay-later invoice', 'number', '7'],
            'auto_activate' => ['Activate paid orders without review', 'toggle', '0', 'When off, you approve each order before it is set up.'],
            'renewal_days' => ['Create renewal invoices this many days early', 'number', '10'],
            'suspend_days' => ['Suspend unpaid services this many days after the due date', 'number', '5', 'Set to 0 to never suspend automatically.'],
            'auto_charge' => ['Charge saved payment methods for renewals', 'toggle', '0', 'Charges a customer\'s saved PayPal payment method on the due date.'],
        ]],
        'paypal' => ['label' => 'PayPal', 'fields' => [
            'paypal_mode' => ['Mode', 'select', 'sandbox', 'Use Sandbox while testing. No real money moves until this is Live.', ['sandbox' => 'Sandbox', 'live' => 'Live']],
            'paypal_client_id' => ['Client ID', 'text', ''],
            'paypal_client_secret' => ['Client secret', 'secret', ''],
            'paypal_webhook_id' => ['Webhook ID', 'text', '', 'Create a webhook in PayPal that points to /api/v1/paypal/webhook/ on this site.'],
        ]],
        'signup' => ['label' => 'Signup', 'fields' => [
            'require_email_verification' => ['Verify email before activation', 'toggle', '1'],
            'require_phone_verification' => ['Verify mobile number before activation', 'toggle', '0', 'Needs a working text message service in Settings.'],
        ]],
        'services' => ['label' => 'Domains and servers', 'fields' => [
            'nameserver_1' => ['Nameserver 1', 'text', '', 'Used for new domain registrations.'],
            'nameserver_2' => ['Nameserver 2', 'text', ''],
            'powerdns_url' => ['PowerDNS API address', 'url', 'http://127.0.0.1:8081/api/v1'],
            'powerdns_key' => ['PowerDNS API key', 'secret', '', 'Optional. Lets customers edit DNS here.'],
            'vps_hostname_domain' => ['VPS hostname domain', 'text', '', 'New VPS servers are named under this domain, such as vps.example.com'],
        ]],
        'updates' => ['label' => 'Updates', 'fields' => [
            'update_url' => ['Update address', 'url', '', 'Where new versions are announced. Leave empty to use the official address.'],
        ]],
    ];
}

function hudson_setting_fields(): array
{
    static $fields = null;
    if ($fields !== null) return $fields;
    $fields = [];
    foreach (hudson_setting_groups() as $group) foreach ($group['fields'] as $key => $field) $fields[$key] = $field;
    return $fields;
}

function hudson_settings(bool $refresh = false): array
{
    static $settings = null;
    if ($settings !== null && !$refresh) return $settings;
    $settings = [];
    $fields = hudson_setting_fields();
    foreach ($fields as $key => $field) $settings[$key] = (string) $field[2];
    try {
        foreach (hudson_database()->query('SELECT setting_key, setting_value FROM settings')->fetchAll() as $row) {
            $key = (string) $row['setting_key'];
            $value = (string) $row['setting_value'];
            if (($fields[$key][1] ?? '') === 'secret' && $value !== '') {
                try {
                    $value = hudson_domain_secret_decrypt($value);
                } catch (Throwable $exception) {
                    error_log('HudsonBilling could not read the saved setting ' . $key . '. Was app_key changed?');
                    $value = '';
                }
            }
            $settings[$key] = $value;
        }
    } catch (Throwable $exception) {
        error_log('HudsonBilling settings could not be loaded: ' . $exception->getMessage());
    }
    return $settings;
}

function hudson_setting(string $key): string
{
    return (string) (hudson_settings()[$key] ?? '');
}

function hudson_setting_on(string $key): bool
{
    return hudson_setting($key) === '1';
}

function hudson_setting_save(string $key, string $value): void
{
    $field = hudson_setting_fields()[$key] ?? null;
    if ($field && $field[1] === 'secret' && $value !== '') $value = hudson_domain_secret_encrypt($value);
    hudson_database()->prepare('INSERT INTO settings (setting_key, setting_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/* Validates and saves one group from the admin Settings page. Returns error messages. */
function hudson_settings_save_group(string $groupKey, array $input): array
{
    $group = hudson_setting_groups()[$groupKey] ?? null;
    if (!$group) return ['Unknown settings group.'];
    $errors = [];
    $values = [];
    foreach ($group['fields'] as $key => $field) {
        [$label, $type] = $field;
        $value = trim((string) ($input[$key] ?? ''));
        if ($type === 'toggle') $value = isset($input[$key]) ? '1' : '0';
        // An empty secret box means "keep what is saved".
        if ($type === 'secret' && $value === '') {
            if (isset($input['clear_' . $key])) $values[$key] = '';
            continue;
        }
        if ($type === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL)) $errors[] = $label . ' is not a valid email address.';
        if ($type === 'url' && $value !== '') {
            $value = rtrim($value, '/');
            if (!filter_var($value, FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $value)) $errors[] = $label . ' must start with http:// or https://';
        }
        if ($type === 'number' && !preg_match('/^\d{1,4}$/', $value)) $errors[] = $label . ' must be a whole number.';
        if ($type === 'color' && !preg_match('/^#[0-9a-f]{6}$/i', $value)) $errors[] = $label . ' must look like #fa8705.';
        if ($type === 'select' && !isset($field[4][$value])) $errors[] = 'Choose a valid ' . strtolower($label) . '.';
        if ($type === 'timezone' && !in_array($value, DateTimeZone::listIdentifiers(), true)) $errors[] = 'Choose a valid time zone.';
        if ($key === 'order_prefix' && !preg_match('/^[A-Z0-9]{1,6}$/', $value = strtoupper($value))) $errors[] = 'The order prefix can be 1 to 6 letters or numbers.';
        if (in_array($key, ['company_name', 'site_url', 'support_email'], true) && $value === '') $errors[] = $label . ' is required.';
        $values[$key] = $value;
    }
    if ($errors) return $errors;
    foreach ($values as $key => $value) hudson_setting_save($key, $value);
    hudson_settings(true);
    return [];
}

/* Private files such as ticket attachments, downloads and backups. Set storage_path in config/local.php to move it. */
function hudson_storage_path(string $folder = ''): string
{
    $base = rtrim((string) (hudson_local_config()['storage_path'] ?? HUDSON_ROOT . '/storage'), '/\\');
    return $folder === '' ? $base : $base . '/' . $folder;
}

function hudson_company(): string
{
    return hudson_setting('company_name') ?: 'HudsonBilling';
}

function hudson_site_url(string $path = ''): string
{
    return rtrim(hudson_setting('site_url'), '/') . '/' . ltrim($path, '/');
}

function hudson_site_host(): string
{
    return (string) (parse_url(hudson_setting('site_url'), PHP_URL_HOST) ?: 'localhost');
}

function hudson_support_email(): string
{
    return hudson_setting('support_email') ?: 'support@' . hudson_site_host();
}

function hudson_admin_email(): string
{
    return hudson_setting('admin_email') ?: hudson_support_email();
}

function hudson_timezone(): string
{
    $zone = hudson_setting('timezone');
    return in_array($zone, DateTimeZone::listIdentifiers(), true) ? $zone : 'UTC';
}

function hudson_currency(): string
{
    return hudson_setting('currency') ?: 'USD';
}

function hudson_currency_symbol(): string
{
    return ['EUR' => '€', 'GBP' => '£', 'CAD' => 'CA$', 'AUD' => 'A$', 'NZD' => 'NZ$'][hudson_currency()] ?? '$';
}

function hudson_money(float|int|string|null $amount, bool $withCode = false): string
{
    $amount = (float) $amount;
    return ($amount < 0 ? '-' : '') . hudson_currency_symbol() . number_format(abs($amount), 2) . ($withCode ? ' ' . hudson_currency() : '');
}

/* Extra menu links from Settings as [label, address]. Lines without a web address or path are skipped. */
function hudson_menu_links(): array
{
    $links = [];
    foreach (preg_split('/\R/', hudson_setting('menu_links')) ?: [] as $line) {
        [$label, $url] = array_map('trim', array_pad(explode('|', $line, 2), 2, ''));
        if ($label !== '' && preg_match('#^(https?://|/(?!/))#i', $url)) $links[] = [$label, $url];
    }
    return $links;
}

function hudson_nameservers(): array
{
    return array_values(array_filter([hudson_setting('nameserver_1'), hudson_setting('nameserver_2')]));
}
