<?php
declare(strict_types=1);

/*
 * The public demo. Everyone shares one made-up store that starts over every hour.
 * tools/build-demo.php points every outside call at the stand-ins below, so nothing here can reach another service.
 */
const HUDSON_DEMO_MINUTES = 60;
const HUDSON_DEMO_PASSWORD = 'Demo-password-1';
const HUDSON_DEMO_ADMIN = 1;
const HUDSON_DEMO_CUSTOMER = 2;

function hudson_demo_folder(): string
{
    $folder = hudson_storage_path('demo');
    if (!is_dir($folder)) @mkdir($folder, 0750, true);
    return $folder;
}

function hudson_demo_start(): void
{
    header('X-Robots-Tag: noindex, nofollow');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    $visitor = hash_hmac('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? ''), hudson_domain_secret_key());
    // Visitors share the admin area, so nobody's real address or browser may be stored.
    $_SERVER['REMOTE_ADDR'] = '192.0.2.10';
    unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['HTTP_X_REAL_IP'], $_SERVER['HTTP_CF_CONNECTING_IP']);

    $lock = fopen(hudson_demo_folder() . '/lock', 'c');
    if (!$lock) throw new RuntimeException('The demo folder is not writable.');
    if (hudson_demo_due()) {
        flock($lock, LOCK_EX);
        if (hudson_demo_due()) hudson_demo_reset();
    }
    // Held until the page is done, so a reset never happens under someone's feet.
    flock($lock, LOCK_SH);
    $GLOBALS['hudson_demo_lock'] = $lock;
    if (PHP_SAPI === 'cli') return;

    hudson_session_start();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') hudson_demo_guard($visitor);
    // New sign-ups cannot open a real email, so they count as verified.
    hudson_database()->exec('UPDATE users SET email_verified_at=NOW() WHERE email_verified_at IS NULL AND id>100');
    ob_start(static fn (string $page): string => str_replace(HUDSON_ROOT, '/home/example/billing', $page));
}

/* The store starts over an hour after someone changed something, and twice a day anyway to keep the dates fresh. */
function hudson_demo_due(): bool
{
    clearstatcache();
    $folder = hudson_demo_folder();
    if (!is_file($folder . '/started') || trim((string) file_get_contents($folder . '/started')) !== hudson_demo_build()) return true;
    $age = time() - (int) filemtime($folder . '/started');
    return $age > 12 * 3600 || ($age > HUDSON_DEMO_MINUTES * 60 && is_file($folder . '/visits.json'));
}

function hudson_demo_build(): string
{
    return HUDSON_BILLING_VERSION . '-' . filemtime(HUDSON_ROOT . '/app/Support/demo_seed.php');
}

function hudson_demo_reset(): void
{
    set_time_limit(120);
    ignore_user_abort(true);
    $folder = hudson_demo_folder();
    @unlink($folder . '/started');
    foreach (glob($folder . '/*.json') ?: [] as $file) @unlink($file);
    $db = hudson_database();
    // The sample dates use the store's own clock, which the page has not switched to yet.
    date_default_timezone_set('America/New_York');
    $db->exec("SET time_zone='" . date('P') . "'");
    $sql = [];
    foreach (['schema', 'seed'] as $name) $sql[$name] = (string) file_get_contents(HUDSON_ROOT . '/database/' . $name . '.sql');
    $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    $quote = static fn (string $table): string => '`' . str_replace('`', '``', $table) . '`';
    $shape = hash('sha256', $sql['schema']);
    // Rebuilding every table is slow, so it only happens when a new version changed them.
    if (!$tables || trim((string) @file_get_contents($folder . '/tables')) !== $shape) {
        $db->exec('SET FOREIGN_KEY_CHECKS=0');
        foreach ($tables as $table) $db->exec('DROP TABLE ' . $quote((string) $table));
        hudson_sql_run($db, $sql['schema']);
        foreach (hudson_update_migrations_pending() as $migration) $db->prepare('INSERT INTO schema_migrations(migration)VALUES(?)')->execute([$migration]);
        // Visitors who sign up get numbers well away from the sample customers.
        $db->exec('ALTER TABLE users AUTO_INCREMENT=101');
        $db->exec('ALTER TABLE customer_number_sequence AUTO_INCREMENT=1101');
        file_put_contents($folder . '/tables', $shape);
        $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    }
    require_once HUDSON_ROOT . '/app/Support/demo_seed.php';
    $db->beginTransaction();
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($tables as $table) if ($table !== 'schema_migrations') $db->exec('DELETE FROM ' . $quote((string) $table));
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
    // Changing a table would end the transaction early, and the numbers are already set.
    hudson_sql_run($db, (string) preg_replace('/^ALTER .*$/m', '', $sql['seed']));
    hudson_demo_seed($db);
    $db->commit();
    hudson_settings(true);
    hudson_registrar_rows(true);
    file_put_contents($folder . '/started', hudson_demo_build());
}

