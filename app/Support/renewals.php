<?php
declare(strict_types=1);

/* Recurring billing: due dates, renewal invoices, saved-method charges and non-payment suspension. */

/* An invoice, as "o", that the customer still has to pay. */
const HUDSON_UNPAID_INVOICE = "o.removed_at IS NULL AND o.status NOT IN('draft','paid','pending_fulfillment','fulfilled','cancelled','refunded')";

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

/*
 * What one renewal costs, line by line. Invoices and the customer's upcoming payments both use this, so they always agree.
 * A special price kept on the service or add-on wins over the plan's own price.
 */
function hudson_renewal_lines(array $service): array
{
    $months = (int) $service['billing_term_months'];
    $column = hudson_billing_price_column($months);
    $identifier = (string) ($service['requested_domain'] ?: $service['requested_hostname']);
    $price = (float) ($service['renewal_price'] ?? $service[$column]);
    $lines = [];
    if ($price >= 0.01) $lines[] = ['description' => 'Renewal: ' . $service['name'] . ($identifier !== '' ? ' · ' . $identifier : '') . ' · ' . (hudson_billing_terms()[$months] ?? $months . ' months'), 'price' => $price];
    $query = hudson_database()->prepare("SELECT a.*,soa.billing_term_months,soa.renewal_price FROM service_order_addons soa INNER JOIN service_addons a ON a.id=soa.addon_id WHERE soa.service_order_id=? AND soa.status='active' AND soa.billing_mode='recurring' ORDER BY soa.id");
    $query->execute([(int) $service['id']]);
    foreach ($query->fetchAll() as $addon) {
        // Add-ons renew together with their service, so they are priced for the service's term.
        $addonMonths = max(1, (int) $addon['billing_term_months']);
        $addonPrice = (float) ($addon['renewal_price'] ?? $addon[hudson_billing_price_column($addonMonths)]);
        if ($addonMonths !== $months) $addonPrice = hudson_billing_term_available($addon, $months) && $addon['renewal_price'] === null ? (float) $addon[$column] : round($addonPrice * $months / $addonMonths, 2);
        if ($addonPrice >= 0.01) $lines[] = ['description' => 'Renewal: ' . $addon['name'], 'price' => $addonPrice];
    }
    return $lines;
}

/* The price to keep for renewals: only when an administrator typed something other than the normal price. */
function hudson_renewal_special_price(float $price, float $normal): ?float
{
    return abs($price - $normal) < 0.005 ? null : round($price, 2);
}

