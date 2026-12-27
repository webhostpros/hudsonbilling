<?php
declare(strict_types=1);
require dirname(__DIR__,4).'/app/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
try{if($_SERVER['REQUEST_METHOD']!=='POST'||!hudson_verify_csrf())throw new RuntimeException('Your session expired.');$user=hudson_current_user();if(!$user)throw new RuntimeException('Sign in to continue.');$input=json_decode((string)file_get_contents('php://input'),true);$result=hudson_paypal_capture((string)($input['order_id']??''),(int)$user['id']);
// Only a checkout payment empties the cart; paying an older invoice from Billing leaves it alone.
if((int)($result['order_id']??0)===(int)($_SESSION['paypal_pending_order_id']??0)){unset($_SESSION['paypal_pending_order_id']);hudson_cart_clear();}echo json_encode($result,JSON_THROW_ON_ERROR);}catch(Throwable $e){error_log('HudsonBilling PayPal capture error: '.$e->getMessage());http_response_code(422);echo json_encode(['error'=>$e instanceof RuntimeException?$e->getMessage():'PayPal could not complete the payment.']);}
