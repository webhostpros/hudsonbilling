<?php
declare(strict_types=1);

function hudson_paypal_config(): array
{
    $config=(array)(hudson_config('config')['paypal']??[]);
    if(empty($config['client_id'])||empty($config['client_secret']))throw new RuntimeException('PayPal checkout is temporarily unavailable.');
    return $config;
}

function hudson_paypal_request(string $method,string $path,?array $body=null,?string $requestId=null,?callable $transport=null): array
{
    if($transport)return $transport($method,$path,$body,$requestId);
    $config=hudson_paypal_config();$base=rtrim((string)$config['base_url'],'/');
    $curl=curl_init($base.'/v1/oauth2/token');curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'grant_type=client_credentials',CURLOPT_USERPWD=>$config['client_id'].':'.$config['client_secret'],CURLOPT_HTTPHEADER=>['Accept: application/json'],CURLOPT_TIMEOUT=>20]);$raw=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);$token=json_decode((string)$raw,true);if($status!==200||empty($token['access_token']))throw new RuntimeException('PayPal authentication failed.');
    $headers=['Authorization: Bearer '.$token['access_token'],'Content-Type: application/json','Accept: application/json'];if($requestId)$headers[]='PayPal-Request-Id: '.$requestId;if($path==='/v2/checkout/orders')$headers[]='Prefer: return=representation';$curl=curl_init($base.$path);curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_TIMEOUT=>30]);if($body!==null)curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($body,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));$raw=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);curl_close($curl);$decoded=json_decode((string)$raw,true);if($status<200||$status>=300)throw new RuntimeException('PayPal could not complete the request.');return is_array($decoded)?$decoded:[];
}

function hudson_paypal_order_create(int $orderId,int $userId,bool $saveMethod=true,string $fundingSource='paypal',?callable $transport=null): array
{
    $db=hudson_database();$q=$db->prepare("SELECT o.* FROM orders o WHERE o.id=? AND o.user_id=? AND o.payment_method IN('paypal','pay_later') AND o.status='pending_payment' LIMIT 1");$q->execute([$orderId,$userId]);$order=$q->fetch();if(!$order)throw new RuntimeException('That payment is no longer available.');$q=$db->prepare('SELECT GROUP_CONCAT(description ORDER BY id SEPARATOR ", ") FROM order_items WHERE order_id=?');$q->execute([$orderId]);
    $payload=['intent'=>'CAPTURE','purchase_units'=>[['reference_id'=>(string)$orderId,'invoice_id'=>(string)$order['order_number'],'custom_id'=>(string)$orderId,'description'=>substr((string)$q->fetchColumn(),0,127),'amount'=>['currency_code'=>(string)$order['currency'],'value'=>number_format((float)$order['total'],2,'.','')]]]];if($fundingSource==='paypal'){$source=['experience_context'=>['return_url'=>hudson_site_url('account/checkout.php?paypal_return=1'),'cancel_url'=>hudson_site_url('account/checkout.php?paypal_cancel=1')]];if($saveMethod)$source['attributes']=['vault'=>['store_in_vault'=>'ON_SUCCESS','usage_type'=>'MERCHANT']];$payload['payment_source']=['paypal'=>$source];}
    $paypal=hudson_paypal_request('POST','/v2/checkout/orders',$payload,hash('sha256','create|'.$orderId.'|'.$fundingSource.'|'.(int)$saveMethod.'|'.$order['total'].'|'.date('YmdH')),$transport);if(empty($paypal['id']))throw new RuntimeException('PayPal did not create the payment.');$db->prepare("INSERT INTO payment_transactions(order_id,provider,provider_order_id,transaction_type,status,amount,currency,raw_status)VALUES(?,'paypal',?,'order_created',?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),raw_status=VALUES(raw_status),updated_at=NOW()")->execute([$orderId,(string)$paypal['id'],strtolower((string)($paypal['status']??'created')),(float)$order['total'],(string)$order['currency'],(string)($paypal['status']??'CREATED')]);return $paypal;
}

