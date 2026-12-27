<?php
declare(strict_types=1);

// Limits set on the plan win over the mapped Virtualizor plan.
// Virtualizor API units: RAM in MB; disk and monthly transfer in GB.
function hudson_vps_resource_limits(array $plan): array
{
    return array_filter([
        'cores' => (int) ($plan['cpu_cores'] ?? 0),
        'ram' => (int) ($plan['memory_gb'] ?? 0) * 1024,
        'space' => (int) ($plan['storage_gb'] ?? 0),
        'bandwidth' => (int) ($plan['bandwidth_gb'] ?? 0),
    ]);
}

function hudson_vps_hostname_domain(): string
{
    $domain = strtolower(trim(hudson_setting('vps_hostname_domain'), " ."));
    return $domain !== '' ? $domain : preg_replace('/^www\./', '', hudson_site_host());
}

function hudson_vps_default_hostname(): string
{
    return random_int(10000000, 99999999) . '.' . hudson_vps_hostname_domain();
}

function hudson_vps_is_automated(): bool
{
    return (bool) hudson_database()->query("SELECT 1 FROM external_servers WHERE server_type='virtualizor' AND active=1 LIMIT 1")->fetchColumn();
}

function hudson_vps_options_validate(array $input): array
{
    $hostname=strtolower(trim((string)($input['hostname']??'')));
    if($hostname==='')$hostname=hudson_vps_default_hostname();
    if(strlen($hostname)>190||!preg_match('/^(?=.{1,190}$)(?!-)[a-z0-9-]+(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/',$hostname))throw new InvalidArgumentException('Enter a valid fully qualified hostname.');
    if(!preg_match('/^\d{8}\.'.preg_quote(hudson_vps_hostname_domain(),'/').'$/',$hostname))hudson_domain_assert_not_blocked($hostname);
    $password=(string)($input['root_password']??'');
    if(strlen($password)<8||!preg_match('/[A-Za-z]/',$password)||!preg_match('/\d/',$password))throw new InvalidArgumentException('Use a password of at least 8 characters with letters and numbers.');
    $panel=(string)($input['control_panel']??'hudsonpanel');$os=(string)($input['operating_system']??'ubuntu24');
    if(!in_array($panel,['hudsonpanel','selfmanaged'],true))throw new InvalidArgumentException('Choose HudsonPanel or self managed.');
    if($panel==='hudsonpanel'&&$os!=='ubuntu24')throw new InvalidArgumentException('HudsonPanel is available with Ubuntu 24.');
    if($panel==='selfmanaged'&&!in_array($os,['ubuntu24','almalinux9','almalinux10'],true))throw new InvalidArgumentException('Choose Ubuntu or AlmaLinux.');
    return['hostname'=>$hostname,'root_password'=>$password,'control_panel'=>$panel,'operating_system'=>$os];
}

function hudson_vps_secret_encrypt(string $value): string { return hudson_domain_secret_encrypt($value); }
function hudson_vps_secret_decrypt(string $value): string { return hudson_domain_secret_decrypt($value); }

function hudson_vps_create_for_service_order(int $serviceOrderId,int $userId,array $options,int $months): int
{
    $options=hudson_vps_options_validate($options);$renewal=(new DateTimeImmutable('today'))->modify('+'.$months.' months')->format('Y-m-d');$db=hudson_database();
    $q=$db->prepare("SELECT so.id FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id WHERE so.id=? AND so.user_id=? AND sp.service_type='vps' LIMIT 1");$q->execute([$serviceOrderId,$userId]);if(!$q->fetchColumn())throw new RuntimeException('That VPS order is not available.');
    $server=hudson_external_server_for_provisioning('virtualizor');$serverId=$server?(int)$server['id']:null;
    $db->prepare("INSERT INTO vps_services(service_order_id,user_id,external_server_id,requested_hostname,operating_system,control_panel,encrypted_root_password,renewal_date,status)VALUES(?,?,?,?,?,?,?,?,'provisioning')")->execute([$serviceOrderId,$userId,$serverId,$options['hostname'],$options['operating_system'],$options['control_panel'],hudson_vps_secret_encrypt($options['root_password']),$renewal]);$id=(int)$db->lastInsertId();hudson_vps_credential_log($id,$userId,'created');return$id;
}

