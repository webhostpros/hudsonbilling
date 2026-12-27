<?php
declare(strict_types=1);

/* Recurring billing: due dates, renewal invoices, saved-method charges and non-payment suspension. */

function hudson_renewal_start_service(int $serviceOrderId): void
{
    hudson_database()->prepare("UPDATE service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id SET so.next_due_date=DATE_ADD(CURDATE(),INTERVAL so.billing_term_months MONTH) WHERE so.id=? AND so.next_due_date IS NULL AND sp.billing_mode='recurring'")->execute([$serviceOrderId]);
}

function hudson_renewal_start_order(int $orderId): void
{
    hudson_database()->prepare("UPDATE service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id SET so.next_due_date=DATE_ADD(CURDATE(),INTERVAL so.billing_term_months MONTH) WHERE so.order_id=? AND so.next_due_date IS NULL AND sp.billing_mode='recurring'")->execute([$orderId]);
}

/* The service a renewal invoice belongs to, or null for any other invoice. */
function hudson_renewal_service_id(int $orderId): ?int
{
    $query = hudson_database()->prepare("SELECT product_id FROM invoice_product_links WHERE order_id=? AND product_type='service' AND is_renewal=1");
    $query->execute([$orderId]);
    return ((int) $query->fetchColumn()) ?: null;
}

