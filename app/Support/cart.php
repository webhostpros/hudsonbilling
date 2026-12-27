<?php
declare(strict_types=1);

const HUDSON_SERVICE_TYPES = ['hosting', 'vps', 'other'];
const HUDSON_DOMAIN_PATTERN = '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/';

function hudson_cart_is_service(array $item): bool
{
    return in_array((string) ($item['type'] ?? ''), HUDSON_SERVICE_TYPES, true);
}

function hudson_cart_is_domain(array $item): bool
{
    return in_array((string) ($item['type'] ?? ''), ['domain_registration', 'domain_transfer'], true);
}

function hudson_cart_item_key(array $item): string
{
    $type = (string) ($item['type'] ?? '');
    return match (true) {
        hudson_cart_is_domain($item) => $type . ':' . strtolower((string) ($item['domain'] ?? '')),
        hudson_cart_is_service($item) => $type . ':' . (string) ($item['plan_slug'] ?? ''),
        $type === 'addon' => 'addon:' . (int) ($item['addon_id'] ?? 0),
        default => '',
    };
}

function hudson_cart_items(): array
{
    $cart = (array) ($_SESSION['hudson_checkout_cart'] ?? []);
    $items = array_values(array_filter((array) ($cart['items'] ?? []), 'is_array'));
    if (!$items) return [];
    $open = [];
    $addons = null;
    foreach ($items as $item) {
        if (hudson_cart_is_service($item)) {
            // Retired plans and terms leave the cart quietly instead of breaking every page.
            $plan = hudson_service_plan((string) ($item['plan_slug'] ?? ''));
            if (!$plan || $plan['service_type'] !== $item['type'] || !hudson_billing_term_available($plan, (int) ($item['months'] ?? 1))) continue;
        } elseif (($item['type'] ?? '') === 'addon') {
            $addons ??= array_column(hudson_service_addons(), null, 'id');
            $addon = $addons[(int) ($item['addon_id'] ?? 0)] ?? null;
            if (!$addon || empty($addon['active'])) continue;
            $item['months'] = hudson_addon_billing_months($addon, (int) ($item['months'] ?? 1));
        } elseif (!hudson_cart_is_domain($item)) {
            continue;
        }
        $open[] = $item;
    }
    if (count($open) !== count($items)) hudson_cart_save($open);
    return $open;
}

function hudson_cart_save(array $items): void
{
    $clean = [];
    foreach ($items as $item) {
        $key = is_array($item) ? hudson_cart_item_key($item) : '';
        if ($key !== '') $clean[$key] = $item;
    }
    $_SESSION['hudson_checkout_cart'] = ['version' => 2, 'items' => array_values($clean), 'updated_at' => time()];
    hudson_report_cart(array_values($clean));
}

function hudson_cart_clear(): void
{
    unset($_SESSION['hudson_checkout_cart'], $_SESSION['hudson_checkout_token'], $_SESSION['hudson_report_cart'], $_SESSION['hudson_report_checkout_started']);
}

function hudson_cart_remove(string $key): void
{
    $removed = null;
    $items = [];
    foreach (hudson_cart_items() as $item) {
        if (hash_equals(hudson_cart_item_key($item), $key)) $removed = $item;
        else $items[] = $item;
    }
    // Add-ons belong to a plan, so they leave with it.
    if ($removed && hudson_cart_is_service($removed)) {
        $items = array_values(array_filter($items, static fn (array $item): bool => ($item['type'] ?? '') !== 'addon' || ($item['plan_slug'] ?? '') !== $removed['plan_slug']));
    }
    hudson_cart_save($items);
}

