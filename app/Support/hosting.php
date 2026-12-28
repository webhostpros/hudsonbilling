<?php
declare(strict_types=1);

function hudson_hosting_provisioner(?array $server = null): HudsonBilling\Services\HudsonPanel\HudsonPanelProvisioner
{
    require_once HUDSON_ROOT . '/app/Services/Contracts/HostingProvisioner.php';
    require_once HUDSON_ROOT . '/app/Services/HudsonPanel/HudsonPanelProvisioner.php';
    if ($server === null) $server = hudson_external_server_for_provisioning('hudsonpanel');
    if ($server) return new HudsonBilling\Services\HudsonPanel\HudsonPanelProvisioner((string) $server['api_url'], (string) $server['api_key']);
    $api = hudson_config('config')['api'] ?? [];
    return new HudsonBilling\Services\HudsonPanel\HudsonPanelProvisioner((string) ($api['hudsonpanel_url'] ?? ''), (string) ($api['hudsonpanel_key'] ?? ''));
}

function hudson_panel_url(string $path = '/', ?int $serverId = null): string
{
    $server = $serverId ? hudson_external_server($serverId) : hudson_external_server_for_provisioning('hudsonpanel');
    if ($server) return rtrim((string) ($server['panel_url'] ?: $server['api_url']), '/') . '/' . ltrim($path, '/');
    $base = rtrim((string) ((hudson_config('config')['api'] ?? [])['hudsonpanel_url'] ?? ''), '/');
    if ($base === '' || !filter_var($base, FILTER_VALIDATE_URL) || !in_array((string) parse_url($base, PHP_URL_SCHEME), ['https'], true)) return hudson_url('account/?view=services');
    return $base . '/' . ltrim($path, '/');
}

function hudson_hosting_accounts(?int $userId = null): array
{
    $sql = "SELECT h.*,u.first_name,u.last_name,u.email,so.billing_term_months,sp.name AS plan_name,sp.slug AS plan_slug,s.name AS server_name,s.panel_url AS server_panel_url FROM hosting_accounts h INNER JOIN users u ON u.id=h.user_id LEFT JOIN service_orders so ON so.id=h.service_order_id LEFT JOIN service_plans sp ON sp.id=so.service_plan_id LEFT JOIN external_servers s ON s.id=h.external_server_id";
    $params = [];
    if ($userId !== null) {$sql .= ' WHERE h.user_id=?'; $params[] = $userId;}
    $sql .= ' ORDER BY h.created_at DESC';
    $q = hudson_database()->prepare($sql);$q->execute($params);return $q->fetchAll();
}

function hudson_hosting_sync(int $hostingId): array
{
    $q=hudson_database()->prepare("SELECT * FROM hosting_accounts WHERE id=? AND provider='hudsonpanel' LIMIT 1");$q->execute([$hostingId]);$account=$q->fetch();
    if(!$account||empty($account['provider_account_id']))throw new RuntimeException('That HudsonPanel hosting account is not connected.');
    $server = !empty($account['external_server_id']) ? hudson_external_server((int)$account['external_server_id'],true) : null;
    $remote=hudson_hosting_provisioner($server)->status((string)$account['provider_account_id']);
    $remoteStatus=strtolower((string)($remote['status']??''));$localStatus=['active'=>'active','suspended'=>'suspended','pending'=>'pending','provisioning'=>'pending'][$remoteStatus]??null;
    if($localStatus!==null)hudson_database()->prepare('UPDATE hosting_accounts SET status=?,provisioning_error=NULL WHERE id=?')->execute([$localStatus,$hostingId]);
    return $remote;
}

function hudson_hosting_username(string $domain, int $userId): string
{
    $base = preg_replace('/[^a-z0-9]/', '', strtolower(explode('.', $domain, 2)[0])) ?: 'site';
    return substr($base, 0, 20) . substr((string) $userId, -4);
}

function hudson_hosting_plan_mappings(): array
{
    $rows=hudson_database()->query("SELECT sp.id,sp.slug,sp.name,m.external_server_id,m.provider_plan_code,m.provider_plan_id FROM service_plans sp LEFT JOIN hosting_plan_mappings m ON m.service_plan_id=sp.id WHERE sp.service_type='hosting' ORDER BY sp.sort_order,sp.name")->fetchAll();$mapped=[];foreach($rows as$row)$mapped[(int)$row['id']]=$row;return$mapped;
}

