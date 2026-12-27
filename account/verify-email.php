<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$token = strtolower(trim((string) ($_GET['token'] ?? '')));
try {
    $verified = hudson_verify_email_token($token);
    $returnTo=(string)($_SESSION['checkout_verification_return']??'/account/');if($verified)unset($_SESSION['checkout_verification_return']);hudson_redirect($returnTo . (str_contains($returnTo,'?')?'&':'?') . ($verified ? 'verified=1' : 'verification_error=1'));
} catch (Throwable $exception) {
    error_log('HudsonBilling email verification error: ' . $exception->getMessage());
    hudson_redirect('/account/?verification_error=1');
}