function hudson_paypal_capture(string $paypalOrderId,int $userId,?callable $transport=null,?array $reply=null): array
{
    $db=hudson_database();$q=$db->prepare("SELECT o.* FROM orders o INNER JOIN payment_transactions t ON t.order_id=o.id WHERE t.provider_order_id=? AND o.user_id=? AND o.payment_method IN('paypal','pay_later') LIMIT 1");$q->execute([$paypalOrderId,$userId]);$order=$q->fetch();if(!$order)throw new RuntimeException('That PayPal payment was not found.');if(in_array($order['status'],['paid','pending_fulfillment','fulfilled'],true))return['order_id'=>(int)$order['id'],'status'=>'COMPLETED','duplicate'=>true];
    // A saved payment method is captured in one step, so its reply arrives already completed.
    $reply??=hudson_paypal_request('POST','/v2/checkout/orders/'.rawurlencode($paypalOrderId).'/capture',[],hash('sha256','capture|'.$paypalOrderId),$transport);$capture=$reply['purchase_units'][0]['payments']['captures'][0]??[];$captureId=(string)($capture['id']??'');$amount=(string)($capture['amount']['value']??'');$currency=(string)($capture['amount']['currency_code']??'');if(($capture['status']??'')!=='COMPLETED'||$captureId===''||$amount!==number_format((float)$order['total'],2,'.','')||$currency!==$order['currency'])throw new RuntimeException('PayPal did not confirm a completed payment for the correct total.');
    $db->beginTransaction();try{$lock=$db->prepare('SELECT status FROM orders WHERE id=? FOR UPDATE');$lock->execute([(int)$order['id']]);$from=(string)$lock->fetchColumn();if($payable=in_array($from,['pending_payment','failed'],true)){$db->prepare("UPDATE orders SET status='paid',payment_provider='paypal',payment_reference=?,paid_at=NOW() WHERE id=?")->execute([$captureId,(int)$order['id']]);$db->prepare("UPDATE order_items SET status='ready' WHERE order_id=?")->execute([(int)$order['id']]);$db->prepare("UPDATE domain_orders SET status='pending_admin_approval' WHERE order_id=? AND status='pending_payment'")->execute([(int)$order['id']]);$db->prepare("UPDATE domains d INNER JOIN domain_orders x ON x.domain_id=d.id SET d.payment_status='paid' WHERE x.order_id=?")->execute([(int)$order['id']]);$db->prepare("INSERT INTO order_history(order_id,previous_status,new_status,note)VALUES(?,?,'paid','PayPal payment confirmed')")->execute([(int)$order['id'],$from]);}$db->prepare("INSERT INTO payment_transactions(order_id,provider,provider_order_id,provider_capture_id,transaction_type,status,amount,currency,raw_status,processed_at)VALUES(?,'paypal',?,?,'capture','completed',?,?,?,NOW()) ON DUPLICATE KEY UPDATE status='completed',processed_at=NOW(),updated_at=NOW()")->execute([(int)$order['id'],$paypalOrderId,$captureId,(float)$amount,$currency,'COMPLETED']);hudson_paypal_store_vault((int)$order['user_id'],$reply);$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
    if($payable){hudson_order_notify_admin((int)$order['id'],'paypal_order_paid');hudson_order_payment_received((int)$order['id']);}
    elseif(!in_array($from,['paid','pending_fulfillment','fulfilled'],true))hudson_paypal_unexpected_payment((int)$order['id'],$captureId);
    return['order_id'=>(int)$order['id'],'status'=>'COMPLETED'];
}

/* Money arrived for an invoice that is no longer open. Only a person can decide what to do with it. */
function hudson_paypal_unexpected_payment(int $orderId,string $captureId): void
{
    hudson_domain_notify_admin('unexpected_payment','A closed invoice was paid','PayPal payment '.$captureId.' arrived for order #'.$orderId.', which is no longer open. Refund it in PayPal or contact the customer.',null,null,hudson_site_url(hudson_admin_url(['view'=>'orders'])));
}

/* A declined or expired payment leaves the invoice open, so the customer can simply try again. */
function hudson_paypal_payment_not_completed(string $paypalOrderId,string $type): void
{
    $db=hudson_database();$q=$db->prepare('SELECT order_id FROM payment_transactions WHERE provider_order_id=? LIMIT 1');$q->execute([$paypalOrderId]);$orderId=(int)$q->fetchColumn();if(!$orderId)return;
    $db->prepare('UPDATE orders SET failure_reason=?,updated_at=NOW() WHERE id=?')->execute([substr(str_replace('.',' ',ucwords(strtolower($type),'.')),0,500),$orderId]);
    if($type==='PAYMENT.CAPTURE.DECLINED')$db->prepare("UPDATE payment_transactions SET status='declined',raw_status='DECLINED',updated_at=NOW() WHERE provider_order_id=? AND transaction_type<>'capture'")->execute([$paypalOrderId]);
}

/* A full refund closes the order. A partial one is only noted, and the service carries on. */
function hudson_paypal_refund_received(array $resource,bool $reversed): void
{
    $db=hudson_database();$captureIds=[(string)($resource['supplementary_data']['related_ids']['capture_id']??'')];
    foreach((array)($resource['links']??[])as$link)if(preg_match('#/payments/captures/([A-Za-z0-9]+)$#',(string)($link['href']??''),$match))$captureIds[]=$match[1];
    $captureIds[]=(string)($resource['id']??'');$order=null;
    foreach(array_filter($captureIds)as$captureId){$q=$db->prepare("SELECT o.id,o.total,o.status FROM payment_transactions t INNER JOIN orders o ON o.id=t.order_id WHERE t.provider_capture_id=? LIMIT 1");$q->execute([$captureId]);if($order=$q->fetch())break;}
    if(!$order)return;$orderId=(int)$order['id'];$refunded=$resource['seller_payable_breakdown']['total_refunded_amount']['value']??$resource['amount']['value']??null;
    if(!$reversed&&$refunded!==null&&(float)$refunded<(float)$order['total']-0.001){$db->prepare('INSERT INTO order_history(order_id,previous_status,new_status,note)VALUES(?,?,?,?)')->execute([$orderId,(string)$order['status'],(string)$order['status'],'PayPal partial refund. Refunded so far: '.hudson_money((float)$refunded)]);return;}
    $db->prepare("UPDATE orders SET status='refunded',failure_reason=NULL WHERE id=? AND status IN('paid','pending_fulfillment','fulfilled')")->execute([$orderId]);
    $db->prepare("UPDATE service_orders SET status='cancelled' WHERE order_id=?")->execute([$orderId]);
}

function hudson_paypal_store_vault(int $userId,array $reply): void
{
    foreach(['paypal','card'] as$type){$source=$reply['payment_source'][$type]??null;if(!is_array($source))continue;$vault=$source['attributes']['vault']??[];$token=(string)($vault['id']??$vault['vault_id']??'');if($token==='')continue;hudson_database()->prepare("INSERT INTO payment_methods(user_id,provider,provider_customer_id,vault_token,method_type,brand,last_four,expires_at,status,is_default)VALUES(?,'paypal',?,?,?,?,?,?,'active',1) ON DUPLICATE KEY UPDATE status='active',is_default=1,updated_at=NOW()")->execute([$userId,$source['email_address']??null,$token,$type,$type==='card'?($source['brand']??'Card'):null,$type==='card'?($source['last_digits']??null):null,$type==='card'?($source['expiry']??null):null]);}
}

function hudson_paypal_verify_webhook(array $headers,array $event,?callable $transport=null): bool
{
    $config=hudson_paypal_config();if(empty($config['webhook_id']))throw new RuntimeException('PayPal Webhook ID is not configured.');$map=['transmission_id'=>'paypal-transmission-id','transmission_time'=>'paypal-transmission-time','cert_url'=>'paypal-cert-url','auth_algo'=>'paypal-auth-algo','transmission_sig'=>'paypal-transmission-sig'];$body=['webhook_id'=>$config['webhook_id'],'webhook_event'=>$event];foreach($map as$key=>$header){if(empty($headers[$header]))return false;$body[$key]=$headers[$header];}$reply=hudson_paypal_request('POST','/v1/notifications/verify-webhook-signature',$body,null,$transport);return($reply['verification_status']??'')==='SUCCESS';
}

function hudson_paypal_webhook_process(array $event): void
{
    $id=(string)($event['id']??'');$type=(string)($event['event_type']??'');
    if($id===''||$type==='')throw new InvalidArgumentException('Invalid webhook event.');
    $db=hudson_database();
    try{$db->prepare("INSERT INTO paypal_webhook_events(event_id,event_type,status,payload_hash,received_at)VALUES(?,?,'processing',?,NOW())")->execute([$id,$type,hash('sha256',json_encode($event))]);}
    catch(PDOException $e){
        if((string)$e->getCode()!=='23000')throw $e;
        // PayPal repeats an event until it succeeds: skip finished ones, retry ones that failed here.
        $retry=$db->prepare("UPDATE paypal_webhook_events SET status='processing',error_message=NULL,received_at=NOW() WHERE event_id=? AND (status='failed' OR (status='processing' AND received_at<DATE_SUB(NOW(),INTERVAL 10 MINUTE)))");$retry->execute([$id]);if($retry->rowCount()!==1)return;$again=true;
    }
    $resource=(array)($event['resource']??[]);
    $notifyOrderId=0;$finishOrderId=0;try{
        if($type==='PAYMENT.CAPTURE.COMPLETED'){
            $paypalOrderId=(string)($resource['supplementary_data']['related_ids']['order_id']??'');$captureId=(string)($resource['id']??'');$amount=(string)($resource['amount']['value']??'');$currency=(string)($resource['amount']['currency_code']??'');
            $q=$db->prepare("SELECT o.* FROM orders o INNER JOIN payment_transactions t ON t.order_id=o.id AND t.provider_order_id=? WHERE o.payment_method IN('paypal','pay_later') LIMIT 1");$q->execute([$paypalOrderId]);$order=$q->fetch();
            // Our own order number travels with the payment, in case the site stopped before saving PayPal's.
            if(!$order&&ctype_digit((string)($resource['custom_id']??''))){$q=$db->prepare("SELECT * FROM orders WHERE id=? AND order_number=? LIMIT 1");$q->execute([(int)$resource['custom_id'],(string)($resource['invoice_id']??'')]);$order=$q->fetch();}
            if($order&&$captureId!==''&&$amount===number_format((float)$order['total'],2,'.','')&&$currency===$order['currency']){
                $paidUpdate=$db->prepare("UPDATE orders SET status='paid',payment_provider='paypal',payment_reference=?,paid_at=COALESCE(paid_at,NOW()) WHERE id=? AND status IN('pending_payment','failed')");$paidUpdate->execute([$captureId,(int)$order['id']]);if($paidUpdate->rowCount()>0)$notifyOrderId=$finishOrderId=(int)$order['id'];elseif(!empty($again))$finishOrderId=(int)$order['id'];
                if(in_array((string)$order['status'],['draft','cancelled','refunded'],true)){$q=$db->prepare('SELECT 1 FROM payment_transactions WHERE provider_capture_id=? LIMIT 1');$q->execute([$captureId]);if(!$q->fetchColumn())hudson_paypal_unexpected_payment((int)$order['id'],$captureId);}
                $db->prepare("UPDATE order_items SET status='ready' WHERE order_id=? AND status='pending'")->execute([(int)$order['id']]);
                $db->prepare("UPDATE domain_orders SET status='pending_admin_approval' WHERE order_id=? AND status='pending_payment'")->execute([(int)$order['id']]);
                $db->prepare("UPDATE domains d INNER JOIN domain_orders x ON x.domain_id=d.id SET d.payment_status='paid' WHERE x.order_id=?")->execute([(int)$order['id']]);
                $db->prepare("INSERT INTO payment_transactions(order_id,provider,provider_order_id,provider_capture_id,transaction_type,status,amount,currency,raw_status,processed_at)VALUES(?,'paypal',?,?,'capture','completed',?,?,'COMPLETED',NOW()) ON DUPLICATE KEY UPDATE status='completed',processed_at=NOW()")->execute([(int)$order['id'],$paypalOrderId,$captureId,(float)$amount,$currency]);
            }
        }
        if(in_array($type,['PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED'],true))hudson_paypal_refund_received($resource,$type==='PAYMENT.CAPTURE.REVERSED');
        if(in_array($type,['PAYMENT.CAPTURE.DECLINED','PAYMENT.CAPTURE.PENDING','PAYMENT.REFUND.PENDING','PAYMENT.REFUND.FAILED','CHECKOUT.PAYMENT-APPROVAL.REVERSED'],true))hudson_paypal_payment_not_completed((string)($resource['supplementary_data']['related_ids']['order_id']??$resource['id']??''),$type);
        if(str_starts_with($type,'CUSTOMER.DISPUTE.'))$db->prepare("INSERT INTO payment_alerts(provider,event_id,alert_type,status,resource_id,details)VALUES('paypal',?,'dispute',?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status),details=VALUES(details)")->execute([$id,(string)($resource['status']??'open'),(string)($resource['dispute_id']??$resource['id']??''),'Administrator review required. No service action was taken.']);
        if(str_starts_with($type,'VAULT.PAYMENT-TOKEN.')&&!empty($resource['id']))$db->prepare('UPDATE payment_methods SET status=? WHERE vault_token=?')->execute([$type==='VAULT.PAYMENT-TOKEN.CREATED'?'active':'removed',(string)$resource['id']]);
        $known=['PAYMENT.CAPTURE.COMPLETED','PAYMENT.CAPTURE.DECLINED','PAYMENT.CAPTURE.PENDING','PAYMENT.CAPTURE.REFUNDED','PAYMENT.CAPTURE.REVERSED','PAYMENT.REFUND.PENDING','PAYMENT.REFUND.FAILED','CHECKOUT.PAYMENT-APPROVAL.REVERSED','CUSTOMER.DISPUTE.CREATED','CUSTOMER.DISPUTE.UPDATED','CUSTOMER.DISPUTE.RESOLVED','VAULT.PAYMENT-TOKEN.CREATED','VAULT.PAYMENT-TOKEN.DELETED','VAULT.PAYMENT-TOKEN.DELETION-INITIATED'];if(!in_array($type,$known,true))error_log('HudsonBilling PayPal unknown webhook event: '.preg_replace('/[^A-Z0-9._-]/','',$type));
        $db->prepare("UPDATE paypal_webhook_events SET status='processed',processed_at=NOW() WHERE event_id=?")->execute([$id]);if($notifyOrderId>0)hudson_order_notify_admin($notifyOrderId,'paypal_order_paid');if($finishOrderId>0)hudson_order_payment_received($finishOrderId);
    }catch(Throwable $e){$db->prepare("UPDATE paypal_webhook_events SET status='failed',error_message=? WHERE event_id=?")->execute([substr($e->getMessage(),0,500),$id]);throw $e;}
}

function hudson_paypal_refund(int $orderId,?float $amount=null,?callable $transport=null): array
{
    $db=hudson_database();$q=$db->prepare("SELECT o.*,t.provider_capture_id FROM orders o INNER JOIN payment_transactions t ON t.order_id=o.id AND t.transaction_type='capture' WHERE o.id=? AND o.payment_method IN('paypal','pay_later') LIMIT 1");$q->execute([$orderId]);$order=$q->fetch();if(!$order||empty($order['provider_capture_id']))throw new RuntimeException('A completed PayPal capture was not found.');$amount=$amount??(float)$order['total'];if($amount<=0||$amount>(float)$order['total'])throw new InvalidArgumentException('Enter a valid refund amount.');$payload=['amount'=>['value'=>number_format($amount,2,'.',''),'currency_code'=>(string)$order['currency']]];$reply=hudson_paypal_request('POST','/v2/payments/captures/'.rawurlencode((string)$order['provider_capture_id']).'/refund',$payload,hash('sha256','refund|'.$orderId.'|'.number_format($amount,2,'.','')),$transport);if(empty($reply['id'])||!in_array($reply['status']??'',['COMPLETED','PENDING'],true))throw new RuntimeException('PayPal did not accept the refund.');$q=$db->prepare("SELECT 1 FROM payment_transactions WHERE provider='paypal' AND provider_refund_id=?");$q->execute([(string)$reply['id']]);if($q->fetchColumn())throw new RuntimeException('That refund was already sent.');$db->prepare("INSERT INTO payment_transactions(order_id,provider,provider_refund_id,transaction_type,status,amount,currency,raw_status,processed_at)VALUES(?,'paypal',?,'refund',?,?,?,?,NOW())")->execute([$orderId,(string)$reply['id'],strtolower((string)$reply['status']),$amount,(string)$order['currency'],(string)$reply['status']]);if($reply['status']==='COMPLETED'&&abs($amount-(float)$order['total'])<0.001)$db->prepare("UPDATE orders SET status='refunded',updated_at=NOW() WHERE id=?")->execute([$orderId]);return $reply;
}

function hudson_paypal_methods_for_user(int $userId): array
{
    $q=hudson_database()->prepare("SELECT id,method_type,brand,last_four,expires_at,is_default FROM payment_methods WHERE user_id=? AND provider='paypal' AND status='active' ORDER BY is_default DESC,updated_at DESC");$q->execute([$userId]);return $q->fetchAll();
}

function hudson_paypal_method_remove(int $userId,int $methodId,?callable $transport=null): void
{
    $q=hudson_database()->prepare("SELECT vault_token FROM payment_methods WHERE id=? AND user_id=? AND provider='paypal' AND status='active' LIMIT 1");$q->execute([$methodId,$userId]);$token=(string)$q->fetchColumn();if($token==='')throw new RuntimeException('That saved payment method was not found.');hudson_paypal_request('DELETE','/v3/vault/payment-tokens/'.rawurlencode($token),null,hash('sha256','delete-vault|'.$token),$transport);hudson_database()->prepare("UPDATE payment_methods SET status='removed',is_default=0,updated_at=NOW() WHERE id=? AND user_id=?")->execute([$methodId,$userId]);
}

function hudson_paypal_charge_vaulted(int $orderId,int $paymentMethodId,?callable $transport=null): array
{
    $db=hudson_database();$q=$db->prepare("SELECT o.*,m.vault_token,m.method_type FROM orders o INNER JOIN payment_methods m ON m.id=? AND m.user_id=o.user_id AND m.status='active' WHERE o.id=? AND o.status='pending_payment' LIMIT 1");$q->execute([$paymentMethodId,$orderId]);$row=$q->fetch();if(!$row)throw new RuntimeException('The saved payment method or renewal invoice is unavailable.');$payload=['intent'=>'CAPTURE','purchase_units'=>[['reference_id'=>(string)$orderId,'invoice_id'=>(string)$row['order_number'],'custom_id'=>(string)$orderId,'amount'=>['currency_code'=>$row['currency'],'value'=>number_format((float)$row['total'],2,'.','')]]],'payment_source'=>[$row['method_type']=>['vault_id'=>$row['vault_token']]]];$created=hudson_paypal_request('POST','/v2/checkout/orders',$payload,hash('sha256','renewal-create|'.$orderId.'|'.date('Y-m-d')),$transport);if(empty($created['id']))throw new RuntimeException('PayPal did not create the renewal payment.');$db->prepare("INSERT INTO payment_transactions(order_id,provider,provider_order_id,transaction_type,status,amount,currency,raw_status)VALUES(?,'paypal',?,'renewal',?,?,?,?)")->execute([$orderId,$created['id'],strtolower((string)($created['status']??'created')),(float)$row['total'],$row['currency'],(string)($created['status']??'CREATED')]);return hudson_paypal_capture((string)$created['id'],(int)$row['user_id'],$transport,($created['status']??'')==='COMPLETED'?$created:null);
}