function hudson_vps_for_user(int $id,int $userId): ?array{$q=hudson_database()->prepare('SELECT v.*,sp.name AS plan_name,so.billing_term_months,o.status AS billing_status FROM vps_services v INNER JOIN service_orders so ON so.id=v.service_order_id INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN orders o ON o.id=so.order_id WHERE v.id=? AND v.user_id=? LIMIT 1');$q->execute([$id,$userId]);return$q->fetch()?:null;}
function hudson_vps_services_for_user(int $userId): array{$q=hudson_database()->prepare('SELECT v.*,sp.name AS plan_name,so.billing_term_months,o.status AS billing_status FROM vps_services v INNER JOIN service_orders so ON so.id=v.service_order_id INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN orders o ON o.id=so.order_id WHERE v.user_id=? ORDER BY v.created_at DESC');$q->execute([$userId]);return$q->fetchAll();}
function hudson_vps_services_for_admin(): array{return hudson_database()->query('SELECT v.*,u.first_name,u.last_name,u.email,sp.id AS service_plan_id,sp.name AS plan_name,sp.slug AS plan_slug,so.billing_term_months,o.status AS order_status,s.name AS server_name FROM vps_services v INNER JOIN users u ON u.id=v.user_id INNER JOIN service_orders so ON so.id=v.service_order_id INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN orders o ON o.id=so.order_id LEFT JOIN external_servers s ON s.id=v.external_server_id ORDER BY v.created_at DESC')->fetchAll();}
function hudson_vps_credential_log(int $id,int $actor,string $action): void{$ip=filter_var((string)($_SERVER['REMOTE_ADDR']??''),FILTER_VALIDATE_IP)?(string)$_SERVER['REMOTE_ADDR']:null;hudson_database()->prepare('INSERT INTO vps_credential_access_log(vps_service_id,actor_user_id,action,ip_address)VALUES(?,?,?,?)')->execute([$id,$actor,$action,$ip]);}

function hudson_vps_catalog(array $server): array
{
    $plans=hudson_virtualizor_api_request($server,'plans');$templates=hudson_virtualizor_api_request($server,'ostemplates');
    $planRows=[];foreach((array)($plans['plans']??[])as$id=>$row){if(($row['virt']??'')!=='kvm')continue;$planRows[(int)($row['plid']??$id)]=['id'=>(int)($row['plid']??$id),'name'=>(string)($row['plan_name']??('Plan '.$id)),'virt'=>'kvm','ram'=>(int)($row['ram']??0),'space'=>(int)($row['space']??0),'bandwidth'=>(int)($row['bandwidth']??0),'cores'=>(int)($row['cores']??1),'ips'=>max(1,(int)($row['ips']??1))];}
    $osRows=[];foreach((array)($templates['ostemplates']??[])as$id=>$row){$virt=(string)($row['type']??$row['Nvirt']??'');if($virt!=='kvm'||empty($row['active'])&&isset($row['active']))continue;$osRows[(int)($row['osid']??$id)]=['id'=>(int)($row['osid']??$id),'name'=>(string)($row['name']??$row['filename']??('Template '.$id)),'virt'=>'kvm'];}
    return['plans'=>$planRows,'templates'=>$osRows];
}

function hudson_vps_plan_mappings(): array
{
    $rows=hudson_database()->query("SELECT sp.id,sp.slug,sp.name,m.external_server_id,m.virtualizor_plan_id,m.virtualizor_os_id,m.virtualization_type FROM service_plans sp LEFT JOIN vps_plan_mappings m ON m.service_plan_id=sp.id WHERE sp.service_type='vps' ORDER BY sp.sort_order,sp.name")->fetchAll();return$rows;
}