function hudson_hudsonpanel_plans(array $server): array
{
    if (($server['server_type'] ?? '') !== 'hudsonpanel' || empty($server['api_key'])) throw new RuntimeException('A configured HudsonPanel connection is required to load plans.');
    $data = hudson_external_server_json_request(rtrim((string)$server['api_url'],'/') . '/api/v1/hosting-platform/plans',['Authorization: Bearer ' . $server['api_key'],'Accept: application/json'],'HudsonPanel');
    if (($data['provisioning_field'] ?? '') !== 'plan_id' || !isset($data['plans']) || !is_array($data['plans'])) throw new RuntimeException('HudsonPanel returned an invalid plans response.');
    $plans=[];
    foreach($data['plans'] as $plan){$id=filter_var($plan['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$name=trim((string)($plan['name']??''));if($id!==false&&$name!=='')$plans[]=['id'=>(int)$id,'name'=>$name,'slug'=>(string)($plan['slug']??'')];}
    return $plans;
}

function hudson_hudsonpanel_plan_by_id(array $plans,int $planId): ?array
{
    foreach($plans as $plan)if((int)($plan['id']??0)===$planId)return $plan;
    return null;
}

function hudson_hosting_plan_mapping_save(int $servicePlanId,array $input): void
{
    $serverId=(int)($input['hosting_external_server_id']??0);$planId=filter_var($input['hosting_provider_plan_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $q=hudson_database()->prepare("SELECT 1 FROM service_plans WHERE id=? AND service_type='hosting'");$q->execute([$servicePlanId]);if(!$q->fetchColumn())throw new RuntimeException('Only hosting plans can be mapped to HudsonPanel.');
    $server=hudson_external_server($serverId);if(!$server||$server['server_type']!=='hudsonpanel'||empty($server['active'])||$server['connection_status']!=='connected')throw new RuntimeException('Choose a connected HudsonPanel server.');
    if($planId===false){hudson_database()->prepare('INSERT INTO hosting_plan_mappings(service_plan_id,external_server_id,provider_plan_code,provider_plan_id)VALUES(?,?,?,NULL) ON DUPLICATE KEY UPDATE external_server_id=VALUES(external_server_id),provider_plan_id=NULL')->execute([$servicePlanId,$serverId,'']);return;}
    $full=hudson_external_server($serverId,true);$available=hudson_hudsonpanel_plans($full?:[]);$match=hudson_hudsonpanel_plan_by_id($available,(int)$planId);
    if(!$match)throw new RuntimeException('The selected HudsonPanel plan is missing or inactive. Refresh the plans and choose an active plan.');
    hudson_database()->prepare('INSERT INTO hosting_plan_mappings(service_plan_id,external_server_id,provider_plan_code,provider_plan_id)VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE external_server_id=VALUES(external_server_id),provider_plan_id=VALUES(provider_plan_id)')->execute([$servicePlanId,$serverId,'',(int)$planId]);
}

function hudson_hosting_provision(int $serviceOrderId, string $domain, int $activationAdminId=0): int
{
    $domain = strtolower(trim($domain));
    if (!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) throw new InvalidArgumentException('Enter a valid primary domain.');
    $db = hudson_database();
    $q = $db->prepare("SELECT so.*,sp.slug,sp.name,u.email,u.phone,u.email_verified_at,u.status AS customer_status,u.first_name,u.last_name,m.external_server_id AS mapped_server_id,m.provider_plan_code,m.provider_plan_id,h.external_server_id AS account_server_id FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN users u ON u.id=so.user_id LEFT JOIN hosting_plan_mappings m ON m.service_plan_id=sp.id LEFT JOIN hosting_accounts h ON h.service_order_id=so.id WHERE so.id=? AND sp.service_type='hosting' LIMIT 1");
    $q->execute([$serviceOrderId]); $service = $q->fetch();
    if (!$service) throw new RuntimeException('Hosting service order not found.');hudson_domain_assert_available_to_customer($domain,(int)$service['user_id']);
    $existing = $db->prepare('SELECT id,provider_account_id,status,system_username FROM hosting_accounts WHERE service_order_id=?'); $existing->execute([$serviceOrderId]); $row = $existing->fetch();
    if ($row && $row['provider_account_id']) return (int) $row['id'];
    if($activationAdminId>0)hudson_order_require_activation_admin($activationAdminId);
    if($activationAdminId===0&&(!in_array($service['customer_status'],['pending','active'],true)||!hudson_service_is_verified(['id'=>(int)$service['user_id'],'phone'=>$service['phone'],'email_verified_at'=>$service['email_verified_at']])))throw new RuntimeException('The customer must finish verification before creating a HudsonPanel account.');
    $username = !empty($row['system_username'])?(string)$row['system_username']:hudson_hosting_username($domain, (int) $service['user_id']);
    $password = bin2hex(random_bytes(16)) . 'A1';
    $chosenServerId=(int)($service['account_server_id']?:$service['mapped_server_id']);$server=$chosenServerId>0?hudson_external_server($chosenServerId,true):hudson_external_server_for_provisioning('hudsonpanel');
    if(!$server||$server['server_type']!=='hudsonpanel'||empty($server['active'])||$server['connection_status']!=='connected')throw new RuntimeException('This hosting plan needs a connected HudsonPanel server mapping.');
    $providerPlanId=filter_var($service['provider_plan_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $available=hudson_hudsonpanel_plans($server);$remotePlan=$providerPlanId===false?null:hudson_hudsonpanel_plan_by_id($available,(int)$providerPlanId);
    if(!$remotePlan||$providerPlanId===false)throw new RuntimeException('Choose a HudsonPanel plan for this plan under Plans and pricing, then try again.');
    $serverId = $server ? (int) $server['id'] : null;
    if(!$row){
        $q=$db->prepare("INSERT INTO hosting_accounts(service_order_id,user_id,external_server_id,service_name,primary_domain,system_username,plan_code,domain_limit,provider,status) VALUES(?,?,?,?,?,?,?,100,'hudsonpanel','pending')");
        $q->execute([$serviceOrderId,(int)$service['user_id'],$serverId,$service['name'],$domain,$username,(string)$remotePlan['name']]);
        $hostingId=(int)$db->lastInsertId();
    }else{
        $hostingId=(int)$row['id'];
        $db->prepare("UPDATE hosting_accounts SET external_server_id=COALESCE(external_server_id,?),primary_domain=?,system_username=?,status='pending',provisioning_error=NULL WHERE id=?")->execute([$serverId,$domain,$username,$hostingId]);
    }
    try {
        $externalId = hudson_hosting_provisioner($server)->provision(['account_username'=>$username,'primary_domain'=>$domain,'account_owner_email'=>$service['email'],'temporary_password'=>$password,'first_name'=>$service['first_name'],'last_name'=>$service['last_name'],'plan_id'=>(int)$providerPlanId]);
        $db->prepare("UPDATE hosting_accounts SET provider_account_id=?,status='active',provisioning_error=NULL WHERE id=?")->execute([$externalId,$hostingId]);
        $db->prepare("UPDATE service_orders SET status='active' WHERE id=?")->execute([$serviceOrderId]);
        return $hostingId;
    } catch (Throwable $e) {
        $db->prepare("UPDATE hosting_accounts SET status='pending',provisioning_error=? WHERE id=?")->execute([substr($e->getMessage(),0,500),$hostingId]);
        throw $e;
    }
}

/* Without a HudsonPanel server connected, hosting is set up by hand and only recorded here. */
function hudson_hosting_is_automated(): bool
{
    return (bool)hudson_database()->query("SELECT 1 FROM external_servers WHERE server_type='hudsonpanel' AND active=1 LIMIT 1")->fetchColumn();
}

function hudson_hosting_record_manual(int $serviceOrderId,int $userId,string $domain,string $name): void
{
    hudson_database()->prepare("INSERT INTO hosting_accounts(service_order_id,user_id,service_name,primary_domain,provider,status)VALUES(?,?,?,?,'manual','active') ON DUPLICATE KEY UPDATE status='active',primary_domain=VALUES(primary_domain)")->execute([$serviceOrderId,$userId,$name,$domain]);
}

function hudson_hosting_provision_order(int $orderId,int $activationAdminId=0): void
{
    $q=hudson_database()->prepare("SELECT so.id,so.user_id,so.requested_domain,sp.name,sp.slug FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id WHERE so.order_id=? AND sp.service_type='hosting' ORDER BY so.id");
    $q->execute([$orderId]);
    foreach($q->fetchAll()as$service){$domain=trim((string)$service['requested_domain']);if($domain==='')throw new RuntimeException($service['name'].' needs a primary website domain before it can be set up.');if(hudson_hosting_is_automated())hudson_hosting_provision((int)$service['id'],$domain,$activationAdminId);else hudson_hosting_record_manual((int)$service['id'],(int)$service['user_id'],$domain,(string)$service['name']);}
}

function hudson_hosting_history(array $service,int $adminId,string $note): void
{
    hudson_database()->prepare('INSERT INTO order_history(order_id,actor_user_id,previous_status,new_status,note)VALUES(?,?,?,?,?)')->execute([(int)$service['order_id'],$adminId,(string)$service['status'],(string)$service['status'],$note]);
}

/* Moves a live account to another plan in HudsonPanel first, then here. Renewals use the new plan's price. */
function hudson_hosting_change_plan(array $service,HudsonBilling\Services\HudsonPanel\HudsonPanelProvisioner $panel,int $planId,int $adminId): void
{
    $db=hudson_database();$q=$db->prepare("SELECT * FROM service_plans WHERE id=? AND service_type='hosting' AND active=1");$q->execute([$planId]);$plan=$q->fetch();
    if(!$plan)throw new InvalidArgumentException('Choose an available hosting plan.');
    if($planId===(int)$service['service_plan_id'])throw new InvalidArgumentException('This account is already on that plan.');
    if(!isset(hudson_billing_available_terms($plan)[(int)$service['billing_term_months']]))throw new RuntimeException($plan['name'].' has no price for this customer\'s billing term. Add one under Plans and pricing first.');
    $mapping=hudson_hosting_plan_mappings()[$planId]??[];
    if(empty($mapping['provider_plan_id'])||(int)$mapping['external_server_id']!==(int)$service['external_server_id'])throw new RuntimeException('Choose a HudsonPanel plan on this account\'s server for '.$plan['name'].' under Plans and pricing first.');
    $panel->changePlan((string)$service['provider_account_id'],(int)$mapping['provider_plan_id']);
    $db->prepare('UPDATE service_orders SET service_plan_id=?,renewal_price=NULL WHERE id=?')->execute([$planId,(int)$service['id']]);
    $db->prepare('UPDATE hosting_accounts SET service_name=?,plan_code=? WHERE id=?')->execute([$plan['name'],$plan['name'],(int)$service['hosting_id']]);
    hudson_hosting_history($service,$adminId,'Administrator changed the hosting plan to '.$plan['name']);
}

function hudson_hosting_admin_action(int $userId,int $serviceOrderId,string $action,int $adminId,array $input=[]): void
{
    $db=hudson_database();$q=$db->prepare("SELECT so.*,sp.slug,sp.service_type,h.id hosting_id,h.provider_account_id,h.external_server_id,h.primary_domain,h.status hosting_status FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id LEFT JOIN hosting_accounts h ON h.service_order_id=so.id WHERE so.id=? AND so.user_id=? AND sp.service_type='hosting' LIMIT 1");$q->execute([$serviceOrderId,$userId]);$service=$q->fetch();if(!$service)throw new RuntimeException('That HudsonPanel service was not found.');
    if($action==='create'){$domain=trim((string)($service['primary_domain']?:$service['requested_domain']));if($domain==='')throw new RuntimeException('Save a primary domain before creating the account.');hudson_hosting_provision($serviceOrderId,$domain);return;}
    if(empty($service['provider_account_id'])||empty($service['external_server_id']))throw new RuntimeException('Create the HudsonPanel account before using this control.');
    $server=hudson_external_server((int)$service['external_server_id'],true);if(!$server||$server['server_type']!=='hudsonpanel')throw new RuntimeException('The connected HudsonPanel server is unavailable.');$panel=hudson_hosting_provisioner($server);$externalId=(string)$service['provider_account_id'];
    if($action==='change_package'){hudson_hosting_change_plan($service,$panel,(int)($input['service_plan_id']??0),$adminId);return;}
    if($action==='change_password'){
        $password=(string)($input['new_password']??'');if(strlen($password)<8||strlen($password)>128||!preg_match('/\d/',$password))throw new InvalidArgumentException('Enter a password of at least 8 characters with at least 1 number.');
        $panel->changePassword($externalId,$password);hudson_hosting_history($service,$adminId,'Administrator changed the HudsonPanel account password');return;
    }
    if($action==='suspend'){$panel->suspend($externalId);$status='suspended';}
    elseif($action==='unsuspend'){$panel->activate($externalId);$status='active';}
    elseif($action==='terminate'){$panel->terminate($externalId);$status='cancelled';}
    else throw new InvalidArgumentException('Choose a valid hosting account action.');
    $note=['suspend'=>'Administrator suspended HudsonPanel account','unsuspend'=>'Administrator unsuspended HudsonPanel account','terminate'=>'Administrator terminated HudsonPanel account'][$action];$db->beginTransaction();try{$db->prepare('UPDATE hosting_accounts SET status=? WHERE id=?')->execute([$status,(int)$service['hosting_id']]);$db->prepare('UPDATE service_orders SET status=?,suspended_for_payment=0 WHERE id=?')->execute([$status,$serviceOrderId]);$db->prepare('INSERT INTO order_history(order_id,actor_user_id,previous_status,new_status,note)VALUES(?,?,?,?,?)')->execute([(int)$service['order_id'],$adminId,(string)$service['status'],$status,$note]);$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}
}

function hudson_service_admin_settings_save(int $userId,int $serviceOrderId,array $input,int $adminId): void
{
    $notes=trim((string)($input['admin_notes']??''));if(hudson_text_length($notes)>10000)throw new InvalidArgumentException('Notes must be 10,000 characters or fewer.');$never=isset($input['never_suspend'])?1:0;$date=trim((string)($input['auto_suspend_at']??''));$auto=null;if($date!==''){$parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$date);if(!$parsed||$parsed->format('Y-m-d')!==$date)throw new InvalidArgumentException('Choose a valid automatic suspension date.');$auto=$date.' 00:00:00';}
    $db=hudson_database();$q=$db->prepare('SELECT order_id FROM service_orders WHERE id=? AND user_id=? LIMIT 1');$q->execute([$serviceOrderId,$userId]);$orderId=(int)$q->fetchColumn();if($orderId<1)throw new RuntimeException('That service was not found.');$price=trim((string)($input['renewal_price']??''));$price=$price===''?null:hudson_admin_price_override($price,0.0);
    $db->prepare('UPDATE service_orders SET admin_notes=?,never_suspend=?,auto_suspend_at=?,renewal_price=? WHERE id=?')->execute([$notes?:null,$never,$never?null:$auto,$price,$serviceOrderId]);$db->prepare('INSERT INTO order_history(order_id,actor_user_id,previous_status,new_status,note)SELECT ?,?,status,status,? FROM orders WHERE id=?')->execute([$orderId,$adminId,'Administrator updated service notes, renewal price and suspension policy',$orderId]);
}

function hudson_hosting_draft_save(int $userId,int $serviceOrderId,array $input): void
{
    $domain=strtolower(trim((string)($input['primary_domain']??'')));if(!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',$domain))throw new InvalidArgumentException('Enter a valid primary domain.');$username=strtolower(trim((string)($input['system_username']??'')));if(!preg_match('/^[a-z][a-z0-9_]{2,31}$/',$username))throw new InvalidArgumentException('Use a username of 3–32 lowercase letters, numbers, or underscores.');$planId=(int)($input['service_plan_id']??0);$serverId=(int)($input['external_server_id']??0);
    $db=hudson_database();$q=$db->prepare("SELECT so.id,h.id hosting_id,h.provider_account_id FROM service_orders so LEFT JOIN hosting_accounts h ON h.service_order_id=so.id WHERE so.id=? AND so.user_id=? LIMIT 1");$q->execute([$serviceOrderId,$userId]);$row=$q->fetch();if(!$row)throw new RuntimeException('That service was not found.');if(!empty($row['provider_account_id']))throw new RuntimeException('This account is already live. Its username, domain and server cannot be changed here.');$q=$db->prepare("SELECT 1 FROM service_plans WHERE id=? AND active=1 AND service_type='hosting'");$q->execute([$planId]);if(!$q->fetchColumn())throw new RuntimeException('Choose a hosting-enabled plan.');$server=hudson_external_server($serverId);if(!$server||$server['server_type']!=='hudsonpanel'||empty($server['active']))throw new RuntimeException('Choose an active HudsonPanel server.');hudson_domain_assert_available_to_customer($domain,$userId);
    $db->beginTransaction();try{$db->prepare('UPDATE service_orders SET renewal_price=IF(service_plan_id=?,renewal_price,NULL),service_plan_id=?,requested_domain=? WHERE id=?')->execute([$planId,$planId,$domain,$serviceOrderId]);if($row['hosting_id'])$db->prepare("UPDATE hosting_accounts SET external_server_id=?,primary_domain=?,system_username=? WHERE id=? AND provider_account_id IS NULL")->execute([$serverId,$domain,$username,(int)$row['hosting_id']]);else$db->prepare("INSERT INTO hosting_accounts(service_order_id,user_id,external_server_id,service_name,primary_domain,system_username,provider,status)SELECT ?,?,?,name,?,?,'hudsonpanel','pending' FROM service_plans WHERE id=?")->execute([$serviceOrderId,$userId,$serverId,$domain,$username,$planId]);$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}
}
