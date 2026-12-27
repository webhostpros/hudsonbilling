<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$user = hudson_current_user();
$serviceOrderId = (int) ($_GET['service'] ?? 0);
$tool = strtolower(trim((string) ($_GET['tool'] ?? 'panel')));
$allowedTools = [
    'panel' => '/account',
    'websites' => '/websites',
    'email' => '/email/manage',
    'databases' => '/databases',
];

if (!$user) {
    $next = '/account/panel.php?' . http_build_query([
        'service' => $serviceOrderId,
        'tool' => array_key_exists($tool, $allowedTools) ? $tool : 'panel',
    ], '', '&', PHP_QUERY_RFC3986);
    hudson_redirect('/account/?view=login&next=' . rawurlencode($next));
}

if (($user['role'] ?? '') !== 'customer' || ($user['status'] ?? '') !== 'active' || $serviceOrderId < 1 || !array_key_exists($tool, $allowedTools)) {
    hudson_redirect('/account/?view=services');
}

try {
    $query = hudson_database()->prepare("SELECT h.provider_account_id,h.external_server_id FROM hosting_accounts h INNER JOIN service_orders so ON so.id=h.service_order_id WHERE h.service_order_id=? AND h.user_id=? AND so.user_id=h.user_id AND h.status='active' AND so.status='active' LIMIT 1");
    $query->execute([$serviceOrderId, (int) $user['id']]);
    $account = $query->fetch();
    if (!$account || empty($account['provider_account_id'])) throw new RuntimeException('Panel access is unavailable.');

    $providerAccountId = (string) $account['provider_account_id'];
    $nextPath = $allowedTools[$tool] . '?' . http_build_query([
        'account_id' => $providerAccountId,
    ], '', '&', PHP_QUERY_RFC3986);
    $server = !empty($account['external_server_id']) ? hudson_external_server((int) $account['external_server_id'], true) : null;
    if (!empty($account['external_server_id']) && (!$server || ($server['server_type'] ?? '') !== 'hudsonpanel' || empty($server['active']))) throw new RuntimeException('The mapped HudsonPanel server is unavailable.');
    $signInUrl = hudson_hosting_provisioner($server)->singleSignOn($providerAccountId, $nextPath);
    hudson_redirect($signInUrl);
} catch (Throwable $exception) {
    error_log('HudsonBilling panel launch failed for service order ' . $serviceOrderId . '.');
    hudson_redirect('/account/?view=service&id=' . $serviceOrderId . '&panel_unavailable=1');
}