function hudson_vps_plan_mapping_save(array $input): void
{
    $planId=(int)($input['service_plan_id']??0);$serverId=(int)($input['external_server_id']??0);$remotePlan=(int)($input['virtualizor_plan_id']??0);$osId=(int)($input['virtualizor_os_id']??0);
    $q=hudson_database()->prepare("SELECT 1 FROM service_plans WHERE id=? AND service_type='vps'");$q->execute([$planId]);if(!$q->fetchColumn())throw new RuntimeException('Choose a VPS plan.');
    $server=hudson_external_server($serverId,true);if(!$server||$server['server_type']!=='virtualizor'||$server['connection_status']!=='connected')throw new RuntimeException('Choose a connected Virtualizor master.');
    $catalog=hudson_vps_catalog($server);if(!isset($catalog['plans'][$remotePlan]))throw new RuntimeException('Choose a current Virtualizor KVM plan.');if(!isset($catalog['templates'][$osId]))throw new RuntimeException('Choose an installed Virtualizor KVM template.');
    hudson_database()->prepare("INSERT INTO vps_plan_mappings(service_plan_id,external_server_id,virtualizor_plan_id,virtualizor_os_id,virtualization_type)VALUES(?,?,?,?,'kvm') ON DUPLICATE KEY UPDATE external_server_id=VALUES(external_server_id),virtualizor_plan_id=VALUES(virtualizor_plan_id),virtualizor_os_id=VALUES(virtualizor_os_id),virtualization_type='kvm'")->execute([$planId,$serverId,$remotePlan,$osId]);
}

function hudson_vps_deploy(int $id,int $adminId,int $activationAdminId=0): string
{
    $db=hudson_database();$db->beginTransaction();try{$q=$db->prepare("SELECT v.*,u.first_name,u.last_name,u.email,u.phone,u.email_verified_at,u.status AS customer_status,sp.id AS service_plan_id,sp.slug AS plan_slug,sp.cpu_cores,sp.memory_gb,sp.storage_gb,sp.bandwidth_gb,o.status AS order_status FROM vps_services v INNER JOIN users u ON u.id=v.user_id INNER JOIN service_orders so ON so.id=v.service_order_id INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN orders o ON o.id=so.order_id WHERE v.id=? FOR UPDATE");$q->execute([$id]);$vps=$q->fetch();if(!$vps)throw new RuntimeException('That VPS service was not found.');if($activationAdminId>0){if($activationAdminId!==$adminId)throw new RuntimeException('Invalid activation administrator.');hudson_order_require_activation_admin($activationAdminId);}if($activationAdminId===0&&(!in_array($vps['customer_status'],['pending','active'],true)||!hudson_service_is_verified(['id'=>(int)$vps['user_id'],'phone'=>$vps['phone'],'email_verified_at'=>$vps['email_verified_at']])))throw new RuntimeException('The customer must finish verification before VPS deployment.');if(!in_array((string)$vps['order_status'],['paid','pending_fulfillment'],true))throw new RuntimeException('This VPS order must be paid and approved before deployment.');if(!empty($vps['virtualizor_vps_id']))throw new RuntimeException('This VPS is already linked to Virtualizor and cannot be deployed again.');if(!empty($vps['deployment_started_at'])&&strtotime((string)$vps['deployment_started_at'])>time()-900&&empty($vps['deployment_error']))throw new RuntimeException('This deployment is already in progress.');$q=$db->prepare('SELECT * FROM vps_plan_mappings WHERE service_plan_id=?');$q->execute([(int)$vps['service_plan_id']]);$mapping=$q->fetch();if(!$mapping)throw new RuntimeException('Map this VPS plan to a Virtualizor plan and OS template first.');$server=hudson_external_server((int)$mapping['external_server_id'],true);if(!$server||$server['server_type']!=='virtualizor'||$server['connection_status']!=='connected'||empty($server['active']))throw new RuntimeException('The mapped Virtualizor master is not ready for provisioning.');$db->prepare('UPDATE vps_services SET external_server_id=?,deployment_started_at=NOW(),deployment_error=NULL WHERE id=?')->execute([(int)$server['id'],$id]);$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}
    try{$catalog=hudson_vps_catalog($server);$remotePlan=$catalog['plans'][(int)$mapping['virtualizor_plan_id']]??null;$template=$catalog['templates'][(int)$mapping['virtualizor_os_id']]??null;if(!$remotePlan||!$template)throw new RuntimeException('The mapped Virtualizor plan or template is no longer available.');$existing=hudson_virtualizor_api_request($server,'vs',['vpshostname'=>$vps['requested_hostname']]);foreach((array)($existing['vs']??$existing['vps']??[])as$row)if(strtolower((string)($row['hostname']??$row['vpshostname']??''))===strtolower((string)$vps['requested_hostname']))throw new RuntimeException('A Virtualizor VPS already uses this hostname. Review it manually; HudsonBilling will not overwrite or attach it automatically.');$remotePlan=array_replace($remotePlan,hudson_vps_resource_limits($vps));$root=hudson_vps_secret_decrypt((string)$vps['encrypted_root_password']);$userPass=bin2hex(random_bytes(16)).'A1';$payload=['virt'=>'kvm','node_select'=>1,'user_email'=>$vps['email'],'user_pass'=>$userPass,'fname'=>$vps['first_name'],'lname'=>$vps['last_name'],'hostname'=>$vps['requested_hostname'],'rootpass'=>$root,'osid'=>(int)$template['id'],'plid'=>(int)$remotePlan['id'],'space'=>(int)$remotePlan['space'],'ram'=>(int)$remotePlan['ram'],'bandwidth'=>(int)$remotePlan['bandwidth'],'cores'=>(int)$remotePlan['cores'],'num_ips'=>(int)$remotePlan['ips'],'addvps'=>1,'noemail'=>1];$reply=hudson_virtualizor_api_request($server,'addvs',$payload);$info=(array)($reply['vpsinfo']??$reply['newvs']??[]);$remoteId=trim((string)($info['vpsid']??$reply['vpsid']??''));if($remoteId==='')throw new RuntimeException('Virtualizor did not return a VPS ID. Review Virtualizor before retrying.');$ips=(array)($info['ips']??[]);$mainIp=(string)($info['ip']??reset($ips)?:'');$db->prepare("UPDATE vps_services SET virtualizor_vps_id=?,virtualizor_plan_id=?,virtualizor_os_id=?,hostname=?,main_ip=?,status='active',deployed_at=NOW(),deployment_error=NULL WHERE id=? AND virtualizor_vps_id IS NULL")->execute([$remoteId,(int)$remotePlan['id'],(int)$template['id'],(string)$vps['requested_hostname'],$mainIp?:null,$id]);$db->prepare("UPDATE service_orders so INNER JOIN vps_services v ON v.service_order_id=so.id INNER JOIN orders o ON o.id=so.order_id SET so.status='active',o.status='fulfilled',o.fulfilled_at=NOW() WHERE v.id=?")->execute([$id]);hudson_vps_credential_log($id,$adminId,'deployed');return$remoteId;}catch(Throwable$e){$db->prepare('UPDATE vps_services SET deployment_error=? WHERE id=? AND virtualizor_vps_id IS NULL')->execute([substr($e->getMessage(),0,500),$id]);throw$e;}
}

