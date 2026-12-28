<?php
declare(strict_types=1);

/* The made-up store. Dates are counted back from today, so the demo always looks current. People and domains are invented. */
function hudson_demo_seed(PDO $db): void
{
    mt_srand(7);
    $add = static function (string $table, array $row) use ($db): int {
        $db->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($row)) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
        return (int) $db->lastInsertId();
    };
    $day = static fn (string $when): string => date('Y-m-d', strtotime($when));
    $time = static fn (string $when): string => date('Y-m-d H:i:s', strtotime($when));
    $secret = static fn (string $value): string => hudson_domain_secret_encrypt($value);

    /* Settings, with every option on */
    $site = (string) (hudson_local_config()['demo_url'] ?? 'http://localhost');
    $settings = [
        'company_name' => 'Harbor Hosting', 'site_url' => $site, 'support_email' => 'support@example.com', 'admin_email' => 'admin@example.com',
        'company_address' => "100 Example Street\nPortland, OR 97201", 'company_phone' => '(555) 010-0100', 'timezone' => 'America/New_York',
        'site_headline' => 'Hosting that feels easy', 'site_intro' => 'Websites, servers and domains in one place, with friendly people to help.',
        'accent_color' => '#fa8705', 'terms_text' => 'These are sample terms for the HudsonBilling demo. You write your own in Settings.', 'privacy_text' => 'This is a sample privacy policy for the HudsonBilling demo. You write your own in Settings.',
        'order_prefix' => 'HH', 'currency' => 'USD', 'allow_pay_later' => '1', 'pay_later_days' => '7', 'auto_activate' => '1', 'renewal_days' => '10', 'suspend_days' => '5', 'auto_charge' => '1',
        'paypal_mode' => 'sandbox', 'paypal_client_id' => 'demo-client', 'paypal_client_secret' => $secret('demo-secret'), 'paypal_webhook_id' => 'demo-webhook',
        'require_email_verification' => '1', 'require_phone_verification' => '1',
        'nameserver_1' => 'ns1.example.com', 'nameserver_2' => 'ns2.example.com', 'powerdns_url' => 'http://127.0.0.1:8081/api/v1', 'powerdns_key' => $secret('demo-key'), 'vps_hostname_domain' => 'vps.example.com',
        'domain_registrar' => 'dynadot',
    ];
    foreach ($settings as $key => $value) $add('settings', ['setting_key' => $key, 'setting_value' => $value]);
    $db->prepare("UPDATE domain_provider_settings SET active=1,username='demo-reseller',encrypted_token=?,encrypted_secret=?,last_test_status='success',last_test_message=CONCAT('Connected to ',IF(provider='enom','eNom','Dynadot'),'. HTTP 200, 84 ms.'),last_test_at=?")->execute([$secret('demo-token'), $secret('demo-secret'), $time('-3 hours')]);
    $db->exec("UPDATE domain_prices SET privacy_price=5.00,enom_registration_cost=ROUND(registration_price/1.2,2),enom_transfer_cost=ROUND(transfer_price/1.2,2),enom_renewal_cost=ROUND(renewal_price/1.2,2),synced_at=NOW()");
    $db->prepare("UPDATE sms_settings SET enabled=1,provider='twilio',authorization_enabled=1,twilio_account_sid=?,twilio_auth_token_encrypted=?,twilio_from_number='+15552010100',last_test_status='success',last_test_message='Test message accepted.',last_test_at=? WHERE id=1")->execute(['AC' . str_repeat('0', 32), $secret(str_repeat('0', 32)), $time('-2 days')]);
    $add('automation_settings', ['id' => 1, 'settings_json' => json_encode(array_fill_keys(array_keys(hudson_automation_options()), true))]);

    /* People. Any password works, because the demo swaps every typed password for the same one. */
    $hash = password_hash(HUDSON_DEMO_PASSWORD, PASSWORD_DEFAULT);
    $people = [
        1 => ['Alex', 'Morgan', 'Harbor Hosting', '-30 months'], 2 => ['Jamie', 'Rivers', 'Rivers Coffee Roasters', '-14 months'],
        3 => ['Priya', 'Shah', 'Shah Yoga Studio', '-13 months'], 4 => ['Marcus', 'Bell', 'Bell & Sons Plumbing', '-11 months'], 5 => ['Elena', 'Petrova', '', '-10 months'],
        6 => ['Tom', 'Becker', 'Becker Bikes', '-9 months'], 7 => ['Aisha', 'Khan', 'Khan Photography', '-8 months'], 8 => ['Diego', 'Santos', 'Santos Catering', '-7 months'],
        9 => ['Hannah', 'Lindqvist', 'Nordic Knits', '-6 months'], 10 => ['Omar', 'Farouk', 'Farouk Law', '-5 months'], 11 => ['Grace', 'Okafor', 'Bright Steps Daycare', '-4 months'],
        12 => ['Liam', 'Walsh', 'Walsh Woodworks', '-3 months'], 13 => ['Mei', 'Tanaka', '', '-2 months'], 14 => ['Noah', 'Fischer', 'Fischer Garden Center', '-5 weeks'],
        15 => ['Sofia', 'Rossi', 'Trattoria Rossi', '-9 days'], 16 => ['Ben', 'Carter', '', '-1 day'],
    ];
    $places = [['Portland', 'OR', '97201'], ['Denver', 'CO', '80202'], ['Austin', 'TX', '78701'], ['Madison', 'WI', '53703'], ['Savannah', 'GA', '31401']];
    foreach ($people as $id => [$first, $last, $company, $since]) {
        [$city, $state, $zip] = $places[$id % 5];
        $phone = '+1555201' . str_pad((string) (1000 + $id), 4, '0', STR_PAD_LEFT);
        $email = $id === 1 ? 'admin@example.com' : ($id === 2 ? 'demo@example.com' : strtolower($first) . '@example.com');
        $add('users', ['id' => $id, 'customer_number' => $id === 1 ? null : 999 + $id, 'role' => $id === 1 ? 'admin' : 'customer', 'status' => $id === 16 ? 'pending' : 'active', 'first_name' => $first, 'last_name' => $last, 'company' => $company ?: null, 'email' => $email,
            'email_verified_at' => $id === 16 ? null : $time($since), 'phone' => $phone, 'support_pin' => (string) (4100 + $id), 'account_address1' => (100 + $id * 7) . ' Example Avenue', 'account_city' => $city, 'account_state_province' => $state, 'account_postal_code' => $zip, 'account_country_code' => 'US',
            'password_hash' => $hash, 'created_at' => $time($since), 'last_login_at' => $id === 16 ? null : $time('-' . ($id * 5) . ' hours'), 'admin_notes' => $id === 4 ? 'Prefers a phone call over email.' : null]);
        if ($id === 1) continue;
        if ($id !== 16) {
            $add('sms_signup_verifications', ['user_id' => $id, 'phone' => $phone, 'consent_text' => 'Demo', 'consent_source' => 'signup', 'consent_ip' => '192.0.2.10', 'verified_at' => $time($since)]);
            $add('billing_profiles', ['user_id' => $id, 'company' => $company ?: null, 'phone' => $phone, 'address1' => (100 + $id * 7) . ' Example Avenue', 'city' => $city, 'state_province' => $state, 'postal_code' => $zip, 'country_code' => 'US']);
        }
    }
    foreach (['spam-site.example', 'known-abuse.example'] as $name) $add('blocked_domains', ['domain_name' => $name, 'created_by' => 1]);

    /* Plans and extras */
    $prices = static fn (float $month): array => ['monthly_price' => $month, 'annual_price' => $month * 10, 'two_year_price' => $month * 19, 'three_year_price' => $month * 27, 'four_year_price' => $month * 34, 'five_year_price' => $month * 40];
    $plans = [
        1 => ['starter-hosting', 'hosting', 'Starter Hosting', 'A simple home for one website.', 1, 10, null, null, null, "Free SSL certificate\nEmail accounts\nDaily backups", 6],
        2 => ['business-hosting', 'hosting', 'Business Hosting', 'Room for a growing group of websites.', 10, 50, null, null, null, "Free SSL certificates\nEmail accounts\nDaily backups\nPriority support", 14],
        3 => ['pro-hosting', 'hosting', 'Pro Hosting', 'More power for busy websites and stores.', 50, 200, null, null, null, "Everything in Business\nStaging sites\nExtra memory", 29],
        4 => ['vps-starter', 'vps', 'Starter VPS', 'Your own server with full access.', null, 60, 2, 4, 4000, "Full root access\nChoice of operating system", 25],
        5 => ['vps-business', 'vps', 'Business VPS', 'A faster server for several busy websites.', null, 120, 4, 8, 4000, "Full root access\nChoice of operating system\nWeekly snapshots", 49],
        6 => ['vps-pro', 'vps', 'Pro VPS', 'Serious power for apps and stores.', null, 240, 8, 16, 4000, "Full root access\nChoice of operating system\nDaily snapshots", 95],
        7 => ['website-care', 'other', 'Website Care', 'We keep your website updated and watched over.', null, null, null, null, null, "Monthly updates\nSmall changes included\nUptime checks", 39],
        8 => ['website-setup', 'other', 'Website Setup', 'We set up your website for you.', null, null, null, null, null, "One-time service\nUp to five pages", 149],
    ];
    foreach ($plans as $id => [$slug, $type, $name, $about, $sites, $disk, $cores, $memory, $traffic, $features, $month]) {
        $once = $id === 8;
        $add('service_plans', ['id' => $id, 'slug' => $slug, 'service_type' => $type, 'name' => $name, 'description' => $about, 'website_limit' => $sites, 'storage_gb' => $disk, 'cpu_cores' => $cores, 'memory_gb' => $memory, 'bandwidth_gb' => $traffic, 'features' => $features, 'billing_mode' => $once ? 'one_time' : 'recurring', 'sort_order' => $id * 10, 'created_at' => $time('-30 months')]
            + ($once ? array_map(static fn (): float => 149.0, $prices(1)) + ['annual_enabled' => 0, 'two_year_enabled' => 0, 'three_year_enabled' => 0, 'four_year_enabled' => 0, 'five_year_enabled' => 0] : $prices((float) $month)));
    }
    foreach ([1 => ['daily-backups', 'Extra Backups', 'Thirty days of backups in a second place.', 4, [1, 2, 3, 4, 5, 6]], 2 => ['extra-ip', 'Extra IP Address', 'One more address for your server.', 3, [4, 5, 6]], 3 => ['malware-watch', 'Malware Watch', 'Daily scans and help with clean-up.', 5, [1, 2, 3]], 4 => ['site-move', 'Website Move', 'We move your website from your old host.', 49, [1, 2, 3, 4, 5, 6]]] as $id => [$slug, $name, $about, $month, $fits]) {
        $once = $id === 4;
        $add('service_addons', ['id' => $id, 'slug' => $slug, 'name' => $name, 'description' => $about, 'billing_mode' => $once ? 'one_time' : 'recurring', 'sort_order' => $id * 10] + ($once ? array_map(static fn (): float => 49.0, $prices(1)) : $prices((float) $month)));
        foreach ($fits as $plan) $add('service_addon_plans', ['addon_id' => $id, 'service_plan_id' => $plan]);
    }

    /* Servers */
    foreach ([1 => ['hudsonpanel', 'Web 1 (Portland)', 10], 2 => ['hudsonpanel', 'Web 2 (Chicago)', 20], 3 => ['virtualizor', 'VPS cluster', 10]] as $id => [$type, $name, $priority]) {
        $add('external_servers', ['id' => $id, 'server_type' => $type, 'name' => $name, 'api_url' => $site, 'panel_url' => $site . '/hosting-platform', 'encrypted_api_key' => $secret('demo-key'), 'encrypted_api_secret' => $type === 'virtualizor' ? $secret('demo-pass') : null, 'priority' => $priority, 'connection_status' => 'connected', 'remote_account_count' => [1 => 9, 2 => 0, 3 => 3][$id], 'last_checked_at' => $time('-20 minutes')]);
    }
    foreach ([1 => 'Starter', 2 => 'Business', 3 => 'Pro'] as $plan => $name) $add('hosting_plan_mappings', ['service_plan_id' => $plan, 'external_server_id' => 1, 'provider_plan_code' => $name, 'provider_plan_id' => $plan]);
    foreach ([4 => 1, 5 => 2, 6 => 3] as $plan => $remote) $add('vps_plan_mappings', ['service_plan_id' => $plan, 'external_server_id' => 3, 'virtualizor_plan_id' => $remote, 'virtualizor_os_id' => 1]);

    /* Orders and services */
    $order = static function (int $user, array $items, string $status, string $when, array $more = []) use ($add, $db, $day, $time): int {
        static $number = 0;
        $number++;
        $total = array_sum(array_column($items, 3));
        $paid = in_array($status, ['paid', 'fulfilled', 'refunded'], true);
        $id = $add('orders', $more + ['order_number' => 'HH-' . date('Ymd', strtotime($when)) . '-' . strtoupper(substr(md5('demo' . $number), 0, 6)), 'user_id' => $user, 'status' => $status, 'subtotal' => $total, 'total' => $total, 'payment_method' => $paid ? 'paypal' : 'pay_later', 'payment_provider' => $paid ? 'paypal' : null, 'payment_reference' => $paid ? 'DEMOCAP' . $number : null,
            'invoice_date' => $day($when), 'due_date' => $day($when), 'created_at' => $time($when), 'paid_at' => $paid ? $time($when . ' +5 minutes') : null, 'fulfilled_at' => $status === 'fulfilled' ? $time($when . ' +7 minutes') : null]);
        foreach ($items as [$type, $reference, $text, $price]) $add('order_items', ['order_id' => $id, 'product_type' => $type, 'product_reference' => $reference, 'description' => $text, 'unit_price' => $price, 'line_total' => $price, 'status' => $status === 'fulfilled' ? 'fulfilled' : ($status === 'paid' ? 'ready' : 'pending'), 'created_at' => $time($when)]);
        $add('order_history', ['order_id' => $id, 'actor_user_id' => $user, 'new_status' => 'pending_payment', 'note' => 'Order placed', 'created_at' => $time($when)]);
        if ($paid) {
            $add('payment_transactions', ['order_id' => $id, 'provider' => 'paypal', 'provider_order_id' => 'DEMOORD' . $number, 'provider_capture_id' => 'DEMOCAP' . $number, 'transaction_type' => 'capture', 'status' => 'completed', 'amount' => $total, 'currency' => 'USD', 'raw_status' => 'COMPLETED', 'processed_at' => $time($when), 'created_at' => $time($when)]);
            $add('order_history', ['order_id' => $id, 'previous_status' => 'pending_payment', 'new_status' => 'paid', 'note' => 'PayPal payment confirmed', 'created_at' => $time($when . ' +5 minutes')]);
        }
        return $id;
    };
    $terms = hudson_billing_terms();
    $columns = [1 => 1, 12 => 10, 24 => 19];
    // customer, plan, term, months ago, domain or host name, status, extra
    $services = [
        [2, 2, 1, 14, 'riverscoffee.example', 'active', 1], [2, 4, 1, 6, 'shop.riverscoffee.example', 'active', 0], [2, 7, 1, 3, null, 'active', 0],
        [3, 1, 12, 13, 'shahyoga.example', 'active', 0], [4, 1, 1, 11, 'bellandsons.example', 'active', 3], [5, 1, 1, 10, 'elenapetrova.example', 'active', 0], [6, 3, 1, 9, 'beckerbikes.example', 'active', 1],
        [7, 2, 12, 8, 'khanphoto.example', 'active', 0], [8, 2, 1, 7, 'santoscatering.example', 'suspended', 0], [9, 5, 1, 6, 'store.nordicknits.example', 'active', 2], [10, 2, 1, 5, 'faroukLaw.example', 'active', 3],
        [11, 1, 1, 4, 'brightsteps.example', 'active', 0], [12, 6, 1, 3, 'app.walshwoodworks.example', 'active', 0], [13, 1, 1, 2, 'meitanaka.example', 'active', 0], [14, 7, 1, 1, null, 'active', 0],
    ];
    $hosting = [];
    foreach ($services as $index => [$user, $plan, $term, $months, $name, $status, $extra]) {
        [$slug, $type, $title] = $plans[$plan];
        $name = $name === null ? null : strtolower($name);
        $price = $plans[$plan][10] * $columns[$term];
        $extraPrice = $extra ? [1 => 4, 2 => 3, 3 => 5][$extra] * $columns[$term] : 0;
        $start = '-' . $months . ' months +' . ($index * 2 + 1) . ' days';
        $lines = [[$type, $slug, $title . ' · ' . $terms[$term], $price]];
        if ($extra) $lines[] = ['addon', (string) $extra, [1 => 'Extra Backups', 2 => 'Extra IP Address', 3 => 'Malware Watch'][$extra] . ' · ' . $terms[$term], $extraPrice];
        $first = $order($user, $lines, 'fulfilled', $start);
        // The next due date is the first one that is still ahead, except for the customer who stopped paying.
        $cycles = 1;
        while (strtotime($start . ' +' . ($cycles * $term) . ' months') < strtotime('today')) $cycles++;
        $due = $status === 'suspended' ? '-12 days' : $start . ' +' . ($cycles * $term) . ' months';
        $service = $add('service_orders', ['order_id' => $first, 'user_id' => $user, 'service_plan_id' => $plan, 'billing_term_months' => $term, 'requested_domain' => $type === 'hosting' ? $name : null, 'requested_hostname' => $type === 'vps' ? $name : null, 'next_due_date' => $day($due), 'suspended_for_payment' => $status === 'suspended' ? 1 : 0, 'status' => $status, 'created_at' => $time($start)]);
        if ($extra) $add('service_order_addons', ['order_id' => $first, 'service_order_id' => $service, 'addon_id' => $extra, 'billing_term_months' => $term, 'status' => 'active', 'created_at' => $time($start)]);
        for ($cycle = 1; $cycle < $cycles; $cycle++) {
            $when = $start . ' +' . ($cycle * $term) . ' months';
            if ($status === 'suspended' && strtotime($when) > strtotime('-15 days')) break;
            $renewal = $order($user, array_map(static fn (array $line): array => [$line[0], $line[1], $line[2] . ' renewal', $line[3]], $lines), 'fulfilled', $when);
            $add('invoice_product_links', ['order_id' => $renewal, 'user_id' => $user, 'product_type' => 'service', 'product_id' => $service, 'is_renewal' => 1, 'created_at' => $time($when)]);
        }
        if ($status === 'suspended' || strtotime($due) <= strtotime('+10 days')) {
            $open = $order($user, array_map(static fn (array $line): array => [$line[0], $line[1], $line[2] . ' renewal', $line[3]], $lines), 'pending_payment', '-3 days', ['due_date' => $day($due)]);
            $add('invoice_product_links', ['order_id' => $open, 'user_id' => $user, 'product_type' => 'service', 'product_id' => $service, 'is_renewal' => 1]);
        }
        if ($type === 'hosting') $hosting[$name] = $add('hosting_accounts', ['service_order_id' => $service, 'user_id' => $user, 'external_server_id' => 1, 'provider_account_id' => (string) (1000 + $index), 'service_name' => $title, 'primary_domain' => $name, 'system_username' => substr(explode('.', $name)[0], 0, 14), 'plan_code' => explode(' ', $title)[0], 'domain_limit' => 100, 'status' => $status, 'created_at' => $time($start)]);
        if ($type === 'vps') {
            $vps = $add('vps_services', ['service_order_id' => $service, 'user_id' => $user, 'external_server_id' => 3, 'requested_hostname' => $name, 'hostname' => $name, 'operating_system' => 'ubuntu24', 'control_panel' => $index % 2 ? 'hudsonpanel' : 'selfmanaged', 'encrypted_root_password' => $secret(HUDSON_DEMO_PASSWORD), 'main_ip' => '203.0.113.' . (20 + $index), 'virtualizor_vps_id' => (string) (500 + $index), 'virtualizor_plan_id' => $plan - 3, 'virtualizor_os_id' => 1, 'deployment_started_at' => $time($start), 'deployed_at' => $time($start), 'status' => 'active', 'renewal_date' => $day($due), 'created_at' => $time($start)]);
            $add('vps_credential_access_log', ['vps_service_id' => $vps, 'actor_user_id' => $user, 'action' => 'created', 'ip_address' => '192.0.2.10', 'created_at' => $time($start)]);
        }
    }
    // One new hosting order and one new server order, waiting for the administrator.
    $new = $order(15, [['hosting', 'business-hosting', 'Business Hosting · Yearly', 140]], 'paid', '-3 hours');
    $add('service_orders', ['order_id' => $new, 'user_id' => 15, 'service_plan_id' => 2, 'billing_term_months' => 12, 'requested_domain' => 'trattoriarossi.example', 'status' => 'pending_fulfillment', 'created_at' => $time('-3 hours')]);
    $new = $order(14, [['vps', 'vps-starter', 'Starter VPS · Monthly', 25]], 'paid', '-50 minutes');
    $service = $add('service_orders', ['order_id' => $new, 'user_id' => 14, 'service_plan_id' => 4, 'billing_term_months' => 1, 'requested_hostname' => 'plants.fischergarden.example', 'status' => 'pending_fulfillment', 'created_at' => $time('-50 minutes')]);
    $add('vps_services', ['service_order_id' => $service, 'user_id' => 14, 'external_server_id' => 3, 'requested_hostname' => 'plants.fischergarden.example', 'operating_system' => 'ubuntu24', 'encrypted_root_password' => $secret(HUDSON_DEMO_PASSWORD), 'status' => 'provisioning', 'renewal_date' => $day('+1 month'), 'created_at' => $time('-50 minutes')]);
    $order(2, [['custom_invoice', null, 'Logo touch-up and banner design', 85]], 'pending_payment', '-1 day', ['due_date' => $day('+6 days')]);
    $order(12, [['other', 'website-setup', 'Website Setup', 149]], 'refunded', '-40 days');
    foreach ([[2, 'demo@example.com'], [4, 'marcus@example.com'], [6, 'tom@example.com'], [9, 'hannah@example.com'], [12, 'liam@example.com']] as [$user, $email]) $add('payment_methods', ['user_id' => $user, 'provider' => 'paypal', 'provider_customer_id' => $email, 'vault_token' => 'demo-vault-' . $user, 'method_type' => 'paypal']);

    /* Domains */
    $zones = [];
    $domains = [
        [2, 'riverscoffee-demo.com', 'registered', 'enom', 'active', '+4 months', 1], [2, 'riverscoffee-demo.net', 'registered', 'dynadot', 'active', '+21 days', 0], [3, 'shahyoga-demo.com', 'registered', 'dynadot', 'active', '+7 months', 1],
        [4, 'bellandsons-demo.com', 'transferred', 'enom', 'active', '+12 days', 0], [6, 'beckerbikes-demo.com', 'registered', 'dynadot', 'active', '+9 months', 1], [7, 'khanphoto-demo.com', 'registered', 'enom', 'active', '+5 months', 1],
        [9, 'nordicknits-demo.com', 'transferred', 'dynadot', 'transferring', null, 0], [10, 'farouklaw-demo.com', 'external', null, 'none', null, 0], [15, 'trattoriarossi-demo.com', 'registered', 'dynadot', 'pending_admin_approval', null, 1],
    ];
    foreach ($domains as $index => [$user, $name, $relation, $provider, $status, $expires, $privacy]) {
        [$first, $last, $company, $since] = $people[$user];
        [$city, $state, $zip] = $places[$user % 5];
        $bought = $expires ? $expires . ' -1 year' : '-2 days';
        $id = $add('domains', ['user_id' => $user, 'domain_name' => $name, 'registration_relationship' => $relation, 'registrar_provider' => $provider, 'registrar_domain_id' => $provider && $status === 'active' ? 'DEMO-' . (4000 + $index) : null, 'registration_status' => $status, 'dns_status' => $status === 'active' ? 'active' : 'pending_delegation', 'payment_status' => $relation === 'external' ? 'not_required' : 'paid', 'actual_expiration_date' => $expires ? $day($expires) : null, 'renewal_due_date' => $expires ? hudson_domain_renewal_due($day($expires)) : null,
            'registrar_locked' => 1, 'nameservers_json' => json_encode(['ns1.example.com', 'ns2.example.com']), 'privacy_selected' => $privacy, 'privacy_billing_status' => $privacy ? 'paid' : 'not_selected', 'privacy_verified_status' => $privacy ? 'active' : 'inactive', 'created_at' => $time($bought)]);
        $add('domain_contacts', ['domain_id' => $id, 'first_name' => $first, 'last_name' => $last, 'organization' => $company ?: null, 'email' => $user === 2 ? 'demo@example.com' : strtolower($first) . '@example.com', 'phone' => '+1555201' . (1000 + $user), 'address1' => (100 + $user * 7) . ' Example Avenue', 'city' => $city, 'state_province' => $state, 'postal_code' => $zip, 'country_code' => 'US']);
        $add('dns_zones', ['domain_id' => $id, 'provider_zone_id' => $name . '.', 'status' => 'active', 'last_validated_at' => $time('-1 day')]);
        $host = $name . '.';
        $zones[$host] = ['name' => $host, 'kind' => 'Native', 'rrsets' => []];
        foreach ([['', 'SOA', 'ns1.example.com. hostmaster.' . $host . ' ' . date('Ymd') . '01 10800 3600 604800 3600'], ['', 'NS', 'ns1.example.com.|ns2.example.com.'], ['', 'A', '203.0.113.10'], ['www.', 'CNAME', $host], ['mail.', 'A', '203.0.113.10'], ['', 'MX', '10 mail.' . $host], ['', 'TXT', '"v=spf1 a mx ~all"']] as [$prefix, $kind, $content]) $zones[$host]['rrsets'][] = ['name' => $prefix . $host, 'type' => $kind, 'ttl' => 3600, 'records' => array_map(static fn (string $one): array => ['content' => $one, 'disabled' => false], explode('|', $content))];
        if ($relation === 'external') continue;
        $kind = $relation === 'transferred' ? 'transfer' : 'registration';
        $waiting = $status === 'pending_admin_approval';
        $order_id = $order($user, [['domain_' . $kind, $name, $name . ' ' . $kind . ', 1 year', 14.95 + $privacy * 5]], $status === 'active' ? 'fulfilled' : 'paid', $waiting ? '-3 hours' : $bought);
        $add('domain_orders', ['order_id' => $order_id, 'domain_id' => $id, 'user_id' => $user, 'order_type' => $kind, 'status' => $waiting ? 'pending_admin_approval' : ($status === 'active' ? 'complete' : 'processing'), 'idempotency_key' => hash('sha256', 'demo' . $name), 'customer_price' => 14.95 + $privacy * 5, 'provider_request_id' => $waiting ? null : 'DEMO-' . (4000 + $index), 'privacy_selected' => $privacy, 'end_user_ip' => '192.0.2.10', 'created_at' => $time($waiting ? '-3 hours' : $bought)]);
        if ($name === 'riverscoffee-demo.com') {
            $add('domain_hosting_links', ['domain_id' => $id, 'hosting_account_id' => $hosting['riverscoffee.example'], 'is_primary' => 1]);
            $add('domain_change_history', ['domain_id' => $id, 'actor_user_id' => 2, 'actor_role' => 'customer', 'action' => 'nameservers_updated', 'new_value' => '["ns1.example.com","ns2.example.com"]', 'provider' => 'enom', 'result' => 'success', 'created_at' => $time('-20 days')]);
        }
        if ($name === 'bellandsons-demo.com') $add('domain_service_requests', ['domain_id' => $id, 'user_id' => $user, 'request_type' => 'transfer_code', 'status' => 'pending', 'payload_json' => '{}', 'valid_at' => $time('+5 days'), 'created_at' => $time('-5 hours')]);
    }
    hudson_demo_state('dns', static fn (): array => $zones);

    /* Support */
    foreach ([1 => ['Support', 'general', 'Questions about your services.', 'support@example.com', 'public'], 2 => ['Billing', 'billing', 'Invoices and payments.', 'billing@example.com', 'public'], 3 => ['Sales', 'sales', 'Before you buy.', 'sales@example.com', 'public']] as $id => [$name, $slug, $about, $email, $shown]) $add('support_departments', ['id' => $id, 'name' => $name, 'slug' => $slug, 'description' => $about, 'email' => $email, 'visibility' => $shown, 'sort_order' => $id * 10]);
    $tickets = [
        [2, 'How do I add an email address for my new barista?', 1, 'medium', 'answered', '-2 days', [['customer', 'Hi! We hired someone new and I would like to give them their own address. Where do I do that?'], ['admin', "Hi Jamie,\n\nOpen your Business Hosting service and choose Email. Press Add mailbox, pick the name and a password, and it works right away.\n\nHow is the new roast coming along?\n\nAlex"]]],
        [4, 'Website shows an old phone number', 1, 'low', 'open', '-4 hours', [['customer', 'Our number changed last week but the website still shows the old one. Can you help me change it?']]],
        [8, 'Service suspended', 2, 'high', 'customer_reply', '-1 day', [['customer', 'My website is down and it says suspended. What happened?'], ['admin', "Hi Diego,\n\nThe last invoice is still open, so the service paused by itself. It comes back as soon as the invoice is paid.\n\nAlex"], ['customer', 'Ah, my card changed. I will pay it today, thank you!']]],
        [9, 'Can my server handle a holiday sale?', 1, 'medium', 'in_progress', '-6 hours', [['customer', 'We expect about four times our usual visitors next week. Is the Business VPS enough?'], ['note', 'Checked the graphs: usually under 20 percent busy. Business VPS should be fine, offer Pro for the week if they are nervous.']]],
        [16, 'Do you move websites for free?', 3, 'medium', 'open', '-22 hours', [['customer', 'I am thinking about switching. Do you help with moving my website and email?']]],
        [6, 'Thank you!', 1, 'low', 'closed', '-20 days', [['customer', 'The new plan is so much faster. Thank you for the help with the move.'], ['admin', "That made our day, Tom. Enjoy the rides!\n\nAlex"]]],
    ];
    foreach ($tickets as [$user, $subject, $department, $priority, $status, $when, $messages]) {
        $last = 'customer';
        foreach ($messages as [$role]) if ($role !== 'note') $last = $role;
        $ticket = $add('help_tickets', ['user_id' => $user, 'subject' => $subject, 'department_id' => $department, 'priority' => $priority, 'assigned_admin_id' => $status === 'open' ? null : 1, 'status' => $status, 'last_reply_by' => $last, 'first_staff_reply_at' => count($messages) > 1 ? $time($when . ' +25 minutes') : null, 'closed_at' => $status === 'closed' ? $time('-18 days') : null, 'created_at' => $time($when), 'updated_at' => $time($when . ' +' . (count($messages) * 25) . ' minutes')]);
        foreach ($messages as $index => [$role, $text]) {
            $staff = $role !== 'customer';
            $add('help_ticket_replies', ['ticket_id' => $ticket, 'user_id' => $staff ? 1 : $user, 'author_role' => $staff ? 'admin' : 'customer', 'is_note' => $role === 'note' ? 1 : 0, 'message' => $text, 'created_at' => $time($when . ' +' . ($index * 25) . ' minutes')]);
        }
    }
    foreach (['Password reset' => "Hi,\n\nYou can set a new password from the sign-in page. Choose Forgot password and follow the email.\n\nLet me know if it does not arrive.", 'Website move started' => "Hi,\n\nWe have started moving your website. Your old one stays online until we are done, so nobody will notice.", 'Invoice paid, thank you' => "Hi,\n\nYour payment arrived and everything is active again. Thank you!"] as $title => $text) $add('support_predefined_replies', ['title' => $title, 'message' => $text]);

    /* Knowledge base, news, downloads and a network notice */
    $articles = [
        ['Getting started', 'First steps with your new account.', [
            ['Your first hour with us', '<p>Welcome! Here is a simple order that works for most people.</p><ol><li>Open your service and sign in to the control panel.</li><li>Add your website or ask us to move it.</li><li>Create your email addresses.</li><li>Point your domain to our nameservers.</li></ol>', 412],
            ['Pointing your domain to us', '<p>Set the nameservers of your domain to <strong>ns1.example.com</strong> and <strong>ns2.example.com</strong>. Most changes show within an hour, and all of them within a day.</p>', 388],
        ]],
        ['Email', 'Mailboxes, phones and spam.', [
            ['Adding a mailbox', '<p>Open your hosting service, choose <strong>Email</strong>, then <strong>Add mailbox</strong>. The new address works right away.</p>', 531],
            ['Email on your phone', '<p>Choose <strong>Other account</strong> in your mail app, then enter your full email address and password. The server name is your own domain with <strong>mail.</strong> in front.</p>', 467],
        ]],
        ['Billing', 'Invoices, payments and changes.', [
            ['How renewals work', '<p>We send the next invoice ten days before it is due. With a saved payment method it is paid by itself on the due date.</p>', 256],
            ['Changing your plan', '<p>Open a ticket and tell us which plan you want. We change it without moving your website, and you only pay the difference.</p>', 198],
        ]],
        ['Servers', 'Running your own VPS.', [
            ['Signing in to your server', '<p>Your address, username and password are on the server page of your account. Connect with any SSH program, then change the password.</p>', 174],
        ]],
    ];
    $tag = $add('knowledgebase_tags', ['name' => 'Popular', 'slug' => 'popular']);
    foreach ($articles as $order_index => [$name, $about, $list]) {
        $category = $add('knowledgebase_categories', ['name' => $name, 'slug' => hudson_kb_slug($name), 'description' => $about, 'display_order' => (string) $order_index]);
        foreach ($list as $index => [$title, $html, $views]) {
            $article = $add('knowledgebase_articles', ['title' => $title, 'slug' => hudson_kb_slug($title), 'body_html' => $html, 'display_order' => (string) $index, 'views' => $views, 'votes_for' => intdiv($views, 12), 'votes_total' => intdiv($views, 11), 'created_by_admin_id' => 1, 'created_at' => $time('-1 year')]);
            $add('knowledgebase_article_categories', ['article_id' => $article, 'category_id' => $category]);
            if ($views > 380) $add('knowledgebase_article_tags', ['article_id' => $article, 'tag_id' => $tag]);
        }
    }
    foreach ([['Faster servers for everyone', '<p>All hosting plans now run on our newest servers. You do not have to do anything, and prices stay the same.</p>', '-6 days'], ['Two registrars, better domain prices', '<p>We now buy domains through two registrars, so you get the better price on more endings.</p>', '-5 weeks'], ['Our holiday hours', '<p>Support is open every day over the holidays. Replies may take a little longer in the evenings.</p>', '-3 months']] as [$title, $html, $when]) $add('announcements', ['title' => $title, 'slug' => hudson_announcement_slug($title), 'body_html' => $html, 'published' => 1, 'published_at' => $time($when), 'created_by_admin_id' => 1, 'created_at' => $time($when)]);
    $category = $add('download_categories', ['name' => 'Guides', 'description' => 'Short guides to keep.']);
    $folder = hudson_download_directory();
    if (!is_dir($folder)) mkdir($folder, 0700, true);
    foreach ([['Welcome checklist', 'welcome-checklist.txt', "Welcome checklist\n\n1. Add your website\n2. Create your email addresses\n3. Point your domain\n4. Say hello to support\n", []], ['VPS quick start', 'vps-quick-start.txt', "VPS quick start\n\nConnect with SSH, change the password, install updates.\n", [4, 5, 6]]] as [$title, $file, $text, $only]) {
        $stored = 'demo-' . $file;
        file_put_contents($folder . '/' . $stored, $text);
        $download = $add('downloads', ['category_id' => $category, 'title' => $title, 'description' => 'A one-page guide.', 'original_name' => $file, 'storage_name' => $stored, 'mime_type' => 'text/plain', 'file_extension' => 'txt', 'file_size' => strlen($text), 'file_hash' => hash('sha256', $text), 'download_count' => 37, 'created_by_admin_id' => 1]);
        foreach ($only as $plan) $add('download_service_plans', ['download_id' => $download, 'service_plan_id' => $plan]);
    }
    $add('network_issues', ['issue_text' => 'Planned work on Web 2 tonight. Websites stay online.', 'estimated_time' => 'Done by 2:00 AM', 'created_by_admin_id' => 1, 'created_at' => $time('-2 hours')]);
    $add('network_issues', ['issue_text' => 'Slow email delivery', 'estimated_time' => 'One hour', 'created_by_admin_id' => 1, 'closed_by_admin_id' => 1, 'created_at' => $time('-16 days'), 'closed_at' => $time('-16 days +50 minutes')]);

    /* A little history */
    for ($ago = 13; $ago >= 0; $ago--) {
        $add('automation_runs', ['job_type' => 'nightly', 'status' => 'success', 'started_at' => $time('today 02:15 -' . $ago . ' days'), 'finished_at' => $time('today 02:16 -' . $ago . ' days'), 'summary' => 'Everything finished.', 'details_json' => '{}']);
        for ($visitor = 0; $visitor < 20 + mt_rand(0, 25); $visitor++) $add('report_visits', ['report_day' => gmdate('Y-m-d', strtotime('-' . $ago . ' days')), 'visitor_key' => hash('sha256', $ago . '-' . $visitor), 'page_views' => mt_rand(1, 9)]);
    }
    $add('automation_runs', ['job_type' => 'monitor', 'status' => 'success', 'started_at' => $time('-10 minutes'), 'finished_at' => $time('-10 minutes'), 'summary' => 'All checks passed.', 'details_json' => '{}']);
    foreach ([5, 7, 11] as $user) $add('account_checkins', ['user_id' => $user, 'mood' => $user === 7 ? 'good' : 'great', 'created_at' => $time('-' . $user . ' days')]);
}
