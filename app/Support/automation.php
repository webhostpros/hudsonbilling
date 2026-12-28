<?php
declare(strict_types=1);

require_once __DIR__.'/automation_email.php';

function hudson_automation_options(): array
{
    return [
        'run_monitors'=>['Run all system checks','Runs the same application, server, website, mail, storage, and connected-service checks shown on Monitors.'],
        'create_renewal_invoices'=>['Create renewal invoices','Creates and emails the next invoice before a service is due, using the lead time in Settings.'],
        'charge_saved_methods'=>['Charge saved payment methods','Charges saved PayPal methods for due renewals. Only runs when it is also turned on in Settings.'],
        'refresh_overdue_invoices'=>['Update overdue invoices and linked services','Suspends services that stay unpaid past the grace period in Settings and restores them once paid.'],
        'send_invoice_reminders'=>['Send billing due reminders','Sends one reminder seven days before, on the due date, and after an invoice becomes overdue.'],
        'send_domain_reminders'=>['Send domain renewal reminders','Sends reminders 30, 14, and 7 days before the recorded domain expiration date.'],
        'sync_hosting_status'=>['Synchronize hosting account status','Reads connected HudsonPanel account status and updates local records.'],
        'test_provider_apis'=>['Test configured provider APIs','Runs safe read-only provider checks through the monitor system.'],
        'audit_billing_readiness'=>['Check billing and renewal readiness','Reviews upcoming invoice due dates, domain expirations, and saved payment-method coverage without charging customers.'],
        'cleanup_expired_records'=>['Clean expired verification records','Removes expired email verification and transient security records when those tables are available.'],
        'close_inactive_tickets'=>['Close inactive answered tickets','Closes answered tickets after the support-system waiting period and emails the customer.'],
        'send_admin_summary'=>['Email nightly summary','Emails the administrator a short summary when work ran or attention is needed.'],
    ];
}

function hudson_automation_settings(): array
{
    $defaults=array_fill_keys(array_keys(hudson_automation_options()),true);$defaults['sync_hosting_status']=false;
    try{$raw=hudson_database()->query('SELECT settings_json FROM automation_settings WHERE id=1')->fetchColumn();$saved=$raw?json_decode((string)$raw,true):[];return array_replace($defaults,is_array($saved)?$saved:[]);}catch(Throwable $e){return$defaults;}
}

function hudson_automation_settings_save(array $input): void
{
    $settings=[];foreach(hudson_automation_options()as$key=>$copy)$settings[$key]=isset($input[$key]);
    hudson_database()->prepare('INSERT INTO automation_settings(id,settings_json)VALUES(1,?) ON DUPLICATE KEY UPDATE settings_json=VALUES(settings_json)')->execute([json_encode($settings,JSON_THROW_ON_ERROR)]);
}

function hudson_automation_status(): array
{
    try{$rows=hudson_database()->query("SELECT r.* FROM automation_runs r INNER JOIN (SELECT job_type,MAX(id) id FROM automation_runs GROUP BY job_type)x ON x.id=r.id ORDER BY r.job_type")->fetchAll();$by=[];foreach($rows as$row)$by[$row['job_type']]=$row;return['installed'=>true,'jobs'=>$by,'overall'=>!empty($by['nightly'])&&$by['nightly']['status']==='success'?'up':(!empty($by['nightly'])?'warning':'inactive')];}catch(Throwable $e){return['installed'=>false,'jobs'=>[],'overall'=>'inactive'];}
}

function hudson_automation_cron_status(): array
{
    // Judged by real runs, so it works on any control panel and cannot be fooled by a broken cron line.
    $recent=static function(string $job,int $hours):bool{try{$q=hudson_database()->prepare('SELECT 1 FROM automation_runs WHERE job_type=? AND started_at>=DATE_SUB(NOW(),INTERVAL '.$hours.' HOUR) LIMIT 1');$q->execute([$job]);return(bool)$q->fetchColumn();}catch(Throwable $e){return false;}};
    return['nightly'=>$recent('nightly',26),'monitor'=>$recent('monitor',2)];
}