/* What visitors may not do, because everyone shares this store or because it only makes sense on a real one. */
function hudson_demo_guard(string $visitor): void
{
    $action = (string) ($_POST['action'] ?? '');
    $locked = [
        'save_settings', 'save_server', 'save_registrar', 'save_new_registrar', 'save_sms_settings', 'install_update', 'finish_update', 'restore_update',
        'save_support_settings', 'save_support_department', 'save_automation', 'profile_photo', 'save_hosting_draft',
    ];
    $counts = hudson_demo_state('visits', static function (array $counts) use ($visitor): array {
        $key = substr($visitor, 0, 16) . '-' . intdiv(time(), 600);
        $counts[$key] = ($counts[$key] ?? 0) + 1;
        $counts['now'] = $counts[$key];
        return $counts;
    });
    if ($counts['now'] > 150) hudson_demo_refuse('That was a lot of clicks. Please wait a few minutes and try again.');
    if (in_array($action, $locked, true)) hudson_demo_refuse('This page is only for looking in the demo. In your own copy, you can change everything here.');
    foreach ($_FILES as $file) foreach ((array) ($file['name'] ?? []) as $name) if ($name !== '') hudson_demo_refuse('Uploads are turned off in the demo.');
    // The test button sits in the server form. Only its number matters, and the address in the form is ignored.
    if ($action === 'test_server') $_POST = array_intersect_key($_POST, ['action' => 1, 'csrf_token' => 1, 'id' => 1, 'server_id' => 1]);
    array_walk_recursive($_POST, static function (mixed &$value, mixed $key): void {
        if (!is_string($value) || $value === '') return;
        // Real passwords and email addresses are never kept.
        if (stripos((string) $key, 'password') !== false) $value = HUDSON_DEMO_PASSWORD;
        else $value = preg_replace('/([A-Z0-9._%+-]+)@(?!example\.(?:com|net|org)\b)[A-Z0-9.-]+\.[A-Z]{2,}/i', '$1@example.com', $value) ?? '';
        if (preg_match('#(?:https?:)?//[a-z0-9]|www\.|<\s*(?:script|a|img|iframe|style|form|object|embed|svg|meta|link|base)\b#i', html_entity_decode($value))) hudson_demo_refuse('Links and code are turned off in the demo.');
    });
}

function hudson_demo_refuse(string $message): never
{
    if (!isset($_POST['csrf_token']) || str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code(422);
        header('Content-Type: application/json; charset=UTF-8');
        exit(json_encode(['error' => $message]));
    }
    hudson_demo_note($message);
    $from = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $path = '/' . ltrim((string) ($from['path'] ?? ''), '/');
    header('Location: ' . $path . (isset($from['query']) ? '?' . $from['query'] : ''), true, 303);
    exit;
}

function hudson_demo_note(string $message): void
{
    if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) $_SESSION['demo_notes'][] = $message;
}

/* Small facts the pretend services have to remember until the next reset. */
function hudson_demo_state(string $name, ?callable $change = null): array
{
    $handle = fopen(hudson_demo_folder() . '/' . $name . '.json', 'c+');
    if (!$handle) return [];
    flock($handle, $change ? LOCK_EX : LOCK_SH);
    $data = json_decode((string) stream_get_contents($handle), true);
    $data = is_array($data) ? $data : [];
    if ($change) {
        $data = $change($data);
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) json_encode($data));
    }
    fclose($handle);
    return $data;
}

function hudson_demo_enter(string $where): never
{
    if ($where !== 'store') {
        $id = $where === 'admin' ? HUDSON_DEMO_ADMIN : HUDSON_DEMO_CUSTOMER;
        $db = hudson_database();
        // Someone may have cancelled or deleted this login while trying things out.
        $db->prepare("UPDATE users SET status='active',role=? WHERE id=?")->execute([$where === 'admin' ? 'admin' : 'customer', $id]);
        $query = $db->prepare('SELECT 1 FROM users WHERE id=?');
        $query->execute([$id]);
        if (!$query->fetchColumn()) {
            @unlink(hudson_demo_folder() . '/started');
            header('Location: /demo/' . $where, true, 303);
            exit;
        }
        session_regenerate_id(true);
        unset($_SESSION['admin_user_id']);
        $_SESSION['user_id'] = $id;
    }
    header('Location: ' . ['admin' => hudson_admin_url(), 'customer' => '/account/', 'store' => '/'][$where], true, 303);
    exit;
}