function hudson_cart_update_term(string $key, int $months): void
{
    $items = hudson_cart_items();
    $slug = null;
    foreach ($items as &$item) {
        if (hudson_cart_item_key($item) !== $key) continue;
        if (!hudson_cart_is_service($item)) throw new InvalidArgumentException('This item does not have a billing cycle.');
        $plan = hudson_service_plan((string) $item['plan_slug']);
        if (!$plan || !hudson_billing_term_available($plan, $months)) throw new InvalidArgumentException('Choose an available billing cycle.');
        $item['months'] = $months;
        $slug = (string) $item['plan_slug'];
        break;
    }
    unset($item);
    if ($slug === null) throw new InvalidArgumentException('That item is no longer in your cart.');
    $addons = array_column(hudson_service_addons(), null, 'id');
    foreach ($items as &$item) {
        if (($item['type'] ?? '') !== 'addon' || ($item['plan_slug'] ?? '') !== $slug) continue;
        $addon = $addons[(int) $item['addon_id']];
        $addonMonths = hudson_addon_billing_months($addon, $months);
        if (!hudson_billing_term_available($addon, $addonMonths)) throw new InvalidArgumentException('An add-on is not available for that billing cycle.');
        $item['months'] = $addonMonths;
    }
    unset($item);
    hudson_cart_save($items);
}

function hudson_cart_purchase_button(string $slug, string $label = 'Add to cart', string $class = 'button', string $describedBy = ''): void
{
    $plan = hudson_service_plan($slug);
    if (!$plan || !empty($plan['hidden'])) return;
    $terms = hudson_billing_available_terms($plan);
    if (!$terms) return;
    echo '<form method="post" action="/cart/" class="cart-purchase-form">' . hudson_csrf_field();
    echo '<input type="hidden" name="action" value="add_plan"><input type="hidden" name="plan" value="' . hudson_escape($slug) . '"><input type="hidden" name="term" value="' . (int) array_key_first($terms) . '">';
    echo '<button type="submit" class="' . hudson_escape($class) . '"' . ($describedBy !== '' ? ' aria-describedby="' . hudson_escape($describedBy) . '"' : '') . '>' . hudson_escape($label) . '</button></form>';
}

/* Adds any sellable plan. $options: primary_domain for hosting; hostname, control_panel, operating_system for VPS. */
function hudson_cart_add_plan(string $slug, int $months, array $options = []): void
{
    $plan = hudson_service_plan($slug);
    if (!$plan) throw new RuntimeException('That plan is not available.');
    if (($plan['billing_mode'] ?? '') === 'one_time') $months = 1;
    if (!hudson_billing_term_available($plan, $months)) throw new InvalidArgumentException('Choose an available billing term.');
    $type = (string) $plan['service_type'];
    $item = ['type' => $type, 'plan_slug' => $slug, 'months' => $months];
    if ($type === 'hosting') {
        $domain = trim((string) ($options['primary_domain'] ?? ''));
        if ($domain !== '') {
            $domain = hudson_domain_normalize($domain);
            if (!preg_match(HUDSON_DOMAIN_PATTERN, $domain)) throw new InvalidArgumentException('Enter a valid primary domain.');
        }
        $item['primary_domain'] = $domain;
    } elseif ($type === 'vps') {
        if (empty($options['root_password'])) $options['root_password'] = bin2hex(random_bytes(16)) . 'A1';
        $item += hudson_vps_options_validate($options);
    }
    // One hosting plan and one VPS per order. Other products can be combined freely.
    $items = array_values(array_filter(hudson_cart_items(), static function (array $row) use ($type, $slug): bool {
        if (($row['type'] ?? '') === 'addon' && in_array($type, ['hosting', 'vps'], true)) {
            $rowPlan = hudson_service_plan((string) ($row['plan_slug'] ?? ''));
            return $rowPlan && $rowPlan['service_type'] !== $type;
        }
        if (($row['type'] ?? '') !== $type) return true;
        return $type === 'other' && ($row['plan_slug'] ?? '') !== $slug;
    }));
    $items[] = $item;
    hudson_cart_save($items);
}

