<?php
declare(strict_types=1);

function hudson_domain_normalize(string $domain): string
{
    $domain=strtolower(rtrim(trim($domain),'.'));
    if(!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',$domain)) throw new InvalidArgumentException('Enter a valid domain name.');
    return $domain;
}
function hudson_blocked_domains(): array
{
    try{return hudson_database()->query('SELECT id,domain_name,created_at FROM blocked_domains ORDER BY domain_name')->fetchAll();}catch(Throwable $e){return[];}
}
function hudson_domain_assert_not_blocked(string $domain): void
{
    $domain=strtolower(rtrim(trim($domain),'.'));if($domain==='')return;
    try{$q=hudson_database()->prepare("SELECT domain_name FROM blocked_domains WHERE ?=domain_name OR ? LIKE CONCAT('%.',domain_name) LIMIT 1");$q->execute([$domain,$domain]);if($q->fetchColumn())throw new RuntimeException('That domain cannot be used for a new service.');}catch(PDOException $e){if((string)$e->getCode()!=='42S02')throw$e;}
}
function hudson_blocked_domain_add(string $domain,int $adminId): void
{
    $domain=hudson_domain_normalize($domain);$db=hudson_database();
    $checks=['SELECT 1 FROM blocked_domains WHERE domain_name=? LIMIT 1','SELECT 1 FROM domains WHERE domain_name=? LIMIT 1','SELECT 1 FROM service_orders WHERE requested_domain=? AND status<>\'cancelled\' LIMIT 1','SELECT 1 FROM hosting_accounts WHERE primary_domain=? AND status<>\'cancelled\' LIMIT 1'];
    foreach($checks as$sql){$q=$db->prepare($sql);$q->execute([$domain]);if($q->fetchColumn())throw new RuntimeException('That domain is already in the system.');}
    $db->prepare('INSERT INTO blocked_domains(domain_name,created_by)VALUES(?,?)')->execute([$domain,$adminId]);
}
function hudson_blocked_domain_remove(int $id): void
{
    if($id<1)throw new InvalidArgumentException('Choose a blocked domain to remove.');hudson_database()->prepare('DELETE FROM blocked_domains WHERE id=?')->execute([$id]);
}
function hudson_domain_assert_available_to_customer(string $domain,int $userId): void
{
    $domain=hudson_domain_normalize($domain);hudson_domain_assert_not_blocked($domain);$db=hudson_database();
    $checks=[
        "SELECT user_id FROM domains WHERE domain_name=? LIMIT 1",
        "SELECT so.user_id FROM service_orders so INNER JOIN orders o ON o.id=so.order_id WHERE so.requested_domain=? AND so.status<>'cancelled' AND o.status NOT IN('cancelled','refunded') LIMIT 1",
        "SELECT user_id FROM hosting_accounts WHERE primary_domain=? AND status<>'cancelled' LIMIT 1",
    ];
    foreach($checks as$sql){$q=$db->prepare($sql);$q->execute([$domain]);$owner=(int)($q->fetchColumn()?:0);if($owner>0&&$owner!==$userId)throw new RuntimeException('That domain is already used by another customer account.');}
}
function hudson_domain_retail_price(float $cost): float
{
    if($cost<0) throw new InvalidArgumentException('Domain cost cannot be negative.');
    $marked=$cost*1.20; return ceil($marked-0.95-0.000001)+0.95;
}
function hudson_domain_renewal_due(string $expiration): string { return (new DateTimeImmutable($expiration))->modify('-14 days')->format('Y-m-d'); }
function hudson_domain_record_validate(array $input,string $zone): array
{
    $types=['A','AAAA','CNAME','MX','TXT','CAA','SRV','NS']; $type=strtoupper(trim((string)($input['type']??''))); if(!in_array($type,$types,true)) throw new InvalidArgumentException('Unsupported DNS record type.');
    $name=strtolower(trim((string)($input['name']??'@'))); if($name==='@')$name=$zone; elseif(!str_ends_with($name,'.'.$zone)&&$name!==$zone)$name.='.'.$zone; if($type==='SRV'){if(!preg_match('/^_[a-z0-9-]+\._(?:tcp|udp|tls)\.(?:[a-z0-9-]+\.)+[a-z]{2,63}$/i',$name))throw new InvalidArgumentException('Enter a valid SRV record name.');}else{$name=hudson_domain_normalize($name);}
    $ttl=filter_var($input['ttl']??3600,FILTER_VALIDATE_INT,['options'=>['min_range'=>60,'max_range'=>604800]]); if($ttl===false)throw new InvalidArgumentException('TTL must be between 60 and 604800 seconds.');
    $value=trim((string)($input['value']??''));$priority=isset($input['priority'])&&$input['priority']!==''?filter_var($input['priority'],FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>65535]]):null;
    $valid=match($type){'A'=>filter_var($value,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false,'AAAA'=>filter_var($value,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)!==false,'CNAME','NS'=>preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\.?$/i',$value)===1,'MX'=>$priority!==false&&$priority!==null&&preg_match('/^(?:[a-z0-9-]+\.)+[a-z]{2,63}\.?$/i',$value)===1,'TXT'=>$value!==''&&strlen($value)<=4096,'CAA'=>preg_match('/^(?:0|[1-9]\d?)\s+(?:issue|issuewild|iodef)\s+"[^"]+"$/i',$value)===1,'SRV'=>preg_match('/^\d{1,5}\s+\d{1,5}\s+\d{1,5}\s+(?:[a-z0-9-]+\.)+[a-z]{2,63}\.?$/i',$value)===1,default=>false};
    if(!$valid)throw new InvalidArgumentException('Enter a valid '.$type.' record value.'); if(in_array($type,['CNAME','NS','MX'],true))$value=rtrim(strtolower($value),'.').'.'; if($type==='MX')$value=$priority.' '.$value;
    return['name'=>rtrim($name,'.').'.','type'=>$type,'ttl'=>(int)$ttl,'content'=>$value];
}
function hudson_domain_default_records(string $domain,?string $serverIp=null): array
{
    $d=rtrim(hudson_domain_normalize($domain),'.').'.';$serial=(int)gmdate('Ymd').'01';$ns=hudson_nameservers();if(count($ns)<2)throw new RuntimeException('Add your two nameservers in Settings before creating DNS zones.');$nsRecords=array_map(static fn(string $host):array=>['content'=>rtrim(strtolower($host),'.').'.','disabled'=>false],$ns);$sets=[['name'=>$d,'type'=>'SOA','ttl'=>3600,'records'=>[['content'=>$nsRecords[0]['content'].' hostmaster.'.$d.' '.$serial.' 10800 3600 604800 3600','disabled'=>false]]],['name'=>$d,'type'=>'NS','ttl'=>3600,'records'=>$nsRecords],['name'=>'www.'.$d,'type'=>'CNAME','ttl'=>3600,'records'=>[['content'=>$d,'disabled'=>false]]]];
    if($serverIp&&filter_var($serverIp,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4))$sets[]=['name'=>$d,'type'=>'A','ttl'=>3600,'records'=>[['content'=>$serverIp,'disabled'=>false]]];return$sets;
}
/* Domain search and sales only show once eNom is connected and turned on. */
function hudson_domains_enabled(): bool
{
    static $enabled=null;
    if($enabled===null)try{$enabled=(bool)hudson_database()->query('SELECT active FROM domain_provider_settings WHERE id=1')->fetchColumn();}catch(Throwable $exception){$enabled=false;}
    return$enabled;
}