function hudson_demo_bar(): void
{
    $user = hudson_current_user();
    $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    $here = str_starts_with($path, '/admin') ? 'admin' : (str_starts_with($path, '/account') && $user && $user['role'] === 'customer' ? 'customer' : 'store');
    echo '<div class="demo-bar"><strong>HudsonBilling demo</strong><nav aria-label="Demo">';
    foreach (['store' => 'Store', 'customer' => 'Customer account', 'admin' => 'Admin area'] as $key => $label) echo '<a href="/demo/' . $key . '"' . ($key === $here ? ' class="is-on"' : '') . '>' . $label . '</a>';
    echo '</nav><p>Everything is made up, shared with other visitors, and starts over every hour.</p>';
    $notes = array_values(array_unique((array) ($_SESSION['demo_notes'] ?? [])));
    unset($_SESSION['demo_notes']);
    foreach (array_slice($notes, 0, 3) as $note) echo '<p class="demo-note" role="status">' . hudson_escape($note) . '</p>';
    if (count($notes) > 3) echo '<p class="demo-note">And ' . (count($notes) - 3) . ' more messages like these.</p>';
    echo '</div>';
}

function hudson_demo_panel_page(): never
{
    hudson_page_start(['title' => 'Control panel | ' . hudson_company(), 'description' => 'Control panel.', 'canonical' => hudson_site_url(), 'page' => 'demo', 'robots' => 'noindex']);
    echo '<main id="main-content"><section class="store-hero"><div class="container"><h1>HudsonPanel opens here</h1><p class="lead">In your own store, this button signs the customer straight in to their hosting control panel, with no second password.</p><p><a class="button" href="/demo/customer">Back to the customer account</a></p></div></section></main>';
    hudson_page_end();
    exit;
}

/* ---- Email and uploads ---- */

function hudson_demo_mail(string $to, string $subject, string $message, array|string $headers = '', string $params = ''): bool
{
    hudson_demo_note('Your store would now email ' . $to . ': ' . (mb_decode_mimeheader($subject) ?: 'a message'));
    return true;
}

function hudson_demo_move_uploaded_file(string $from, string $to): bool
{
    return false;
}

/* ---- Outside services ---- */

final class HudsonDemoRequest
{
    public array $options = [];
    public int $status = 0;

    public function __construct(public string $url)
    {
    }
}

function hudson_demo_curl_init(?string $url = null): HudsonDemoRequest { return new HudsonDemoRequest((string) $url); }
function hudson_demo_curl_setopt(HudsonDemoRequest $request, int $option, mixed $value): bool { $request->options[$option] = $value; return true; }
function hudson_demo_curl_setopt_array(HudsonDemoRequest $request, array $options): bool { $request->options = $options + $request->options; return true; }
function hudson_demo_curl_error(HudsonDemoRequest $request): string { return ''; }
function hudson_demo_curl_close(HudsonDemoRequest $request): void {}
function hudson_demo_curl_getinfo(HudsonDemoRequest $request, ?int $option = null): mixed
{
    return match ($option) { CURLINFO_RESPONSE_CODE => $request->status, CURLINFO_TOTAL_TIME => 0.084, default => '' };
}

function hudson_demo_curl_exec(HudsonDemoRequest $request): string|bool
{
    $options = $request->options;
    $body = $options[CURLOPT_POSTFIELDS] ?? '';
    $method = (string) ($options[CURLOPT_CUSTOMREQUEST] ?? (!empty($options[CURLOPT_POST]) ? 'POST' : 'GET'));
    if (is_string($body)) {
        $fields = json_decode($body, true);
        if (!is_array($fields)) parse_str($body, $fields);
    } else $fields = (array) $body;
    $parts = parse_url($request->url);
    parse_str((string) ($parts['query'] ?? ''), $query);
    [$request->status, $reply] = hudson_demo_reply($method, (string) ($parts['host'] ?? ''), (string) ($parts['path'] ?? '/'), $query, $fields);
    $text = (string) json_encode($reply);
    if (isset($options[CURLOPT_WRITEFUNCTION])) return $options[CURLOPT_WRITEFUNCTION]($request, $text) === strlen($text);
    return $text;
}

