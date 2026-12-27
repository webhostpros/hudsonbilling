<?php
declare(strict_types=1);
require dirname(__DIR__, 4) . '/app/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
try {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hudson_verify_csrf()) throw new RuntimeException('Your session expired.');
    $user = hudson_current_user();
    if (!$user) throw new RuntimeException('Sign in to continue.');
    // Payment may happen before email verification; activation still requires it.
    $input = json_decode((string) file_get_contents('php://input'), true);
    $input = is_array($input) ? $input : [];
    // Paying an existing unpaid invoice (for example a Pay Later order) from Billing.
    if (!empty($input['invoice_id'])) {
        $invoiceId = (int) $input['invoice_id'];
        $q = hudson_database()->prepare("SELECT id FROM orders WHERE id=? AND user_id=? AND status='pending_payment' AND removed_at IS NULL AND total>0 AND payment_method IN('pay_later','paypal') LIMIT 1");
        $q->execute([$invoiceId, (int) $user['id']]);
        if (!$q->fetchColumn()) throw new RuntimeException('That invoice is not available for payment.');
        $paypal = hudson_paypal_order_create($invoiceId, (int) $user['id'], false, 'paypal');
        echo json_encode(['id' => $paypal['id']], JSON_THROW_ON_ERROR);
        exit;
    }
    if (trim((string) ($input['domain'] ?? '')) !== '') hudson_cart_set_domain((string) $input['domain'], false);
    $billing = hudson_billing_profile_save((int) $user['id'], $input);
    $orderId = (int) ($_SESSION['paypal_pending_order_id'] ?? 0);
    if ($orderId < 1) {
        $orderId = hudson_cart_checkout_create((int) $user['id'], $billing);
        hudson_database()->prepare("UPDATE orders SET status='pending_payment',payment_method='paypal',payment_provider='paypal' WHERE id=? AND status='pending_admin_approval'")->execute([$orderId]);
        $_SESSION['paypal_pending_order_id'] = $orderId;
    }
    $paypal = hudson_paypal_order_create($orderId, (int) $user['id'], !empty($input['save_payment_method']), (string) ($input['funding_source'] ?? 'paypal'));
    echo json_encode(['id' => $paypal['id']], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    error_log('HudsonBilling PayPal create error: ' . $e->getMessage());
    http_response_code(422);
    echo json_encode(['error' => $e instanceof RuntimeException || $e instanceof InvalidArgumentException ? $e->getMessage() : 'PayPal checkout could not be started.']);
}