function hudson_cart_set_domain(string $domain, bool $register = false, int $years = 1, bool $privacy = false): void
{
    $domain = hudson_domain_normalize($domain);
    if (!preg_match(HUDSON_DOMAIN_PATTERN, $domain)) throw new InvalidArgumentException('Enter a valid domain name.');
    $items = hudson_cart_items();
    $changed = false;
    $oldDomain = '';
    foreach ($items as &$item) {
        if ($item['type'] !== 'hosting') continue;
        $oldDomain = (string) ($item['primary_domain'] ?? '');
        $item['primary_domain'] = $domain;
        $changed = true;
    }
    unset($item);
    if (!$changed) throw new RuntimeException('This product does not use a domain name.');
    // Replace only the registration that belonged to this hosting plan; other domains stay in the cart.
    $items = array_values(array_filter($items, static fn (array $item): bool => !hudson_cart_is_domain($item) || !in_array($item['domain'], [$domain, $oldDomain], true) || ($item['domain'] === $domain && !$register)));
    if ($register) {
        if ($years < 1 || $years > 10) throw new InvalidArgumentException('Choose a registration term from one to 10 years.');
        if (!hudson_domain_tld($domain, hudson_domain_prices())) throw new InvalidArgumentException('That domain extension is not offered.');
        $items[] = ['type' => 'domain_registration', 'domain' => $domain, 'years' => $years, 'privacy' => $privacy, 'auth_code' => ''];
    }
    hudson_cart_save($items);
}

/* Add-ons the customer could pick, grouped by plan slug. */
function hudson_cart_available_addons(): array
{
    $available = [];
    $addons = hudson_service_addons();
    foreach (hudson_cart_items() as $item) {
        if (!hudson_cart_is_service($item)) continue;
        $plan = hudson_service_plan((string) $item['plan_slug']);
        foreach ($addons as $addon) {
            if (empty($addon['active']) || !in_array((int) $plan['id'], $addon['plan_ids'], true)) continue;
            $months = hudson_addon_billing_months($addon, (int) $item['months']);
            if (!hudson_billing_term_available($addon, $months)) continue;
            // An add-on offered for several plans in the cart attaches to the first one.
            $available[(int) $addon['id']] ??= ['addon' => $addon, 'plan_slug' => (string) $plan['slug'], 'months' => $months, 'price' => (float) $addon[hudson_billing_price_column($months)]];
        }
    }
    return $available;
}

function hudson_cart_set_addons(array $ids): void
{
    $available = hudson_cart_available_addons();
    $items = array_values(array_filter(hudson_cart_items(), static fn (array $item): bool => $item['type'] !== 'addon'));
    foreach (array_unique(array_map('intval', $ids)) as $id) {
        if (!isset($available[$id])) continue;
        $items[] = ['type' => 'addon', 'addon_id' => $id, 'plan_slug' => $available[$id]['plan_slug'], 'months' => $available[$id]['months']];
    }
    hudson_cart_save($items);
}

function hudson_cart_add_domains(array $selections): void
{
    if (!$selections || count($selections) > 10) throw new InvalidArgumentException('Choose between one and 10 domains.');
    $prices = hudson_domain_prices();
    $items = hudson_cart_items();
    foreach ($selections as $row) {
        $domain = hudson_domain_normalize((string) ($row['domain'] ?? ''));
        hudson_domain_registration_parts($domain, $prices);
        $kind = (string) ($row['kind'] ?? 'registration');
        if (!in_array($kind, ['registration', 'transfer'], true)) throw new InvalidArgumentException('Choose registration or transfer.');
        $years = $kind === 'registration' ? (int) ($row['years'] ?? 1) : 1;
        if ($years < 1 || $years > 10) throw new InvalidArgumentException('Choose a registration term from one to 10 years.');
        if (!hudson_domain_tld($domain, $prices)) throw new InvalidArgumentException('That domain extension is not offered.');
        $auth = trim((string) ($row['auth_code'] ?? ''));
        if ($kind === 'transfer' && $auth === '') throw new InvalidArgumentException('Enter the transfer key for ' . $domain . '.');
        $items[] = ['type' => 'domain_' . $kind, 'domain' => $domain, 'years' => $years, 'privacy' => !empty($row['privacy']), 'auth_code' => $auth];
    }
    hudson_cart_save($items);
}

function hudson_cart_domain_privacy_label(string $tld, bool $privacy): string
{
    return $tld === 'us' ? '.us domains cannot use privacy' : ($privacy ? 'Advanced privacy' : 'Basic privacy included');
}