function hudson_automation_monitor_details(array $report): array
{
    $alerts=[];foreach((array)($report['items']??[])as$item)if(in_array($item['status'],['warning','down'],true))$alerts[]=['name'=>$item['name'],'status'=>$item['status'],'summary'=>$item['summary'],'detail'=>$item['detail']??'','metric'=>$item['metric']??''];
    return ['counts'=>$report['counts']??[],'alerts'=>$alerts,'inactive'=>array_values(array_filter((array)($report['items']??[]),static fn(array $item):bool=>($item['status']??'')==='inactive'))];
}

function hudson_automation_test_providers(): array
{
    $results=[];$db=hudson_database();
    try{$settings=$db->query('SELECT * FROM domain_provider_settings WHERE id=1')->fetch();if($settings&&!empty($settings['active'])&&!empty($settings['encrypted_token'])){require_once HUDSON_ROOT.'/app/Services/Contracts/DomainRegistrar.php';require_once HUDSON_ROOT.'/app/Services/Enom/EnomRegistrar.php';$registrar=new HudsonBilling\Services\Enom\EnomRegistrar((string)$settings['username'],hudson_domain_secret_decrypt((string)$settings['encrypted_token']),false);$registrar->testConnection();$db->prepare("UPDATE domain_provider_settings SET last_test_status='success',last_test_message='Nightly read-only API test passed.',last_test_at=NOW() WHERE id=1")->execute();$results['enom']='active';}}
    catch(Throwable$e){$db->prepare("UPDATE domain_provider_settings SET last_test_status='failed',last_test_message='Nightly read-only API test failed.',last_test_at=NOW() WHERE id=1")->execute();$results['enom']='failed';}
    return$results;
}

function hudson_automation_api_connection_tests(): array
{
    $results=[];$add=static function(string $name,string $status,string $detail)use(&$results):void{$results[]=['name'=>$name,'status'=>$status,'detail'=>$detail];};
    $enom=hudson_automation_test_providers();$add('eNom',($enom['enom']??'inactive')==='active'?'success':(($enom['enom']??'')==='failed'?'failed':'inactive'),isset($enom['enom'])?'Read-only registrar authentication completed.':'Not configured or inactive.');
    try{$servers=hudson_external_servers();foreach($servers as$server){if(empty($server['active'])){$add((string)$server['name'],'inactive','Server connection is disabled.');continue;}try{$count=hudson_external_server_test((int)$server['id']);$add((string)$server['name'],'success',ucfirst((string)$server['server_type']).' accepted the read-only request · '.$count.' remote accounts.');}catch(Throwable$e){$add((string)$server['name'],'failed','The read-only connection request failed.');}}if(!$servers)$add('HudsonPanel / Virtualizor','inactive','No external servers are configured.');}catch(Throwable$e){$add('HudsonPanel / Virtualizor','failed','External server connections could not be loaded.');}
    $api=hudson_config('config')['api']??[];$pdnsUrl=rtrim((string)($api['powerdns_url']??''),'/');$pdnsKey=(string)($api['powerdns_key']??'');if($pdnsUrl===''||$pdnsKey==='')$add('PowerDNS','inactive','Not configured.');else{[$status,$ms]=hudson_monitor_http($pdnsUrl.'/servers/localhost',['X-API-Key: '.$pdnsKey],false);$add('PowerDNS',$status>=200&&$status<300?'success':'failed',$status>=200&&$status<300?'Read-only API request completed in '.$ms.' ms.':'The read-only API request was rejected.');}
    try{$paypal=hudson_paypal_config();$base=rtrim((string)$paypal['base_url'],'/');$h=curl_init($base.'/v1/oauth2/token');curl_setopt_array($h,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>'grant_type=client_credentials',CURLOPT_USERPWD=>$paypal['client_id'].':'.$paypal['client_secret'],CURLOPT_TIMEOUT=>20]);$started=microtime(true);$raw=curl_exec($h);$status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);$token=json_decode((string)$raw,true);$ok=$status===200&&!empty($token['access_token']);$add('PayPal',$ok?'success':'failed',$ok?'OAuth authentication completed in '.(int)round((microtime(true)-$started)*1000).' ms.':'OAuth authentication was rejected.');}catch(Throwable$e){$add('PayPal','inactive','Not configured or unavailable.');}
    return['tested_at'=>date('Y-m-d H:i:s'),'results'=>$results];
}