function hudson_demo_reply(string $method, string $host, string $path, array $query, array $fields): array
{
    if (str_contains($host, 'paypal')) return hudson_demo_paypal($method, $path, $fields);
    if ($host === '127.0.0.1') return hudson_demo_powerdns($method, $path, $fields);
    if (str_contains($host, 'twilio') || str_contains($host, 'telnyx')) {
        hudson_demo_note('Text message to ' . ($fields['To'] ?? $fields['to'] ?? 'the customer') . ': ' . ($fields['Body'] ?? $fields['text'] ?? ''));
        return str_contains($host, 'twilio') ? [201, ['sid' => 'SM' . bin2hex(random_bytes(16)), 'status' => 'queued']] : [200, ['data' => ['id' => bin2hex(random_bytes(16))]]];
    }
    if (isset($query['act'])) return hudson_demo_virtualizor($query, $fields);
    if (str_starts_with($path, '/api/v1/')) return hudson_demo_hudsonpanel($method, $path, $fields);
    if (str_contains($path, 'release.json')) return [200, ['version' => HUDSON_BILLING_VERSION, 'php' => '8.2', 'date' => date('Y-m-d'), 'notes' => [], 'url' => 'https://example.com/hudsonbilling.zip', 'sha256' => str_repeat('0', 64)]];
    return [200, ['ok' => true]];
}

function hudson_demo_hudsonpanel(string $method, string $path, array $fields): array
{
    $db = hudson_database();
    $plans = [[1, 'Starter'], [2, 'Business'], [3, 'Pro']];
    if (str_ends_with($path, '/accounts/count')) return [200, ['count' => (int) $db->query("SELECT COUNT(*) FROM hosting_accounts WHERE status<>'cancelled'")->fetchColumn()]];
    if (str_ends_with($path, '/plans')) return [200, ['provisioning_field' => 'plan_id', 'plans' => array_map(static fn (array $plan): array => ['id' => $plan[0], 'name' => $plan[1], 'slug' => strtolower($plan[1])], $plans)]];
    if ($method === 'POST' && str_ends_with($path, '/accounts')) return [200, ['id' => random_int(20000, 99999999), 'status' => 'active', 'plan' => ['id' => (int) ($fields['plan_id'] ?? 0)]]];
    if (str_ends_with($path, '/sso')) return [200, ['url' => rtrim(hudson_site_url(), '/') . '/hosting-platform/sso/' . bin2hex(random_bytes(24))]];
    if (str_ends_with($path, '/plan')) return [200, ['plan' => ['id' => (int) ($fields['plan_id'] ?? 0)]]];
    if (str_ends_with($path, '/suspend')) return [200, ['status' => 'suspended']];
    if (preg_match('#/accounts/([^/]+)$#', $path, $match)) {
        $query = $db->prepare('SELECT status FROM hosting_accounts WHERE provider_account_id=?');
        $query->execute([rawurldecode($match[1])]);
        return [200, ['id' => (int) $match[1], 'status' => (string) $query->fetchColumn() === 'suspended' ? 'suspended' : 'active']];
    }
    return [200, ['status' => 'active']];
}

function hudson_demo_virtualizor(array $query, array $fields): array
{
    $plans = $systems = $servers = [];
    foreach ([[1, 'Starter', 4096, 60, 2], [2, 'Business', 8192, 120, 4], [3, 'Pro', 16384, 240, 8]] as [$id, $name, $ram, $space, $cores]) $plans[$id] = ['plid' => $id, 'plan_name' => $name, 'virt' => 'kvm', 'ram' => $ram, 'space' => $space, 'bandwidth' => 4000, 'cores' => $cores, 'ips' => 1];
    foreach ([1 => 'ubuntu-24.04-x86_64', 2 => 'almalinux-9-x86_64', 3 => 'almalinux-10-x86_64'] as $id => $name) $systems[$id] = ['osid' => $id, 'name' => $name, 'type' => 'kvm', 'active' => 1];
    if ($query['act'] === 'plans') return [200, ['plans' => $plans]];
    if ($query['act'] === 'ostemplates') return [200, ['ostemplates' => $systems]];
    if ($query['act'] === 'vs' && (isset($query['suspend']) || isset($query['unsuspend']))) return [200, ['done' => true]];
    if ($query['act'] === 'vs') {
        if (isset($fields['vpshostname'])) return [200, ['vs' => []]];
        foreach (hudson_database()->query("SELECT virtualizor_vps_id,hostname,status FROM vps_services WHERE virtualizor_vps_id IS NOT NULL AND status<>'cancelled'") as $row) $servers[$row['virtualizor_vps_id']] = ['vpsid' => $row['virtualizor_vps_id'], 'hostname' => $row['hostname'], 'suspended' => $row['status'] === 'suspended' ? '1' : '0'];
        return [200, ['vs' => $servers]];
    }
    return [200, ['done' => true, 'newvs' => ['vpsid' => random_int(2000, 9999999), 'ips' => ['203.0.113.' . random_int(100, 250)]]]];
}