function hudson_renewals_create_invoices(): array
{
    $db = hudson_database();
    $query = $db->prepare("SELECT so.*,sp.name,sp.monthly_price,sp.annual_price,sp.two_year_price,sp.three_year_price,sp.four_year_price,sp.five_year_price,u.email,u.first_name
        FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN users u ON u.id=so.user_id
        WHERE so.status='active' AND sp.billing_mode='recurring' AND so.next_due_date IS NOT NULL AND so.next_due_date<=DATE_ADD(CURDATE(),INTERVAL ? DAY) ORDER BY so.id");
    $query->execute([(int) hudson_setting('renewal_days')]);
    $created = $failed = 0;
    foreach ($query->fetchAll() as $service) {
        try {
            $done = hudson_automation_once('renewal:' . $service['id'] . ':' . $service['next_due_date'], 'renewal_invoice', (int) $service['id'], static fn () => hudson_renewal_create_invoice($service));
            if ($done) $created++;
        } catch (Throwable $exception) {
            $failed++;
            error_log('HudsonBilling renewal invoice failed for service ' . $service['id'] . ': ' . $exception->getMessage());
        }
    }
    return ['created' => $created, 'failed' => $failed];
}

function hudson_renewal_create_invoice(array $service): void
{
    $db = hudson_database();
    $serviceId = (int) $service['id'];
    $months = (int) $service['billing_term_months'];
    $price = (float) $service[hudson_billing_price_column($months)];
    $identifier = (string) ($service['requested_domain'] ?: $service['requested_hostname']);
    $items = [];
    if ($price >= 0.01) $items[] = ['product_type' => 'custom_invoice', 'product_reference' => 'renewal:' . $serviceId, 'description' => 'Renewal: ' . $service['name'] . ($identifier !== '' ? ' · ' . $identifier : '') . ' · ' . (hudson_billing_terms()[$months] ?? $months . ' months'), 'quantity' => 1, 'unit_price' => $price];
    $addons = $db->prepare("SELECT a.*,soa.billing_term_months FROM service_order_addons soa INNER JOIN service_addons a ON a.id=soa.addon_id WHERE soa.service_order_id=? AND soa.status='active' AND soa.billing_mode='recurring'");
    $addons->execute([$serviceId]);
    foreach ($addons->fetchAll() as $addon) {
        $addonPrice = (float) $addon[hudson_billing_price_column((int) $addon['billing_term_months'])];
        if ($addonPrice >= 0.01) $items[] = ['product_type' => 'custom_invoice', 'product_reference' => 'renewal:' . $serviceId, 'description' => 'Renewal: ' . $addon['name'], 'quantity' => 1, 'unit_price' => $addonPrice];
    }
    if (!$items) {
        hudson_renewal_advance($serviceId);
        return;
    }
    $orderId = hudson_order_create((int) $service['user_id'], $items, 'pending_payment', 'pay_later');
    try {
        $due = max((string) $service['next_due_date'], date('Y-m-d'));
        $db->prepare('UPDATE orders SET invoice_date=CURDATE(),due_date=? WHERE id=?')->execute([$due, $orderId]);
        $db->prepare("INSERT INTO invoice_product_links(order_id,user_id,product_type,product_id,is_renewal)VALUES(?,?,'service',?,1)")->execute([$orderId, (int) $service['user_id'], $serviceId]);
    } catch (Throwable $exception) {
        $db->prepare('DELETE FROM orders WHERE id=?')->execute([$orderId]);
        throw $exception;
    }
    $query = $db->prepare('SELECT order_number,total FROM orders WHERE id=?');
    $query->execute([$orderId]);
    $order = $query->fetch();
    hudson_domain_send_notice((string) $service['email'], 'renewal_invoice', 'Your renewal invoice for ' . $service['name'], 'Hi ' . $service['first_name'] . ', invoice ' . $order['order_number'] . ' for ' . hudson_money($order['total']) . ' is due ' . date('F j, Y', strtotime($due)) . '.', null, (int) $service['user_id'], hudson_site_url('account/?view=billing'));
}

/* Moves the due date on by one term, measured from the old due date so billing days do not drift. */
function hudson_renewal_advance(int $serviceOrderId): void
{
    hudson_database()->prepare('UPDATE service_orders SET next_due_date=DATE_ADD(next_due_date,INTERVAL billing_term_months MONTH) WHERE id=? AND next_due_date IS NOT NULL')->execute([$serviceOrderId]);
    hudson_database()->prepare('UPDATE vps_services v INNER JOIN service_orders so ON so.id=v.service_order_id SET v.renewal_date=so.next_due_date WHERE so.id=?')->execute([$serviceOrderId]);
}

/* Runs once an invoice is paid, however it was paid. Safe to call more than once. */
function hudson_invoice_payment_settled(int $orderId): void
{
    $serviceId = hudson_renewal_service_id($orderId);
    if ($serviceId !== null) {
        hudson_automation_once('renewal-settled:' . $orderId, 'renewal_settled', $orderId, static function () use ($serviceId, $orderId): void {
            hudson_renewal_advance($serviceId);
            hudson_database()->prepare("UPDATE orders SET status='fulfilled',fulfilled_at=NOW() WHERE id=? AND status='paid'")->execute([$orderId]);
            hudson_database()->prepare("UPDATE order_items SET status='fulfilled' WHERE order_id=?")->execute([$orderId]);
        });
    }
    hudson_invoice_sync_linked_product($orderId);
}

/* An unpaid renewal invoice that is cancelled counts as skipping that period, so billing carries on next term. */
function hudson_renewal_waive(int $orderId): void
{
    $serviceId = hudson_renewal_service_id($orderId);
    if ($serviceId === null) return;
    hudson_automation_once('renewal-settled:' . $orderId, 'renewal_settled', $orderId, static function () use ($serviceId): void {
        hudson_renewal_advance($serviceId);
        hudson_service_restore($serviceId);
    });
}

/* After an online payment: settle the invoice, then activate new orders when the store allows it. */
function hudson_order_payment_received(int $orderId): void
{
    try {
        hudson_invoice_payment_settled($orderId);
        $query = hudson_database()->prepare('SELECT o.status,u.* FROM orders o INNER JOIN users u ON u.id=o.user_id WHERE o.id=?');
        $query->execute([$orderId]);
        $customer = $query->fetch();
        $query = hudson_database()->prepare('SELECT status FROM orders WHERE id=?');
        $query->execute([$orderId]);
        if (!$customer || $query->fetchColumn() !== 'paid' || !hudson_setting_on('auto_activate') || !hudson_service_is_verified($customer)) return;
        // Domain orders always wait for a person, because a registration cannot be undone.
        $query = hudson_database()->prepare('SELECT 1 FROM domain_orders WHERE order_id=? LIMIT 1');
        $query->execute([$orderId]);
        if ($query->fetchColumn()) return;
        $adminId = (int) hudson_database()->query("SELECT id FROM users WHERE role='admin' AND status='active' ORDER BY id LIMIT 1")->fetchColumn();
        hudson_order_activate($orderId, $adminId);
    } catch (Throwable $exception) {
        // The payment itself is safe; only the follow-up needs a person.
        error_log('HudsonBilling could not finish paid order ' . $orderId . ': ' . $exception->getMessage());
        hudson_domain_notify_admin('activation_failed', 'Order needs your help', 'Order #' . $orderId . ' is paid but could not be set up automatically: ' . $exception->getMessage(), null, null, hudson_site_url(hudson_admin_url(['view' => 'orders'])));
    }
}

/* Tries a saved method on the due date and again two and four days later. */
function hudson_renewals_charge_due(): array
{
    $rows = hudson_database()->query("SELECT o.id,o.user_id,(SELECT m.id FROM payment_methods m WHERE m.user_id=o.user_id AND m.provider='paypal' AND m.status='active' ORDER BY m.is_default DESC,m.updated_at DESC LIMIT 1) AS method_id
        FROM orders o INNER JOIN invoice_product_links l ON l.order_id=o.id
        WHERE o.status='pending_payment' AND o.removed_at IS NULL AND DATEDIFF(CURDATE(),o.due_date) IN(0,2,4) AND l.is_renewal=1")->fetchAll();
    $charged = $failed = 0;
    foreach ($rows as $row) {
        if (empty($row['method_id'])) continue;
        // Recorded before charging and never removed, so one day can never charge twice.
        try {
            hudson_database()->prepare('INSERT INTO automation_events(event_key,event_type,object_id)VALUES(?,?,?)')->execute(['renewal-charge:' . $row['id'] . ':' . date('Y-m-d'), 'renewal_charge', (int) $row['id']]);
        } catch (PDOException $exception) {
            continue;
        }
        try {
            hudson_paypal_charge_vaulted((int) $row['id'], (int) $row['method_id']);
            $charged++;
        } catch (Throwable $exception) {
            $failed++;
            error_log('HudsonBilling saved-method charge failed for order ' . $row['id'] . ': ' . $exception->getMessage());
        }
    }
    return ['charged' => $charged, 'failed' => $failed];
}

function hudson_service_panel_action(int $serviceOrderId, string $action): void
{
    $query = hudson_database()->prepare('SELECT * FROM hosting_accounts WHERE service_order_id=? AND provider_account_id IS NOT NULL LIMIT 1');
    $query->execute([$serviceOrderId]);
    $account = $query->fetch();
    if (!$account) return;
    $server = hudson_external_server((int) $account['external_server_id'], true);
    if (!$server) throw new RuntimeException('The hosting server connection is unavailable.');
    $panel = hudson_hosting_provisioner($server);
    $action === 'suspend' ? $panel->suspend((string) $account['provider_account_id']) : $panel->activate((string) $account['provider_account_id']);
    hudson_database()->prepare('UPDATE hosting_accounts SET status=? WHERE id=?')->execute([$action === 'suspend' ? 'suspended' : 'active', (int) $account['id']]);
}

function hudson_service_suspend_unpaid(int $serviceOrderId): void
{
    $query = hudson_database()->prepare("SELECT so.id,sp.name,so.user_id,u.email FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN users u ON u.id=so.user_id WHERE so.id=? AND so.status='active' AND so.never_suspend=0");
    $query->execute([$serviceOrderId]);
    $service = $query->fetch();
    if (!$service) return;
    try {
        hudson_service_panel_action($serviceOrderId, 'suspend');
    } catch (Throwable $exception) {
        error_log('HudsonBilling could not suspend service ' . $serviceOrderId . ': ' . $exception->getMessage());
        return;
    }
    hudson_database()->prepare("UPDATE service_orders SET status='suspended',suspended_for_payment=1 WHERE id=?")->execute([$serviceOrderId]);
    hudson_domain_send_notice((string) $service['email'], 'service_suspended', $service['name'] . ' is suspended', 'Your invoice is past due, so this service is paused. It comes back as soon as the invoice is paid.', null, (int) $service['user_id'], hudson_site_url('account/?view=billing'));
}

/* Only undoes a suspension made for non-payment; one made by an administrator stays in place. */
function hudson_service_restore(int $serviceOrderId): void
{
    $query = hudson_database()->prepare("SELECT 1 FROM service_orders WHERE id=? AND status='suspended' AND suspended_for_payment=1");
    $query->execute([$serviceOrderId]);
    if (!$query->fetchColumn()) return;
    try {
        hudson_service_panel_action($serviceOrderId, 'unsuspend');
    } catch (Throwable $exception) {
        error_log('HudsonBilling could not restore service ' . $serviceOrderId . ': ' . $exception->getMessage());
        hudson_domain_notify_admin('restore_failed', 'A paid service needs your help', 'Service #' . $serviceOrderId . ' is paid but could not be turned back on: ' . $exception->getMessage());
        return;
    }
    hudson_database()->prepare("UPDATE service_orders SET status='active',suspended_for_payment=0 WHERE id=?")->execute([$serviceOrderId]);
}