function hudson_automation_once(string $key,string $type,int $objectId,callable $work): bool
{
    $db=hudson_database();try{$db->prepare('INSERT INTO automation_events(event_key,event_type,object_id)VALUES(?,?,?)')->execute([$key,$type,$objectId]);}catch(PDOException $e){if((string)$e->getCode()==='23000')return false;throw$e;}
    try{$work();return true;}catch(Throwable $e){$db->prepare('DELETE FROM automation_events WHERE event_key=?')->execute([$key]);throw$e;}
}

/* Records an event together with its database work, so a crash can never leave one without the other. */
function hudson_automation_atomic(string $key,string $type,int $objectId,callable $work): bool
{
    $db=hudson_database();$own=!$db->inTransaction();if($own)$db->beginTransaction();
    try{
        $q=$db->prepare('INSERT IGNORE INTO automation_events(event_key,event_type,object_id)VALUES(?,?,?)');$q->execute([$key,$type,$objectId]);
        if(!$q->rowCount()){if($own)$db->rollBack();return false;}
        $work();if($own)$db->commit();return true;
    }catch(Throwable $e){if($own&&$db->inTransaction())$db->rollBack();throw$e;}
}

/* Lets only one request at a time do this work. */
function hudson_with_lock(string $name,int $seconds,callable $work): mixed
{
    $db=hudson_database();$name='hudsonbilling_'.$name;$q=$db->prepare('SELECT GET_LOCK(?,?)');$q->execute([$name,$seconds]);
    if((int)$q->fetchColumn()!==1)throw new RuntimeException('This is already being worked on. Please try again in a minute.');
    try{return$work();}finally{$db->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);}
}

function hudson_automation_mail(string $recipient,string $subject,string $message,?string $html=null): bool
{
    return hudson_mail($recipient,$subject,$message,$html??hudson_mail_html($subject,'<p>'.nl2br(hudson_escape($message)).'</p>','Open account',hudson_site_url('account/')));
}