function hudson_renewals_create_invoices(): array
{
    $db = hudson_database();
    $query = $db->prepare("SELECT so.*,sp.name,sp.monthly_price,sp.annual_price,sp.two_year_price,sp.three_year_price,sp.four_year_price,sp.five_year_price,u.email,u.first_name
        FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN users u ON u.id=so.user_id
        WHERE so.status='active' AND sp.billing_mode='recurring' AND so.next_due_date IS NOT NULL AND so.next_due_date<=DATE_ADD(CURDATE(),INTERVAL ? DAY)
          AND NOT EXISTS(SELECT 1 FROM invoice_product_links l INNER JOIN orders o ON o.id=l.order_id WHERE l.product_type='service' AND l.product_id=so.id AND l.is_renewal=1 AND " . HUDSON_UNPAID_INVOICE . ")
        ORDER BY so.id");
    $query->execute([(int) hudson_setting('renewal_days')]);
    $created = $failed = 0;
    foreach ($query->fetchAll() as $service) {
        $notice = null;
        try {
            hudson_automation_atomic('renewal:' . $service['id'] . ':' . $service['next_due_date'], 'renewal_invoice', (int) $service['id'], static function () use ($service, &$notice): void {
                $notice = hudson_renewal_create_invoice($service);
            });
        } catch (Throwable $exception) {
            $failed++;
            error_log('HudsonBilling renewal invoice failed for service ' . $service['id'] . ': ' . $exception->getMessage());
            continue;
        }
        if (!$notice) continue;
        $created++;
        hudson_domain_send_notice((string) $service['email'], 'renewal_invoice', 'Your renewal invoice for ' . $service['name'], $notice, null, (int) $service['user_id'], hudson_site_url('account/?view=billing'));
    }
    return ['created' => $created, 'failed' => $failed];
}

/* Runs inside one database step. Returns the message for the customer, or null when there is nothing to pay. */
function hudson_renewal_create_invoice(array $service): ?string
{
    $db = hudson_database();
    $serviceId = (int) $service['id'];
    $items = array_map(static fn (array $line): array => ['product_type' => 'custom_invoice', 'product_reference' => 'renewal:' . $serviceId, 'description' => $line['description'], 'quantity' => 1, 'unit_price' => $line['price']], hudson_renewal_lines($service));
    if (!$items) {
        hudson_renewal_advance($serviceId);
        return null;
    }
    $orderId = hudson_order_create((int) $service['user_id'], $items, 'pending_payment', 'pay_later');
    $due = max((string) $service['next_due_date'], date('Y-m-d'));
    $db->prepare('UPDATE orders SET invoice_date=CURDATE(),due_date=? WHERE id=?')->execute([$due, $orderId]);
    $db->prepare("INSERT INTO invoice_product_links(order_id,user_id,product_type,product_id,is_renewal)VALUES(?,?,'service',?,1)")->execute([$orderId, (int) $service['user_id'], $serviceId]);
    $query = $db->prepare('SELECT order_number,total FROM orders WHERE id=?');
    $query->execute([$orderId]);
    $order = $query->fetch();
    return 'Hi ' . $service['first_name'] . ', invoice ' . $order['order_number'] . ' for ' . hudson_money($order['total']) . ' is due ' . date('F j, Y', strtotime($due)) . '.';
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
        hudson_automation_atomic('renewal-settled:' . $orderId, 'renewal_settled', $orderId, static function () use ($serviceId, $orderId): void {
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
    if (hudson_automation_atomic('renewal-settled:' . $orderId, 'renewal_settled', $orderId, static fn () => hudson_renewal_advance($serviceId))) hudson_service_restore($serviceId);
}

/* Catches up on anything a crash or an unreachable server left unfinished. */
function hudson_renewals_catch_up(): array
{
    $db = hudson_database();
    $finished = $restored = 0;
    // A paid renewal is always moved on to "fulfilled", so one still marked "paid" was interrupted.
    foreach ($db->query("SELECT o.id FROM orders o INNER JOIN invoice_product_links l ON l.order_id=o.id WHERE o.status='paid' AND o.removed_at IS NULL AND l.is_renewal=1 AND o.paid_at>DATE_SUB(NOW(),INTERVAL 60 DAY)")->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
        hudson_invoice_payment_settled((int) $orderId);
        $finished++;
    }
    foreach ($db->query("SELECT so.id FROM service_orders so WHERE so.status='suspended' AND so.suspended_for_payment=1 AND NOT EXISTS(SELECT 1 FROM invoice_product_links l INNER JOIN orders o ON o.id=l.order_id WHERE l.product_type='service' AND l.product_id=so.id AND o.due_date<CURDATE() AND " . HUDSON_UNPAID_INVOICE . ")")->fetchAll(PDO::FETCH_COLUMN) as $serviceId) {
        hudson_service_restore((int) $serviceId);
        $restored++;
    }
    return ['finished' => $finished, 'restored' => $restored];
}

/* Services past the grace period that are still running, because their server could not be reached. */
function hudson_renewals_not_suspended(): int
{
    $grace = (int) hudson_setting('suspend_days');
    if ($grace < 1) return 0;
    $query = hudson_database()->prepare("SELECT COUNT(DISTINCT so.id) FROM service_orders so INNER JOIN invoice_product_links l ON l.product_type='service' AND l.product_id=so.id INNER JOIN orders o ON o.id=l.order_id WHERE so.status='active' AND so.never_suspend=0 AND o.due_date<DATE_SUB(CURDATE(),INTERVAL ? DAY) AND " . HUDSON_UNPAID_INVOICE);
    $query->execute([$grace]);
    return (int) $query->fetchColumn();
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
        hudson_with_lock('order_' . $orderId, 60, static function () use ($orderId, $adminId): void {
            // PayPal can report one payment twice at the same moment; only the first sets the order up.
            $query = hudson_database()->prepare('SELECT status FROM orders WHERE id=?');
            $query->execute([$orderId]);
            if ($query->fetchColumn() === 'paid') hudson_order_activate($orderId, $adminId);
        });
    } catch (Throwable $exception) {
        // The payment itself is safe; only the follow-up needs a person.
        error_log('HudsonBilling could not finish paid order ' . $orderId . ': ' . $exception->getMessage());
        hudson_domain_notify_admin('activation_failed', 'Order needs your help', 'Order #' . $orderId . ' is paid but could not be set up automatically: ' . $exception->getMessage(), null, null, hudson_site_url(hudson_admin_url(['view' => 'orders'])));
    }
}

/* Tries a saved method up to three times, two days apart, starting on the due date. A missed night is picked up on the next one. */
function hudson_renewals_charge_due(): array
{
    $rows = hudson_database()->query("SELECT o.id,o.user_id,(SELECT m.id FROM payment_methods m WHERE m.user_id=o.user_id AND m.provider='paypal' AND m.status='active' ORDER BY m.is_default DESC,m.updated_at DESC LIMIT 1) AS method_id
        FROM orders o INNER JOIN invoice_product_links l ON l.order_id=o.id
        WHERE o.status='pending_payment' AND o.removed_at IS NULL AND o.due_date BETWEEN DATE_SUB(CURDATE(),INTERVAL 14 DAY) AND CURDATE() AND l.is_renewal=1
          AND (SELECT COUNT(*) FROM automation_events e WHERE e.event_type='renewal_charge' AND e.object_id=o.id)<3
          AND NOT EXISTS(SELECT 1 FROM automation_events e WHERE e.event_type='renewal_charge' AND e.object_id=o.id AND e.created_at>=DATE_SUB(CURDATE(),INTERVAL 1 DAY))")->fetchAll();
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

/* Pauses or resumes a service on its own server, then records it. Services set up by hand are only recorded. */
function hudson_service_panel_action(int $serviceOrderId, string $action): void
{
    $db = hudson_database();
    $status = $action === 'suspend' ? 'suspended' : 'active';
    $query = $db->prepare("SELECT * FROM hosting_accounts WHERE service_order_id=? AND status<>'cancelled' LIMIT 1");
    $query->execute([$serviceOrderId]);
    if ($account = $query->fetch()) {
        if (!empty($account['provider_account_id'])) {
            $server = hudson_external_server((int) $account['external_server_id'], true);
            if (!$server) throw new RuntimeException('The hosting server connection is unavailable.');
            $panel = hudson_hosting_provisioner($server);
            $externalId = (string) $account['provider_account_id'];
            try {
                $action === 'suspend' ? $panel->suspend($externalId) : $panel->activate($externalId);
            } catch (Throwable $exception) {
                // Nothing is wrong when the account is already the way we want it.
                if (($panel->status($externalId)['status'] ?? '') !== $status) throw $exception;
            }
        }
        $db->prepare('UPDATE hosting_accounts SET status=? WHERE id=?')->execute([$status, (int) $account['id']]);
    }
    $query = $db->prepare("SELECT * FROM vps_services WHERE service_order_id=? AND status IN('active','suspended') LIMIT 1");
    $query->execute([$serviceOrderId]);
    if ($vps = $query->fetch()) {
        if (!empty($vps['virtualizor_vps_id']) && !empty($vps['external_server_id'])) {
            $server = hudson_external_server((int) $vps['external_server_id'], true);
            if (!$server) throw new RuntimeException('The VPS server connection is unavailable.');
            hudson_virtualizor_set_suspended($server, (string) $vps['virtualizor_vps_id'], $action === 'suspend');
        }
        $db->prepare('UPDATE vps_services SET status=? WHERE id=?')->execute([$status, (int) $vps['id']]);
    }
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