/* Prices are always looked up again here; nothing the browser sent is trusted. */
function hudson_cart_quote(?int $userId = null): array
{
    $lines = [];
    $total = 0.0;
    $prices = hudson_domain_prices();
    $addons = null;
    foreach (hudson_cart_items() as $item) {
        $type = (string) $item['type'];
        $line = ['key' => hudson_cart_item_key($item), 'type' => $type];
        if (hudson_cart_is_domain($item)) {
            $domain = hudson_domain_normalize((string) $item['domain']);
            $kind = $type === 'domain_transfer' ? 'transfer' : 'registration';
            $years = $kind === 'registration' ? (int) ($item['years'] ?? 1) : 1;
            $tld = hudson_domain_tld($domain, $prices);
            if (!$tld || $years < 1 || $years > 10) throw new RuntimeException($domain . ' is no longer available for ordering.');
            $privacy = !empty($item['privacy']) && $tld !== 'us';
            $line['name'] = $domain;
            $line['options'] = ucfirst($kind) . ' · ' . $years . ($years === 1 ? ' year' : ' years') . ' · ' . hudson_cart_domain_privacy_label($tld, $privacy);
            $line['price'] = round((float) $prices[$tld][$kind . '_price'] * $years + ($privacy ? (float) $prices[$tld]['privacy_price'] * $years : 0), 2);
        } elseif ($type === 'addon') {
            $addons ??= array_column(hudson_service_addons(), null, 'id');
            $addon = $addons[(int) $item['addon_id']];
            $line['name'] = (string) $addon['name'];
            $line['options'] = 'Add-on · ' . hudson_billing_term_label($addon, (int) $item['months']);
            $line['price'] = (float) $addon[hudson_addon_price_column($addon, (int) $item['months'])];
        } else {
            $plan = hudson_service_plan((string) $item['plan_slug']);
            $months = (int) $item['months'];
            $details = [hudson_billing_term_label($plan, $months)];
            if ($type === 'hosting') $details[] = ($item['primary_domain'] ?? '') !== '' ? (string) $item['primary_domain'] : 'Domain needed';
            if ($type === 'vps') {
                $details[] = (string) $item['hostname'];
                $details[] = ($item['control_panel'] ?? '') === 'selfmanaged' ? 'Self managed' : 'HudsonPanel';
            }
            $line['name'] = (string) $plan['name'];
            $line['options'] = implode(' · ', $details);
            $line['price'] = (float) $plan[hudson_billing_require_available_term($plan, $months)];
        }
        $total += $line['price'];
        $lines[] = $line;
    }
    return ['items' => $lines, 'subtotal' => round($total, 2), 'total' => round($total, 2), 'currency' => hudson_currency()];
}