function hudson_automation_run(string $jobType): array
{
    if(!in_array($jobType,['nightly','monitor'],true))throw new InvalidArgumentException('Unknown automation job.');$db=hudson_database();$lock='hudsonbilling_automation_'.$jobType;
    $q=$db->prepare('SELECT GET_LOCK(?,0)');$q->execute([$lock]);if((int)$q->fetchColumn()!==1)throw new RuntimeException(ucfirst($jobType).' automation is already running.');
    $db->prepare("INSERT INTO automation_runs(job_type,status)VALUES(?,'running')")->execute([$jobType]);$runId=(int)$db->lastInsertId();$details=[];$status='success';
    try{
        $settings=hudson_automation_settings();
        if($jobType==='monitor'){$report=hudson_run_monitors();$details['monitors']=hudson_automation_monitor_details($report);$status=$report['overall']==='up'?'success':($report['overall']==='warning'?'warning':'failed');}
        else{
            // Each step stands alone: one that fails is reported, and the rest still run.
            $step=static function(string $name,callable $work)use(&$status,&$details,$db):void{
                try{$work();}
                catch(Throwable $exception){if($db->inTransaction())$db->rollBack();$status='warning';$details['issues'][]=$name.' could not finish. The next run tries again; the error log has the reason.';error_log('HudsonBilling nightly, '.$name.': '.$exception->getMessage());}
            };
            $step('Verification messages',static fn()=>hudson_verification_dispatch());
            try{hudson_update_check(true);}catch(Throwable $exception){error_log('HudsonBilling update check: '.$exception->getMessage());}
            $step('Provider connection tests',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['test_provider_apis']))$details['provider_tests']=hudson_automation_test_providers();});
            foreach ((array)($details['provider_tests']??[]) as $name=>$result) if($result==='failed'){$status='warning';$details['issues'][]=ucfirst($name).' provider connection failed. Review its private settings and connectivity in the admin area; no provider transaction was attempted.';}
            $step('System checks',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['run_monitors'])||!empty($settings['test_provider_apis'])){$report=hudson_run_monitors();$details['monitors']=hudson_automation_monitor_details($report);if($report['overall']!=='up')$status='warning';}});
            $step('Renewal invoices',static function()use(&$status,&$details,$settings,$db):void{hudson_renewals_catch_up();if(!empty($settings['create_renewal_invoices'])){$result=hudson_renewals_create_invoices();$details['renewal_invoices']=$result['created'];if($result['failed']){$status='warning';$details['issues'][]=$result['failed'].' renewal invoice(s) could not be created. Check the error log.';}}});
            $step('Saved payment method charges',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['charge_saved_methods'])&&hudson_setting_on('auto_charge')){$result=hudson_renewals_charge_due();$details['renewals_charged']=$result['charged'];if($result['failed']){$status='warning';$details['issues'][]=$result['failed'].' saved payment method(s) were declined. The customers still have an unpaid invoice.';}}});
            $step('Overdue invoices',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['refresh_overdue_invoices'])){$ids=$db->query('SELECT DISTINCT user_id FROM invoice_product_links')->fetchAll(PDO::FETCH_COLUMN);foreach($ids as$id){try{hudson_invoice_refresh_overdue_links((int)$id);}catch(Throwable$e){$status='warning';$details['issues'][]='Overdue invoices could not be checked for customer #'.(int)$id.'.';}}$details['overdue_accounts']=count($ids);$left=hudson_renewals_not_suspended();if($left){$status='warning';$details['issues'][]=$left.' unpaid service(s) could not be suspended. Check the server connection.';}}});
            $step('Invoice reminders',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['send_invoice_reminders'])){$q=$db->query("SELECT o.id,o.order_number,o.due_date,o.total,u.email FROM orders o INNER JOIN users u ON u.id=o.user_id WHERE o.due_date IS NOT NULL AND o.status NOT IN('paid','pending_fulfillment','fulfilled','cancelled','refunded') AND DATEDIFF(o.due_date,CURDATE()) IN (7,0,-1,-3,-7)");$sent=0;foreach($q->fetchAll()as$row){$key='invoice-reminder:'.$row['id'].':'.date('Y-m-d');if(hudson_automation_once($key,'invoice_reminder',(int)$row['id'],fn()=>hudson_automation_mail((string)$row['email'],'Invoice reminder','Invoice '.$row['order_number'].' for '.hudson_money($row['total']).' is due '.$row['due_date'].'.')))$sent++;}$details['invoice_reminders']=$sent;}});
            $step('Domain reminders',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['send_domain_reminders'])){$q=$db->query("SELECT d.id,d.domain_name,d.actual_expiration_date,u.email FROM domains d INNER JOIN users u ON u.id=d.user_id WHERE d.actual_expiration_date IS NOT NULL AND DATEDIFF(d.actual_expiration_date,CURDATE()) IN (30,14,7)");$sent=0;foreach($q->fetchAll()as$row){$key='domain-reminder:'.$row['id'].':'.date('Y-m-d');if(hudson_automation_once($key,'domain_reminder',(int)$row['id'],fn()=>hudson_automation_mail((string)$row['email'],'Domain renewal reminder',$row['domain_name'].' expires '.$row['actual_expiration_date'].'. Sign in to review renewal details.')))$sent++;}$details['domain_reminders']=$sent;}});
            $step('Hosting status',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['sync_hosting_status'])){$ids=$db->query("SELECT id FROM hosting_accounts WHERE provider_account_id IS NOT NULL AND status IN('active','suspended')")->fetchAll(PDO::FETCH_COLUMN);$synced=0;foreach($ids as$id){try{hudson_hosting_sync((int)$id);$synced++;}catch(Throwable$e){$status='warning';$details['issues'][]='Hosting status synchronization failed for account #'.(int)$id.'. Review its provider connection in the admin area.';}}$details['hosting_synced']=$synced;}});
            $step('Scheduled suspensions',static function()use(&$status,&$details,$settings,$db):void{$scheduled=0;foreach($db->query("SELECT id FROM service_orders WHERE auto_suspend_at IS NOT NULL AND auto_suspend_at<=NOW() AND never_suspend=0 AND status='active'")->fetchAll(PDO::FETCH_COLUMN)as$id){try{hudson_service_panel_action((int)$id,'suspend');$db->prepare("UPDATE service_orders SET status='suspended',suspended_for_payment=0,auto_suspend_at=NULL WHERE id=?")->execute([(int)$id]);$scheduled++;}catch(Throwable$e){$status='warning';$details['issues'][]='Scheduled suspension failed for service #'.(int)$id.'. Review the service and its server connection.';}}$details['scheduled_suspensions']=$scheduled;});
            $step('Billing readiness check',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['audit_billing_readiness'])){$details['billing_readiness']=['invoices_due_14_days'=>(int)$db->query("SELECT COUNT(*) FROM orders WHERE due_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 14 DAY) AND status NOT IN('paid','pending_fulfillment','fulfilled','cancelled','refunded')")->fetchColumn(),'domains_expiring_30_days'=>(int)$db->query("SELECT COUNT(*) FROM domains WHERE actual_expiration_date BETWEEN CURDATE() AND DATE_ADD(CURDATE(),INTERVAL 30 DAY)")->fetchColumn(),'active_saved_methods'=>(int)$db->query("SELECT COUNT(*) FROM payment_methods WHERE status='active'")->fetchColumn()];}});
            $step('Clean-up',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['cleanup_expired_records'])){foreach(['email_verification_tokens'=>'expires_at','password_reset_tokens'=>'expires_at']as$table=>$column){try{$details['cleaned_'.$table]=$db->exec("DELETE FROM $table WHERE $column<NOW()");}catch(Throwable$e){}}$db->exec("DELETE FROM automation_events WHERE created_at<DATE_SUB(NOW(),INTERVAL 400 DAY)");}});
            $step('Ticket closing',static function()use(&$status,&$details,$settings,$db):void{if(!empty($settings['close_inactive_tickets'])){$days=(int)($db->query('SELECT close_answered_after_days FROM support_settings WHERE id=1')->fetchColumn()?:7);$days=max(1,min(365,$days));$q=$db->prepare("SELECT t.id,u.email FROM help_tickets t INNER JOIN users u ON u.id=t.user_id WHERE t.status='answered' AND t.updated_at<DATE_SUB(NOW(),INTERVAL ? DAY)");$q->execute([$days]);$rows=$q->fetchAll();foreach($rows as$row){$db->prepare("UPDATE help_tickets SET status='closed',closed_at=NOW(),updated_at=NOW() WHERE id=? AND status='answered'")->execute([(int)$row['id']]);hudson_send_ticket_email((string)$row['email'],'Help ticket #'.$row['id'].' closed','Your Help Center ticket was closed after '.$days.' days without a new reply.',(int)$row['id'],false);}$details['tickets_auto_closed']=count($rows);}});
            $step('Daily activity report',static function()use(&$status,&$details,$settings,$db):void{$details['daily_activity']=hudson_report_daily_activity();});
            if (!empty($details['daily_activity']['error'])) $status='warning';
            // Retain activity records for 90 days; do not retain cart credentials or IPs.
            try {
                $db->exec("DELETE FROM report_visits WHERE report_day<DATE_SUB(UTC_DATE(),INTERVAL 90 DAY)");
                $db->exec("DELETE FROM report_carts WHERE updated_at<DATE_SUB(UTC_TIMESTAMP(),INTERVAL 90 DAY)");
                $db->exec("DELETE FROM report_cart_days WHERE report_day<DATE_SUB(UTC_DATE(),INTERVAL 90 DAY)");
            } catch (Throwable $e) {$status='warning';$details['issues'][]='Daily activity retention cleanup failed. Review report table availability.';}
            if(!empty($settings['send_admin_summary']))hudson_automation_mail(hudson_domain_admin_email(),hudson_company().' nightly automation '.($status==='success'?'completed':'needs attention'),hudson_automation_email_text($status,$details),hudson_automation_email_html($status,$details));
        }
        $summary=ucfirst($jobType).' automation completed';$db->prepare('UPDATE automation_runs SET status=?,finished_at=NOW(),summary=?,details_json=? WHERE id=?')->execute([$status,$summary,json_encode($details,JSON_THROW_ON_ERROR),$runId]);return['id'=>$runId,'status'=>$status,'details'=>$details];
    }catch(Throwable$e){$db->prepare("UPDATE automation_runs SET status='failed',finished_at=NOW(),summary=? WHERE id=?")->execute([substr($e->getMessage(),0,255),$runId]);throw$e;}finally{$q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);}
}