function hudson_demo_powerdns(string $method, string $path, array $fields): array
{
    if (!str_contains($path, '/zones')) return [200, ['id' => 'localhost', 'type' => 'Server']];
    $name = rawurldecode((string) (explode('/zones/', $path, 2)[1] ?? ''));
    if ($method === 'GET') {
        $zone = hudson_demo_state('dns')[$name] ?? null;
        return $zone ? [200, $zone] : [404, []];
    }
    hudson_demo_state('dns', static function (array $zones) use ($method, $name, $fields): array {
        if ($method === 'POST') $zones[$fields['name']] = ['name' => $fields['name'], 'kind' => 'Native', 'rrsets' => $fields['rrsets'] ?? []];
        elseif ($method === 'DELETE') unset($zones[$name]);
        elseif (isset($zones[$name])) foreach ((array) ($fields['rrsets'] ?? []) as $set) {
            $zones[$name]['rrsets'] = array_values(array_filter($zones[$name]['rrsets'], static fn (array $old): bool => $old['name'] !== $set['name'] || $old['type'] !== $set['type']));
            if (($set['changetype'] ?? '') === 'REPLACE') $zones[$name]['rrsets'][] = array_diff_key($set, ['changetype' => 1]);
        }
        return $zones;
    });
    return [200, ['ok' => true]];
}

function hudson_demo_paypal(string $method, string $path, array $fields): array
{
    if (str_ends_with($path, '/token')) return [200, ['access_token' => 'demo']];
    $capture = static fn (array $amount): array => ['purchase_units' => [['payments' => ['captures' => [['id' => 'DEMOCAP' . strtoupper(bin2hex(random_bytes(5))), 'status' => 'COMPLETED', 'amount' => $amount]]]]]];
    if ($path === '/v2/checkout/orders') {
        $id = 'DEMO' . strtoupper(bin2hex(random_bytes(6)));
        $amount = (array) $fields['purchase_units'][0]['amount'];
        $source = (array) ($fields['payment_source'] ?? []);
        if (isset($source['paypal']['vault_id']) || isset($source['card']['vault_id'])) return [201, ['id' => $id, 'status' => 'COMPLETED'] + $capture($amount)];
        hudson_demo_state('paypal', static fn (array $orders): array => [$id => ['amount' => $amount, 'save' => isset($source['paypal']['attributes']['vault'])]] + $orders);
        return [201, ['id' => $id, 'status' => 'CREATED']];
    }
    if (preg_match('#/orders/([^/]+)/capture$#', $path, $match)) {
        $order = hudson_demo_state('paypal')[$match[1]] ?? null;
        if (!$order) return [404, []];
        $reply = ['id' => $match[1], 'status' => 'COMPLETED'] + $capture($order['amount']);
        if ($order['save']) $reply['payment_source']['paypal'] = ['email_address' => 'demo@example.com', 'attributes' => ['vault' => ['id' => 'demo-' . bin2hex(random_bytes(8))]]];
        return [201, $reply];
    }
    if (str_ends_with($path, '/refund')) return [201, ['id' => 'DEMOREF' . strtoupper(bin2hex(random_bytes(5))), 'status' => 'COMPLETED']];
    return [200, []];
}

/* ---- Registrars ---- */

require_once HUDSON_ROOT . '/app/Services/Contracts/DomainRegistrar.php';

final class HudsonDemoRegistrar implements HudsonBilling\Services\Contracts\DomainRegistrar
{
    private static array $renewed = [];

    public function isAvailable(string $domain): bool
    {
        $name = explode('.', strtolower($domain))[0];
        $query = hudson_database()->prepare('SELECT 1 FROM domains WHERE domain_name=?');
        $query->execute([strtolower($domain)]);
        return !$query->fetchColumn() && strlen($name) > 4 && !in_array($name, ['google', 'amazon', 'facebook', 'example', 'microsoft', 'apple', 'yahoo', 'youtube'], true);
    }

