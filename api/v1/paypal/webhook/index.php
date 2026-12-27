<?php
declare(strict_types=1);
require dirname(__DIR__,4).'/app/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
if($_SERVER['REQUEST_METHOD']!=='POST'){http_response_code(405);echo'{"error":"method_not_allowed"}';exit;}
$event=json_decode((string)file_get_contents('php://input'),true);$headers=[];foreach(getallheaders() as$key=>$value)$headers[strtolower($key)]=$value;
try{if(!is_array($event)||!hudson_paypal_verify_webhook($headers,$event)){http_response_code(400);echo'{"error":"invalid_signature"}';exit;}hudson_paypal_webhook_process($event);http_response_code(204);}catch(Throwable $e){error_log('HudsonBilling PayPal webhook error: '.$e->getMessage());http_response_code(500);echo'{"error":"webhook_failed"}';}