/* Turns the cart into one order with all of its services, domains and add-ons. */
function hudson_cart_checkout_create(int $userId, array $billing = []): int
{
    $items = hudson_cart_items();
    if (!$items) throw new RuntimeException('Your cart is empty.');
    $prices = hudson_domain_prices();
    $addonCatalog = array_column(hudson_service_addons(), null, 'id');
    $orderItems = $domains = $services = $addons = [];
    $registrar = null;

    foreach ($items as $item) {
        $type = (string) $item['type'];
        if (hudson_cart_is_domain($item)) {
            $domain = hudson_domain_normalize((string) $item['domain']);
            hudson_domain_registration_parts($domain, $prices);
            hudson_domain_assert_available_to_customer($domain, $userId);
            $kind = $type === 'domain_transfer' ? 'transfer' : 'registration';
            $years = $kind === 'registration' ? (int) $item['years'] : 1;
            $tld = hudson_domain_tld($domain, $prices);
            if (!$tld) throw new RuntimeException('A domain in your cart is no longer available.');
            $auth = trim((string) ($item['auth_code'] ?? ''));
            if ($kind === 'transfer' && $auth === '') throw new RuntimeException('Enter the transfer key for ' . $domain . '.');
            if ($kind === 'registration') {
                $registrar ??= hudson_domain_registrar();
                if (!hudson_domain_is_available($registrar->checkAvailability($domain))) throw new RuntimeException($domain . ' is no longer available.');
            }
            $price = (float) $prices[$tld][$kind . '_price'];
            $privacy = !empty($item['privacy']) && $tld !== 'us';
            $term = $years . ($years === 1 ? ' year' : ' years');
            $orderItems[] = ['product_type' => 'domain_' . $kind, 'product_reference' => $domain, 'description' => ucfirst($kind) . ': ' . $domain . ' · ' . $term, 'quantity' => $years, 'unit_price' => $price];
            if ($privacy) $orderItems[] = ['product_type' => 'domain_privacy', 'product_reference' => $domain, 'description' => 'Advanced privacy: ' . $domain . ' · ' . $term, 'quantity' => $years, 'unit_price' => (float) $prices[$tld]['privacy_price']];
            $domains[] = ['domain' => $domain, 'kind' => $kind, 'price' => $price, 'privacy' => $privacy, 'auth_code' => $auth, 'years' => $years];
        } elseif ($type === 'addon') {
            $addon = $addonCatalog[(int) $item['addon_id']];
            $months = (int) $item['months'];
            $orderItems[] = ['product_type' => 'addon', 'product_reference' => (string) $addon['slug'], 'description' => $addon['name'] . ' · ' . hudson_billing_term_label($addon, $months), 'quantity' => 1, 'unit_price' => (float) $addon[hudson_addon_price_column($addon, $months)]];
            $addons[] = ['addon' => $addon, 'months' => $months, 'plan_slug' => (string) $item['plan_slug']];
        } else {
            $plan = hudson_service_plan((string) $item['plan_slug']);
            $months = (int) $item['months'];
            $price = (float) $plan[hudson_billing_require_available_term($plan, $months)];
            $service = ['plan' => $plan, 'months' => $months, 'item' => $item, 'domain' => null];
            $description = $plan['name'] . ' · ' . hudson_billing_term_label($plan, $months);
            if ($type === 'hosting') {
                $domain = hudson_domain_normalize((string) ($item['primary_domain'] ?? ''));
                if (!preg_match(HUDSON_DOMAIN_PATTERN, $domain)) throw new RuntimeException('Add the domain you will use with ' . $plan['name'] . '.');
                hudson_domain_assert_available_to_customer($domain, $userId);
                $service['domain'] = $domain;
                $description .= ' · ' . $domain;
            } elseif ($type === 'vps') {
                $service['item'] = hudson_vps_options_validate($item) + $item;
                $description .= ' · ' . $service['item']['hostname'];
            }
            // A free plan can be used once per customer.
            if ($price < 0.01) {
                $query = hudson_database()->prepare("SELECT 1 FROM service_orders so INNER JOIN orders o ON o.id=so.order_id WHERE so.user_id=? AND so.service_plan_id=? AND so.status<>'cancelled' AND o.status NOT IN('cancelled','refunded','failed') LIMIT 1");
                $query->execute([$userId, (int) $plan['id']]);
                if ($query->fetchColumn()) throw new RuntimeException($plan['name'] . ' is already on this account.');
            }
            $orderItems[] = ['product_type' => $type, 'product_reference' => (string) $plan['slug'], 'description' => $description, 'quantity' => 1, 'unit_price' => $price];
            $services[] = $service;
        }
    }

    $contact = null;
    if ($domains) {
        $query = hudson_database()->prepare('SELECT first_name,last_name,company,email,phone FROM users WHERE id=? LIMIT 1');
        $query->execute([$userId]);
        $customer = $query->fetch();
        if (!$customer) throw new RuntimeException('Your customer account is unavailable.');
        $contact = ['first_name' => $customer['first_name'], 'last_name' => $customer['last_name'], 'email' => $customer['email'],
            'organization' => $billing['company'] ?? $customer['company'] ?? '', 'phone' => $billing['phone'] ?? $customer['phone'] ?? ''];
        foreach (['address1', 'address2', 'city', 'state_province', 'postal_code', 'country_code'] as $key) $contact[$key] = $billing[$key] ?? '';
        $contact = hudson_domain_contact_validate($contact);
    }

    $orderId = hudson_order_create($userId, $orderItems, 'pending_admin_approval', 'pay_later');
    $db = hudson_database();
    $db->beginTransaction();
    try {
        foreach ($domains as $row) hudson_cart_attach_domain($orderId, $userId, $row, $contact);
        $serviceIds = [];
        foreach ($services as $service) {
            $db->prepare('INSERT INTO service_orders(order_id,user_id,service_plan_id,billing_term_months,requested_domain)VALUES(?,?,?,?,?)')->execute([$orderId, $userId, (int) $service['plan']['id'], $service['months'], $service['domain']]);
            $serviceId = (int) $db->lastInsertId();
            $serviceIds[(string) $service['plan']['slug']] = $serviceId;
            if ($service['plan']['service_type'] === 'vps') hudson_vps_create_for_service_order($serviceId, $userId, $service['item'], $service['months']);
        }
        foreach ($addons as $row) {
            $serviceId = $serviceIds[$row['plan_slug']] ?? 0;
            if (!$serviceId) throw new RuntimeException('An add-on could not be matched to the selected product.');
            hudson_addon_attach_order($orderId, $serviceId, $row['addon'], $row['months']);
        }
        $db->commit();
    } catch (Throwable $exception) {
        if ($db->inTransaction()) $db->rollBack();
        $db->prepare("UPDATE orders SET status='cancelled',failure_reason='Cart order setup failed' WHERE id=?")->execute([$orderId]);
        throw $exception;
    }
    return $orderId;
}