    public function register(string $domain, int $years, array $contact, array $nameservers, array $options = []): string { return 'DEMO-' . random_int(100000, 999999); }
    public function transfer(string $domain, string $authCode, array $contact, array $nameservers, array $options = []): string { return 'DEMO-' . random_int(100000, 999999); }
    public function renew(string $domain, int $years): string { self::$renewed[$domain] = $years; return 'DEMO-' . random_int(100000, 999999); }
    public function addPrivacy(string $domain, int $years): string { return 'DEMO-' . random_int(100000, 999999); }
    public function updateNameservers(string $domain, array $nameservers): void {}
    public function updateContact(string $domain, array $contact): void {}
    public function transferKey(string $domain): string { return 'Demo-' . strtoupper(bin2hex(random_bytes(4))); }

    public function expiration(string $domain): ?string
    {
        $query = hudson_database()->prepare("SELECT registration_status,actual_expiration_date FROM domains WHERE domain_name=? AND registration_status IN('active','transferring')");
        $query->execute([$domain]);
        $row = $query->fetch();
        if (!$row) return null;
        return date('Y-m-d', strtotime(($row['actual_expiration_date'] ?: '+1 year') . ' +' . (self::$renewed[$domain] ?? 0) . ' years'));
    }

    public function prices(string $tld, string $currency): array
    {
        $cost = ['com' => 10.44, 'net' => 12.5, 'org' => 11.2, 'info' => 21.9, 'biz' => 18.4, 'us' => 8.9, 'co.uk' => 7.6, 'me' => 19.8, 'site' => 28.5, 'online' => 32][$tld] ?? 20;
        return ['registration' => $cost, 'transfer' => $cost, 'renewal' => $cost];
    }

    public function testConnection(): void {}
    public function diagnostic(): array { return ['http_status' => 200, 'elapsed_ms' => 84]; }
}

function hudson_domain_registrar(?string $provider = null): HudsonBilling\Services\Contracts\DomainRegistrar
{
    return new HudsonDemoRegistrar();
}

/* ---- Monitors: a made-up healthy server, so the real one stays private ---- */

function hudson_run_monitors(): array
{
    $items = [];
    foreach ([
        ['account', 'Customer accounts', 'Store', 'Account panel is responding.', 'Authenticated monitor request completed.', ''],
        ['orders', 'Orders and billing', 'Store', 'Order and billing tables are active.', 'Read-only checks reached the order queue and service catalog.', ''],
        ['database', 'MySQL database', 'Server', 'Database connection is active.', 'A read-only check succeeded.', '1 ms'],
        ['php', 'PHP runtime', 'Server', 'PHP runtime is ready.', 'PHP 8.3 with required extensions.', '8.3'],
        ['mail', 'PHP mail transport', 'Server', 'Mail transport is available.', 'This checks the local transport only and does not send an email.', ''],
        ['disk', 'Server storage', 'Performance', 'Storage capacity is healthy.', '312.4 GB free of 480.0 GB.', '65% free'],
        ['load', 'Server load', 'Performance', 'Server load is within the normal range.', 'One-minute load divided by 8 detected CPU cores.', '0.21'],
        ['memory', 'PHP memory', 'Performance', 'Current request memory is healthy.', 'Peak memory used by this monitor request.', '4.2 MB'],
        ['enom', 'eNom domains', 'Connected services', 'eNom connection test is current.', 'The registrar accepted the login.', '84 ms'],
        ['dynadot', 'Dynadot domains', 'Connected services', 'Dynadot connection test is current.', 'The registrar accepted the login.', '84 ms'],
        ['powerdns', 'PowerDNS API', 'Connected services', 'PowerDNS API is responding.', 'Read-only request completed.', '3 ms'],
        ['website', 'Public website', 'Connected services', 'Public website is responding.', 'HTTPS response received.', '61 ms'],
    ] as [$key, $name, $group, $summary, $detail, $metric]) $items[] = hudson_monitor_item($key, $name, $group, 'up', $summary, $detail, $metric);
    return ['overall' => 'up', 'items' => $items, 'checked_at' => date('M j, Y g:i:s a T'), 'duration_ms' => 148, 'counts' => ['up' => count($items), 'warning' => 0, 'down' => 0, 'inactive' => 0]];
}
