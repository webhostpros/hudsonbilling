<?php
declare(strict_types=1);

// Cart and checkout presentation data only. Pricing and purchase validation stay in cart.php.
function hudson_cart_product_icon(string $type): string
{
    return match ($type) {
        'hosting' => 'fa-server', 'vps' => 'fa-cloud', 'other' => 'fa-box', 'addon' => 'fa-plus', default => 'fa-globe',
    };
}

/* Limits and selling points of a plan, as short phrases. */
function hudson_plan_features(array $plan): array
{
    $features = [];
    if ((int) ($plan['website_limit'] ?? 0) > 0) $features[] = (int) $plan['website_limit'] === 1 ? '1 website' : (int) $plan['website_limit'] . ' websites';
    if ((int) ($plan['cpu_cores'] ?? 0) > 0) $features[] = (int) $plan['cpu_cores'] . ((int) $plan['cpu_cores'] === 1 ? ' CPU core' : ' CPU cores');
    if ((int) ($plan['memory_gb'] ?? 0) > 0) $features[] = (int) $plan['memory_gb'] . ' GB memory';
    if ((int) ($plan['storage_gb'] ?? 0) > 0) $features[] = (int) $plan['storage_gb'] . ' GB storage';
    if ((int) ($plan['bandwidth_gb'] ?? 0) > 0) $features[] = ((int) $plan['bandwidth_gb'] % 1000 === 0 ? (int) $plan['bandwidth_gb'] / 1000 . ' TB' : (int) $plan['bandwidth_gb'] . ' GB') . ' transfer';
    foreach (preg_split('/\R/', (string) ($plan['features'] ?? '')) ?: [] as $line) if (trim($line) !== '') $features[] = trim($line);
    return $features;
}

function hudson_cart_product_plan_details(array $plan): string
{
    return implode(' · ', array_slice(hudson_plan_features($plan), 0, 3));
}

function hudson_cart_product_price(float $price): string
{
    return $price < 0.01 ? 'Free' : hudson_money($price);
}

function hudson_cart_product_cycle_options(array $plan): array
{
    if (($plan['billing_mode'] ?? 'recurring') === 'one_time') return hudson_billing_term_available($plan, 1) ? [1 => 'One-time purchase'] : [];
    $options = [];
    foreach (hudson_billing_available_terms($plan) as $months => $label) {
        $price = (float) $plan[hudson_billing_price_column((int) $months)];
        $monthly = (float) $plan['monthly_price'];
        $saving = (int) $months > 1 && $monthly > 0 ? (int) floor((1 - $price / ($monthly * (int) $months)) * 100) : 0;
        $options[(int) $months] = $label . ' · ' . hudson_cart_product_price($price) . ($saving > 0 ? ' · save ' . $saving . '%' : '');
    }
    return $options;
}

function hudson_cart_product_from_plan(array $plan, ?int $selectedMonths = null, bool $inCart = false): array
{
    $options = hudson_cart_product_cycle_options($plan);
    $months = isset($options[$selectedMonths ?? 0]) ? $selectedMonths : (int) array_key_first($options);
    $price = static fn (int $term): string => hudson_cart_product_price((float) $plan[hudson_billing_price_column($term)]);
    $available = !empty($plan['active']) && empty($plan['hidden']) && (bool) $options;
    return [
        'id' => 'plan-' . $plan['slug'], 'type' => (string) $plan['service_type'], 'context' => 'catalog',
        'name' => (string) $plan['name'], 'icon' => hudson_cart_product_icon((string) $plan['service_type']),
        'details' => hudson_cart_product_plan_details($plan) ?: (string) $plan['description'],
        'price' => $options ? $price((int) $months) : '',
        'cycle_options' => $options ?: [1 => 'Unavailable'], 'cycle_value' => $months ?: 1,
        'cycle_prices' => $options ? array_combine(array_keys($options), array_map($price, array_keys($options))) : [],
        'cycle_editable' => $available && count($options) > 1, 'auto_submit' => false,
        'fields' => ['action' => 'add_plan', 'plan' => (string) $plan['slug']],
        'button_label' => $available ? ($inCart ? 'Update cart' : 'Add to cart') : 'Not available',
        'button_action' => null, 'button_href' => null, 'available' => $available,
    ];
}

function hudson_cart_product_from_item(array $line, array $item, array $plans, string $context = 'selected'): array
{
    $type = (string) $line['type'];
    $service = in_array($type, HUDSON_SERVICE_TYPES, true);
    $plan = $service ? ($plans[(string) ($item['plan_slug'] ?? '')] ?? null) : null;
    $months = (int) ($item['months'] ?? 1);
    $options = $plan ? hudson_cart_product_cycle_options($plan) : [];
    $details = $plan ? hudson_cart_product_plan_details($plan) : '';
    if ($type === 'hosting' && !empty($item['primary_domain'])) $details = (string) $item['primary_domain'];
    if ($type === 'vps' && !empty($item['hostname'])) $details = (string) $item['hostname'];
    if (in_array($type, ['domain_registration', 'domain_transfer'], true)) {
        $months = $type === 'domain_transfer' ? 1 : (int) ($item['years'] ?? 1);
        $options = [$months => ($type === 'domain_transfer' ? 'Transfer' : 'Registration') . ' · ' . $months . ($months === 1 ? ' year' : ' years')];
        $details = hudson_cart_domain_privacy_label(str_ends_with(strtolower((string) $item['domain']), '.us') ? 'us' : '', !empty($item['privacy']));
    }
    if (!$options) $options = [$months => (string) preg_replace('/^Add-on · /u', '', (string) $line['options'])];
    $editable = $service && count($options) > 1;
    $checkout = $context === 'checkout';
    $actionName = $checkout ? 'checkout_action' : 'action';
    $removeAction = $checkout ? 'remove_item' : 'remove';
    return [
        'id' => ($checkout ? 'checkout-item-' : 'cart-item-') . substr(hash('sha256', (string) $line['key']), 0, 12),
        'type' => $type, 'context' => $context, 'name' => (string) $line['name'],
        'icon' => hudson_cart_product_icon($type), 'details' => $details,
        'price' => hudson_cart_product_price((float) $line['price']), 'cycle_options' => $options,
        'cycle_value' => $months, 'cycle_editable' => $editable, 'auto_submit' => $editable,
        'fields' => [$actionName => $editable ? 'update_term' : $removeAction, 'item_key' => (string) $line['key']],
        'form_action' => $checkout ? '/account/checkout.php' : '/cart/', 'button_action_name' => $actionName,
        'button_label' => 'Remove', 'button_action' => $editable ? $removeAction : null,
        'button_href' => null, 'available' => true,
    ];
}

function hudson_cart_product_domain_search(): array
{
    return [
        'id' => 'plan-domain-registration', 'type' => 'domain_search', 'context' => 'catalog',
        'name' => 'Domain registration', 'icon' => 'fa-globe', 'details' => '', 'price' => '',
        'cycle_options' => [1 => 'Registration / transfer'], 'cycle_value' => 1,
        'cycle_editable' => false, 'auto_submit' => false, 'fields' => [],
        'button_label' => 'Find a domain', 'button_action' => null,
        'button_href' => hudson_url('domains/'), 'available' => true,
    ];
}