function hudson_cart_attach_domain(int $orderId, int $userId, array $row, ?array $contact): void
{
    $db = hudson_database();
    $transfer = $row['kind'] === 'transfer';
    $db->prepare("INSERT INTO domains(user_id,domain_name,registration_relationship,registrar_provider,registration_status,dns_status,payment_status,privacy_selected,privacy_billing_status)VALUES(?,?,?,'enom',?,'pending_delegation','pending',?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)")
        ->execute([$userId, $row['domain'], $transfer ? 'transferred' : 'registered', $transfer ? 'transferring' : 'pending_admin_approval', $row['privacy'] ? 1 : 0, $row['privacy'] ? 'pending' : 'not_selected']);
    $domainId = (int) $db->lastInsertId();
    $owner = $db->prepare('SELECT user_id FROM domains WHERE id=?');
    $owner->execute([$domainId]);
    if ((int) $owner->fetchColumn() !== $userId) throw new RuntimeException('One selected domain is already attached to another account.');
    $ip = filter_var((string) ($_SERVER['REMOTE_ADDR'] ?? ''), FILTER_VALIDATE_IP) ?: null;
    $db->prepare('INSERT INTO domain_orders(order_id,domain_id,user_id,order_type,status,idempotency_key,customer_price,encrypted_auth_code,years,privacy_selected,end_user_ip)VALUES(?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$orderId, $domainId, $userId, $row['kind'], 'pending_payment', hash('sha256', $orderId . '|' . $domainId . '|' . $row['kind']), $row['price'], $row['auth_code'] !== '' ? hudson_domain_secret_encrypt($row['auth_code']) : null, $row['years'], $row['privacy'] ? 1 : 0, $ip]);
    if ($contact) {
        $columns = ['first_name', 'last_name', 'organization', 'email', 'phone', 'address1', 'address2', 'city', 'state_province', 'postal_code', 'country_code'];
        $updates = implode(',', array_map(static fn (string $column): string => $column . '=VALUES(' . $column . ')', $columns));
        $db->prepare('INSERT INTO domain_contacts(domain_id,' . implode(',', $columns) . ')VALUES(?' . str_repeat(',?', count($columns)) . ') ON DUPLICATE KEY UPDATE ' . $updates)
            ->execute([$domainId, ...array_map(static fn (string $column) => $contact[$column], $columns)]);
    }
    $db->prepare("INSERT IGNORE INTO dns_zones(domain_id,provider,provider_zone_id,status)VALUES(?,'powerdns',?,'pending')")->execute([$domainId, $row['domain'] . '.']);
    hudson_domain_audit($domainId, $userId, 'customer', 'domain_order_created', null, ['order_id' => $orderId, 'type' => $row['kind'], 'privacy' => $row['privacy'], 'years' => $row['years']], 'store', 'pending');
}