/* Nameservers for a new registration: yours from Settings, or the registrar's own. */
function hudson_domain_nameserver_payload(): array
{
    $nameservers=hudson_nameservers();
    $useDefault=(bool)hudson_database()->query('SELECT use_default_nameservers FROM domain_provider_settings WHERE id=1')->fetchColumn();
    return$useDefault||count($nameservers)<2?['UseDNS'=>'default']:['NS1'=>$nameservers[0],'NS2'=>$nameservers[1]];
}

function hudson_dns_provider(): HudsonBilling\Services\Contracts\DnsProvider
{
    require_once HUDSON_ROOT.'/app/Services/Contracts/DnsProvider.php';require_once HUDSON_ROOT.'/app/Services/PowerDns/PowerDnsProvider.php';$config=hudson_config('config')['api'];return new HudsonBilling\Services\PowerDns\PowerDnsProvider((string)$config['powerdns_url'],(string)$config['powerdns_key']);
}
function hudson_dns_supported_rrsets(?array $zone): array
{
    if(!$zone)return[];$supported=array_fill_keys(['A','AAAA','CNAME','MX','TXT','CAA','SRV','NS'],true);$rows=[];foreach((array)($zone['rrsets']??[])as$rrset){$type=strtoupper((string)($rrset['type']??''));if(!isset($supported[$type]))continue;foreach((array)($rrset['records']??[])as$record)$rows[]=['name'=>(string)($rrset['name']??''),'type'=>$type,'ttl'=>(int)($rrset['ttl']??3600),'content'=>(string)($record['content']??''),'disabled'=>(bool)($record['disabled']??false)];}return$rows;
}
function hudson_domain_can_manage(array $user,int $domainId): bool
{
    if(($user['role']??'')==='admin')return true;$s=hudson_database()->prepare("SELECT 1 FROM domains d LEFT JOIN domain_hosting_links l ON l.domain_id=d.id LEFT JOIN hosting_accounts h ON h.id=l.hosting_account_id AND h.status='active' WHERE d.id=? AND (d.user_id=? OR h.user_id=?) LIMIT 1");$s->execute([$domainId,(int)$user['id'],(int)$user['id']]);return(bool)$s->fetchColumn();
}
function hudson_domains_for_user(int $userId): array { $s=hudson_database()->prepare("SELECT DISTINCT d.*,h.service_name AS hosting_name,s.hostname AS server_hostname FROM domains d LEFT JOIN domain_hosting_links l ON l.domain_id=d.id LEFT JOIN hosting_accounts h ON h.id=l.hosting_account_id LEFT JOIN hosting_servers s ON s.id=h.server_id WHERE d.user_id=? OR (h.user_id=? AND h.status='active') ORDER BY d.domain_name");$s->execute([$userId,$userId]);return$s->fetchAll(); }
function hudson_domain_audit(int $domainId,?int $actorId,string $role,string $action,mixed $old,mixed $new,string $provider,string $result='success',?string $requestId=null,?string $failure=null): void
{
    $redact=static function(mixed$v):mixed{if(!is_array($v))return$v;foreach($v as$k=>$x)$v[$k]=preg_match('/token|secret|password|authorization|epp/i',(string)$k)?'[REDACTED]':$x;return$v;};$s=hudson_database()->prepare('INSERT INTO domain_change_history(domain_id,actor_user_id,actor_role,action,previous_value,new_value,provider,provider_request_id,result,failure_reason) VALUES(?,?,?,?,?,?,?,?,?,?)');$s->execute([$domainId,$actorId,$role,$action,json_encode($redact($old)),json_encode($redact($new)),$provider,$requestId,$result,$failure]);
}
function hudson_domain_settings_defaults(): array{return['active'=>false,'username'=>'','token_saved'=>false,'test_mode'=>false,'disable_irtp'=>false,'use_default_nameservers'=>false,'never_send_privacy'=>false,'require_admin_approval'=>true];}
function hudson_domain_registration_ready(array $order): bool { return ($order['status']??'')==='pending_admin_approval'&&($order['payment_status']??'')==='paid'&&!empty($order['admin_approved']); }
function hudson_domain_enom_payload(array $input): array { $privacy=false;foreach(array_keys($input)as$key)if(preg_match('/privacy|whoisguard|idprotect/i',(string)$key)){$privacy=$privacy||in_array(strtolower((string)$input[$key]),['1','true','yes','on','enable','enabled'],true);unset($input[$key]);}if($privacy)$input['IDProtect']='on';return$input; }
function hudson_domain_payment_failure_state(int $attempt,DateTimeImmutable $now): array { return $attempt<2?['status'=>'pending_payment','retry_at'=>$now->modify('+5 days')->format('Y-m-d H:i:s'),'dns_action'=>'none','registrar_action'=>'none']:['status'=>'past_due','retry_at'=>null,'dns_action'=>'none','registrar_action'=>'none']; }
function hudson_domain_secret_key(): string
{
    $key=(string)(hudson_local_config()['app_key']??'');
    if(strlen($key)<32)throw new RuntimeException('app_key is missing from config/local.php. Restore it from your backup.');
    return$key;
}
function hudson_domain_secret_encrypt(string $plain): string
{
    $key=hudson_domain_secret_key();$nonce=random_bytes(12);$tag='';$cipher=openssl_encrypt($plain,'aes-256-gcm',hash('sha256',$key,true),OPENSSL_RAW_DATA,$nonce,$tag);if(!is_string($cipher))throw new RuntimeException('That value could not be encrypted.');return base64_encode($nonce.$tag.$cipher);
}
function hudson_domain_secret_decrypt(string $encoded): string
{
    $key=hudson_domain_secret_key();$raw=base64_decode($encoded,true);if($raw===false||strlen($raw)<29)throw new RuntimeException('A saved secret cannot be read.');$plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',hash('sha256',$key,true),OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16));if(!is_string($plain))throw new RuntimeException('A saved secret cannot be read. Restore the original app_key in config/local.php.');return$plain;
}
