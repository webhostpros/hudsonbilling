<?php
declare(strict_types=1);

function hudson_order_number(): string { return (hudson_setting('order_prefix')?:'HB').'-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(3))); }
function hudson_order_items_validate(array $items): array
{
    if(!$items)throw new InvalidArgumentException('An order needs at least one item.');$allowed=['hosting','vps','other','domain_registration','domain_transfer','domain_renewal','domain_privacy','addon','custom_invoice'];$clean=[];
    foreach($items as$item){$type=(string)($item['product_type']??'');$description=trim((string)($item['description']??''));$quantity=filter_var($item['quantity']??1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);$unit=round((float)($item['unit_price']??-1),2);if(!in_array($type,$allowed,true)||$description===''||$quantity===false||$unit<0)throw new InvalidArgumentException('One or more order items are invalid.');$clean[]=['product_type'=>$type,'product_reference'=>trim((string)($item['product_reference']??''))?:null,'description'=>substr($description,0,190),'quantity'=>(int)$quantity,'unit_price'=>$unit,'line_total'=>round($unit*(int)$quantity,2)];}return$clean;
}
function hudson_order_totals(array $items): array { $items=hudson_order_items_validate($items);$subtotal=round(array_sum(array_column($items,'line_total')),2);return['items'=>$items,'subtotal'=>$subtotal,'total'=>$subtotal,'currency'=>hudson_currency()]; }
function hudson_order_transition_allowed(string $from,string $to): bool
{
    $map=['draft'=>['pending_payment','pending_admin_approval','cancelled'],'pending_payment'=>['paid','failed','cancelled'],'pending_admin_approval'=>['paid','cancelled'],'paid'=>['pending_fulfillment','refunded'],'pending_fulfillment'=>['fulfilled','failed','refunded'],'failed'=>['pending_payment','cancelled'],'fulfilled'=>['refunded'],'cancelled'=>[],'refunded'=>[]];return in_array($to,$map[$from]??[],true);
}
function hudson_order_create(int $userId,array $items,string $status='pending_payment',string $paymentMethod='pay_later'): int
{
    $db=hudson_database();$role=$db->prepare('SELECT role FROM users WHERE id=? LIMIT 1');$role->execute([$userId]);if($role->fetchColumn()!=='customer')throw new RuntimeException('Service plans can only belong to customer accounts.');
    if(!in_array($status,['draft','pending_payment','pending_admin_approval','paid'],true)||!in_array($paymentMethod,['pay_later','paypal'],true))throw new InvalidArgumentException('Invalid starting order status.');$totals=hudson_order_totals($items);$own=!$db->inTransaction();if($own)$db->beginTransaction();try{$number=hudson_order_number();$q=$db->prepare('INSERT INTO orders(order_number,user_id,status,currency,subtotal,total,payment_method)VALUES(?,?,?,?,?,?,?)');$q->execute([$number,$userId,$status,$totals['currency'],$totals['subtotal'],$totals['total'],$paymentMethod]);$orderId=(int)$db->lastInsertId();if(abs((float)$totals['total'])<0.0001)$db->prepare("UPDATE orders SET paid_at=NOW(),payment_provider='free',payment_reference=? WHERE id=?")->execute(['FREE-'.$orderId,$orderId]);$insert=$db->prepare('INSERT INTO order_items(order_id,product_type,product_reference,description,quantity,unit_price,line_total,status)VALUES(?,?,?,?,?,?,?,?)');foreach($totals['items']as$item)$insert->execute([$orderId,$item['product_type'],$item['product_reference'],$item['description'],$item['quantity'],$item['unit_price'],$item['line_total'],$status==='paid'?'ready':'pending']);if($own)$db->commit();return$orderId;}catch(Throwable$e){if($own&&$db->inTransaction())$db->rollBack();throw$e;}
}
function hudson_domain_order_connect(int $orderId,int $domainOrderId): void { hudson_database()->prepare('UPDATE domain_orders SET order_id=? WHERE id=? AND order_id IS NULL')->execute([$orderId,$domainOrderId]); }
function hudson_orders_for_user(int $userId): array { $q=hudson_database()->prepare('SELECT o.*,COUNT(i.id) item_count,GROUP_CONCAT(i.description ORDER BY i.id SEPARATOR ", ") item_descriptions FROM orders o LEFT JOIN order_items i ON i.order_id=o.id WHERE o.user_id=? AND o.removed_at IS NULL GROUP BY o.id ORDER BY o.created_at DESC');$q->execute([$userId]);return$q->fetchAll(); }
function hudson_billing_records_for_user(int $userId): array
{
    $sql="SELECT o.*,COUNT(DISTINCT i.id) item_count,GROUP_CONCAT(DISTINCT i.description ORDER BY i.id SEPARATOR ', ') item_descriptions,
        MIN(sp.name) service_name,MIN(so.billing_term_months) billing_term_months,
        COALESCE(NULLIF(MIN(so.requested_domain),''),NULLIF(MIN(so.requested_hostname),''),MIN(d.domain_name)) service_identifier,
        GROUP_CONCAT(DISTINCT COALESCE(so.status,d.registration_status) ORDER BY COALESCE(so.status,d.registration_status) SEPARATOR ',') service_statuses
      FROM orders o
      LEFT JOIN order_items i ON i.order_id=o.id
      LEFT JOIN service_orders so ON so.order_id=o.id
      LEFT JOIN service_plans sp ON sp.id=so.service_plan_id
      LEFT JOIN domain_orders dx ON dx.order_id=o.id
      LEFT JOIN domains d ON d.id=dx.domain_id
      WHERE o.user_id=? AND o.removed_at IS NULL AND o.status<>'draft'
      GROUP BY o.id ORDER BY COALESCE(o.invoice_date,DATE(o.created_at)) DESC,o.id DESC";
    $q=hudson_database()->prepare($sql);$q->execute([$userId]);return$q->fetchAll();
}
function hudson_billing_record_for_user(int $userId,int $orderId): ?array
{
    foreach(hudson_billing_records_for_user($userId)as$row)if((int)$row['id']===$orderId){$q=hudson_database()->prepare('SELECT * FROM order_items WHERE order_id=? ORDER BY id');$q->execute([$orderId]);$row['items']=$q->fetchAll();return$row;}return null;
}
function hudson_upcoming_service_charges_for_user(int $userId,int $days=30): array
{
    $q=hudson_database()->prepare("SELECT so.*,sp.name,sp.billing_mode,sp.monthly_price,sp.annual_price,sp.two_year_price,sp.three_year_price,sp.four_year_price,sp.five_year_price
      FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id
      WHERE so.user_id=? AND so.status='active' AND sp.billing_mode='recurring' AND so.next_due_date IS NOT NULL AND so.next_due_date<=DATE_ADD(CURDATE(),INTERVAL ? DAY) AND NOT EXISTS(
        SELECT 1 FROM invoice_product_links l INNER JOIN orders o ON o.id=l.order_id
        WHERE l.product_type='service' AND l.product_id=so.id AND o.removed_at IS NULL
          AND o.status NOT IN('paid','pending_fulfillment','fulfilled','cancelled','refunded')
      ) ORDER BY so.next_due_date,so.id");
    $q->execute([$userId,$days]);$charges=[];
    foreach($q->fetchAll()as$row){$row['next_invoice_date']=(string)$row['next_due_date'];$row['amount']=array_sum(array_column(hudson_renewal_lines($row),'price'));if($row['amount']>=0.01)$charges[]=$row;}
    return$charges;
}
function hudson_pending_order_condition(string $alias='o'): string
{
    return $alias.".removed_at IS NULL AND ".$alias.".status IN ('pending_payment','pending_admin_approval','paid','pending_fulfillment')";
}
function hudson_pending_order_count(): int
{
    return (int)hudson_database()->query('SELECT COUNT(*) FROM orders o JOIN users u ON u.id=o.user_id WHERE '.hudson_pending_order_condition())->fetchColumn();
}
function hudson_order_payment_is_satisfied(array $order): bool
{
    return abs((float)$order['total'])<0.0001||!empty($order['paid_at'])||in_array((string)$order['status'],['paid','pending_fulfillment','fulfilled'],true);
}
function hudson_order_payment_label(array $order): string
{
    return abs((float)$order['total'])<0.0001?'Free':(hudson_order_payment_is_satisfied($order)?'Paid':'Unpaid');
}
function hudson_order_payment_method_label(array $order): string
{
    if(abs((float)$order['total'])<0.0001)return 'Free';
    $provider=strtolower(trim((string)($order['payment_provider']??'')));
    $method=strtolower(trim((string)($order['payment_method']??'')));
    $labels=['free'=>'Free','card'=>'Card','credit_card'=>'Card','debit_card'=>'Card','stripe'=>'Card','paypal'=>'PayPal','pay_later'=>'PayLater','paylater'=>'PayLater','venmo'=>'Venmo','manual'=>'Manual','bank_transfer'=>'Bank transfer'];
    return $labels[$provider]??$labels[$method]??'Unknown';
}
function hudson_orders_for_admin(bool $pendingOnly=false): array { $where=$pendingOnly?' AND '.hudson_pending_order_condition('o'):'';return hudson_database()->query('SELECT o.*,u.customer_number,u.first_name,u.last_name,u.email,u.email_verified_at,EXISTS(SELECT 1 FROM sms_signup_verifications s WHERE s.user_id=u.id AND s.phone COLLATE utf8mb4_unicode_ci=u.phone COLLATE utf8mb4_unicode_ci AND s.revoked_at IS NULL AND s.verified_at IS NOT NULL) AS text_verified,EXISTS(SELECT 1 FROM service_orders so WHERE so.order_id=o.id) AS has_service_plan,(SELECT COUNT(*) FROM service_orders cs JOIN orders co ON co.id=cs.order_id WHERE cs.user_id=u.id AND co.removed_at IS NULL AND cs.status="active") AS active_service_count,(SELECT COUNT(*) FROM service_orders cs JOIN orders co ON co.id=cs.order_id WHERE cs.user_id=u.id AND co.removed_at IS NULL AND cs.status<>"active") AS inactive_service_count,COUNT(i.id) item_count,GROUP_CONCAT(i.description ORDER BY i.id SEPARATOR ", ") item_descriptions FROM orders o INNER JOIN users u ON u.id=o.user_id LEFT JOIN order_items i ON i.order_id=o.id WHERE o.removed_at IS NULL'.$where.' GROUP BY o.id ORDER BY o.created_at DESC'.($pendingOnly?'':' LIMIT 500'))->fetchAll(); }
function hudson_order_notify_admin(int $orderId,string $event='new_order'): bool
{
    $db=hudson_database();$q=$db->prepare('SELECT o.*,u.first_name,u.last_name,u.email FROM orders o INNER JOIN users u ON u.id=o.user_id WHERE o.id=? LIMIT 1');$q->execute([$orderId]);$order=$q->fetch();if(!$order)return false;
    $q=$db->prepare('SELECT description FROM order_items WHERE order_id=? ORDER BY id');$q->execute([$orderId]);$items=array_values(array_filter(array_map(static fn($row)=>trim((string)$row['description']),$q->fetchAll())));
    $q=$db->prepare('SELECT sp.name,so.billing_term_months,so.requested_domain FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id WHERE so.order_id=? ORDER BY so.id');$q->execute([$orderId]);$services=$q->fetchAll();
    $parts=['Order '.(string)$order['order_number'],'Customer: '.trim((string)$order['first_name'].' '.(string)$order['last_name']).' ('.(string)$order['email'].')','Products: '.($items?implode('; ',$items):'No line items'),'Payment: '.ucwords(str_replace('_',' ',(string)$order['payment_method'])),'Payment status: '.hudson_order_payment_label($order),'Order status: '.ucwords(str_replace('_',' ',(string)$order['status'])),'Total: '.hudson_money($order['total']).' '.(string)$order['currency']];
    foreach($services as$service){$detail=(string)$service['name'].' · '.(hudson_billing_terms()[(int)$service['billing_term_months']]??((int)$service['billing_term_months'].' months'));if(!empty($service['requested_domain']))$detail.=' · Domain: '.$service['requested_domain'];$parts[]='Service: '.$detail;}
    return function_exists('hudson_domain_notify_admin')?hudson_domain_notify_admin($event,'New order: '.(string)$order['order_number'],implode(' | ',$parts),null,(int)$order['user_id'],hudson_site_url(hudson_admin_url(['view'=>'orders']))):false;
}
// Only the deliberate administrator activation path can override verification.
function hudson_order_require_activation_admin(int $adminId): void
{
    $q=hudson_database()->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' LIMIT 1");
    $q->execute([$adminId]);
    if(!$q->fetchColumn())throw new RuntimeException('An active administrator is required to activate an order.');
}
function hudson_order_update_status(int $orderId,string $status,int $adminId,?string $paymentReference=null,int $activationAdminId=0): void
{
    if($activationAdminId>0){if($activationAdminId!==$adminId)throw new RuntimeException('Invalid activation administrator.');hudson_order_require_activation_admin($activationAdminId);}
    if($activationAdminId===0&&in_array($status,['pending_fulfillment','fulfilled'],true)){$q=hudson_database()->prepare('SELECT u.* FROM users u JOIN orders o ON o.user_id=u.id WHERE o.id=?');$q->execute([$orderId]);$customer=$q->fetch();if(!$customer||!in_array($customer['status'],['pending','active'],true)||!hudson_service_is_verified($customer))throw new RuntimeException('The customer must finish verification before activation.');}
    $paymentReference=trim((string)$paymentReference);
    $db=hudson_database();$db->beginTransaction();
    try{
        $q=$db->prepare('SELECT status,payment_reference FROM orders WHERE id=? FOR UPDATE');$q->execute([$orderId]);$current=$q->fetch();$from=(string)($current['status']??'');$paymentReference=$paymentReference!==''?$paymentReference:trim((string)($current['payment_reference']??''));
        if($from===''||!hudson_order_transition_allowed($from,$status))throw new RuntimeException('That order status change is not allowed.');
        if($status==='paid'&&$paymentReference==='')throw new RuntimeException('Enter the payment reference (for example a PayPal transaction ID or check number) before marking this order paid.');
        $db->prepare('UPDATE orders SET status=?,updated_at=NOW(),paid_at=IF(?="paid",NOW(),paid_at),fulfilled_at=IF(?="fulfilled",NOW(),fulfilled_at),payment_provider=IF(?="paid",IF(total=0,"free",IF(payment_method="pay_later","pay_later","manual")),payment_provider),payment_reference=IF(?="paid",?,payment_reference) WHERE id=?')->execute([$status,$status,$status,$status,$status,$paymentReference,$orderId]);
        if($status==='paid'){$db->prepare("UPDATE order_items SET status='ready' WHERE order_id=?")->execute([$orderId]);$db->prepare("UPDATE domain_orders SET status='pending_admin_approval' WHERE order_id=? AND status IN('quoted','pending_payment')")->execute([$orderId]);$db->prepare("UPDATE domains d INNER JOIN domain_orders o ON o.domain_id=d.id SET d.payment_status='paid' WHERE o.order_id=?")->execute([$orderId]);$db->prepare("UPDATE service_order_addons SET status='pending_admin_approval' WHERE order_id=? AND status='pending_payment'")->execute([$orderId]);}
        elseif($status==='pending_fulfillment'){$db->prepare("UPDATE service_orders SET status='pending_fulfillment' WHERE order_id=? AND status='pending_admin_approval'")->execute([$orderId]);}
        elseif($status==='fulfilled'){$db->prepare("UPDATE order_items SET status='fulfilled' WHERE order_id=?")->execute([$orderId]);$db->prepare("UPDATE service_orders SET status='active' WHERE order_id=?")->execute([$orderId]);hudson_renewal_start_order($orderId);$db->prepare("UPDATE service_order_addons SET status='active' WHERE order_id=?")->execute([$orderId]);}
        elseif(in_array($status,['failed','cancelled','refunded'],true)){$db->prepare("UPDATE order_items SET status=? WHERE order_id=?")->execute([$status==='failed'?'failed':'cancelled',$orderId]);$db->prepare("UPDATE service_order_addons SET status='cancelled' WHERE order_id=?")->execute([$orderId]);if(in_array($status,['cancelled','refunded'],true)){$db->prepare("UPDATE service_orders SET status='cancelled' WHERE order_id=?")->execute([$orderId]);$db->prepare("UPDATE hosting_accounts h INNER JOIN service_orders so ON so.id=h.service_order_id SET h.status='cancelled' WHERE so.order_id=?")->execute([$orderId]);$db->prepare("UPDATE vps_services v INNER JOIN service_orders so ON so.id=v.service_order_id SET v.status='cancelled' WHERE so.order_id=?")->execute([$orderId]);}}
        $db->prepare('INSERT INTO order_history(order_id,actor_user_id,previous_status,new_status,note)VALUES(?,?,?,?,?)')->execute([$orderId,$adminId,$from,$status,'Administrator status update']);$db->commit();if($status==='paid')hudson_invoice_payment_settled($orderId);if(in_array($status,['cancelled','refunded'],true))hudson_renewal_waive($orderId);if(function_exists('hudson_domain_notify_admin'))hudson_domain_notify_admin('order_status_changed','Order status changed','Order #'.$orderId.' changed from '.str_replace('_',' ',$from).' to '.str_replace('_',' ',$status).'.',null,$adminId);
    }catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}
}

/* One activation at a time per order, so a double click can never create two accounts. */
function hudson_order_activate(int $orderId,int $adminId): void
{
    hudson_order_require_activation_admin($adminId);
    hudson_with_lock('order_'.$orderId,60,static fn()=>hudson_order_activate_now($orderId,$adminId));
}

function hudson_order_activate_now(int $orderId,int $adminId): void
{
    $db=hudson_database();$q=$db->prepare('SELECT o.user_id,o.status,o.total,o.paid_at,o.payment_reference,u.phone,u.email_verified_at,u.status AS customer_status FROM orders o INNER JOIN users u ON u.id=o.user_id WHERE o.id=? AND o.removed_at IS NULL LIMIT 1');$q->execute([$orderId]);$order=$q->fetch();
    if(!$order||!in_array((string)$order['status'],['pending_payment','pending_admin_approval','paid','pending_fulfillment'],true))throw new RuntimeException('That order is not awaiting activation.');
    // An unpaid order is never marked paid by activation alone. Record a real payment (with its reference) first, or wait for the customer to pay.
    if(in_array((string)$order['status'],['pending_payment','pending_admin_approval'],true)&&abs((float)$order['total'])>=0.0001&&empty($order['paid_at'])&&trim((string)($order['payment_reference']??''))==='')throw new RuntimeException('This order is unpaid. Wait for the customer to pay it in Billing, or record the payment with its reference before activating.');
    if(in_array((string)$order['status'],['pending_payment','pending_admin_approval'],true)){hudson_order_update_status($orderId,'paid',$adminId,abs((float)$order['total'])<0.0001?'FREE-'.$orderId:(string)($order['payment_reference']?:'ADMIN-'.$orderId),$adminId);$q=$db->prepare('SELECT status FROM orders WHERE id=?');$q->execute([$orderId]);$order['status']=(string)$q->fetchColumn();if($order['status']==='fulfilled')return;}
    if($order['status']==='paid'){hudson_order_update_status($orderId,'pending_fulfillment',$adminId,null,$adminId);$order['status']='pending_fulfillment';}
    hudson_hosting_provision_order($orderId,$adminId);
        if(hudson_vps_is_automated()){
        $q=$db->prepare('SELECT v.id FROM vps_services v INNER JOIN service_orders so ON so.id=v.service_order_id WHERE so.order_id=? AND v.virtualizor_vps_id IS NULL ORDER BY v.id');$q->execute([$orderId]);$pendingVps=$q->fetchAll();
        foreach($pendingVps as$vps)hudson_vps_deploy((int)$vps['id'],$adminId,$adminId);
        if($pendingVps)$db->prepare("UPDATE orders SET status='pending_fulfillment',fulfilled_at=NULL WHERE id=? AND status='fulfilled'")->execute([$orderId]);
        }
    $q=$db->prepare('SELECT status FROM orders WHERE id=?');$q->execute([$orderId]);$current=(string)$q->fetchColumn();
    if($current==='pending_fulfillment')hudson_order_update_status($orderId,'fulfilled',$adminId,null,$adminId);
    elseif($current==='fulfilled')$db->prepare("UPDATE order_items SET status='fulfilled' WHERE order_id=?")->execute([$orderId]);
    else throw new RuntimeException('The order could not be finalized after provisioning.');
    $db->prepare("UPDATE users SET status='active' WHERE id=? AND role='customer'")->execute([(int)$order['user_id']]);
    $db->prepare("INSERT INTO order_history(order_id,actor_user_id,previous_status,new_status,note)VALUES(?,?,'pending_fulfillment','fulfilled','Activated by an administrator')")->execute([$orderId,$adminId]);
}