function hudson_vps_admin_update(int $id,int $adminId,array $input): void
{
    $status=(string)($input['status']??'provisioning');if(!in_array($status,['provisioning','active','suspended','cancelled'],true))throw new InvalidArgumentException('Choose a valid VPS status.');$ip=trim((string)($input['main_ip']??''));if($ip!==''&&!filter_var($ip,FILTER_VALIDATE_IP))throw new InvalidArgumentException('Enter a valid assigned IP address.');$hostname=strtolower(trim((string)($input['hostname']??'')));if($status==='active'&&($ip===''||$hostname===''||trim((string)($input['virtualizor_vps_id']??''))===''))throw new RuntimeException('IP address, final hostname, and Virtualizor VPS ID are required before activation.');
    $db=hudson_database();$db->prepare('UPDATE vps_services SET main_ip=?,hostname=?,operating_system=?,control_panel=?,virtualizor_vps_id=?,provisioning_notes=?,status=? WHERE id=?')->execute([$ip?:null,$hostname?:null,(string)$input['operating_system'],(string)$input['control_panel'],trim((string)$input['virtualizor_vps_id'])?:null,trim((string)$input['provisioning_notes'])?:null,$status,$id]);$db->prepare("UPDATE service_orders so INNER JOIN vps_services v ON v.service_order_id=so.id SET so.status=IF(v.status='active','active','pending_fulfillment') WHERE v.id=?")->execute([$id]);
}
