<?php
declare(strict_types=1);

/* Extensions this store sells, including hidden ones, for the price sync. */
function hudson_domain_tlds(): array
{
    return array_map('strval',hudson_database()->query('SELECT tld FROM domain_prices ORDER BY tld')->fetchAll(PDO::FETCH_COLUMN));
}

function hudson_domain_prices(): array
{
    $prices=[];
    try{foreach(hudson_database()->query("SELECT * FROM domain_prices WHERE active=1 ORDER BY FIELD(tld,'com','net','org','info','biz','co.uk','us','me','site','online'),tld")->fetchAll()as$row)$prices[(string)$row['tld']]=$row;}catch(Throwable $e){}
    return$prices;
}

function hudson_domain_tld(string $domain,array $prices): ?string
{
    $domain=strtolower(rtrim($domain,'.'));$matches=[];
    foreach(array_keys($prices)as$tld)if(str_ends_with($domain,'.'.$tld))$matches[]=$tld;
    if(!$matches)return null;usort($matches,static fn($a,$b)=>strlen($b)<=>strlen($a));return$matches[0];
}

function hudson_domain_registration_parts(string $domain,array $prices): array
{
    $domain=hudson_domain_normalize($domain);$tld=hudson_domain_tld($domain,$prices);
    if(!$tld)throw new InvalidArgumentException('That domain extension is not offered.');
    $sld=substr($domain,0,-strlen('.'.$tld));
    if($sld===''||str_contains($sld,'.'))throw new InvalidArgumentException('Enter a registrable domain name without a subdomain.');
    return['domain'=>$domain,'sld'=>$sld,'tld'=>$tld];
}

function hudson_domain_input_list(string $input,array $prices): array
{
    $raw=preg_split('/[\s,;]+/',strtolower(trim($input)),-1,PREG_SPLIT_NO_EMPTY)?:[];
    if(!$raw)throw new InvalidArgumentException('Enter at least one domain name.');if(count($raw)>10)throw new InvalidArgumentException('You can check up to 10 domains at a time.');
    $domains=[];foreach($raw as$value){$value=preg_replace('#^https?://#','',$value);$value=explode('/',(string)$value,2)[0];$domain=hudson_domain_normalize((string)$value);try{$parts=hudson_domain_registration_parts($domain,$prices);}catch(InvalidArgumentException$e){throw new InvalidArgumentException(str_contains($e->getMessage(),'extension')?$domain.' uses a domain extension that is not offered yet.':$e->getMessage());}$domains[$parts['domain']]=$parts['domain'];}
    return array_values($domains);
}

function hudson_domain_human_required(int $incoming=0): bool
{
    $count=(int)($_SESSION['domain_search_count']??0);$required=!empty($_SESSION['domain_human_required']);
    if($incoming>0&&$count+$incoming>20){$_SESSION['domain_human_required']=true;$required=true;}
    return$required;
}

function hudson_domain_human_confirm(): void
{
    $_SESSION['domain_search_count']=0;$_SESSION['domain_human_required']=false;$_SESSION['domain_human_confirmed_at']=time();
}

function hudson_domain_search_count_add(int $count): void
{
    $_SESSION['domain_search_count']=min(20,(int)($_SESSION['domain_search_count']??0)+max(0,$count));if((int)$_SESSION['domain_search_count']>=20)$_SESSION['domain_human_required']=true;
}

function hudson_domain_registrar(): HudsonBilling\Services\Contracts\DomainRegistrar
{
    $settings=hudson_database()->query('SELECT * FROM domain_provider_settings WHERE id=1')->fetch();
    if(!$settings||empty($settings['active'])||empty($settings['username'])||empty($settings['encrypted_token']))throw new RuntimeException('Domain registration is temporarily unavailable while the registrar connection is being configured.');
    require_once HUDSON_ROOT.'/app/Services/Contracts/DomainRegistrar.php';require_once HUDSON_ROOT.'/app/Services/Enom/EnomRegistrar.php';
    return new HudsonBilling\Services\Enom\EnomRegistrar((string)$settings['username'],hudson_domain_secret_decrypt((string)$settings['encrypted_token']),false);
}

function hudson_domain_is_available(array $response): bool
{
    $code=(int)($response['RRPCode']??0);$text=strtolower(trim((string)($response['RRPText']??'')));
    return $code===210||($code===0&&$text==='domain available');
}

function hudson_domain_search(array $domains): array
{
    $registrar=hudson_domain_registrar();$results=[];
    foreach($domains as$domain){try{$response=$registrar->checkAvailability($domain);$results[]=['domain'=>$domain,'available'=>hudson_domain_is_available($response),'error'=>''];}catch(Throwable $e){$results[]=['domain'=>$domain,'available'=>null,'error'=>'Availability could not be confirmed.'];}}
    return$results;
}

function hudson_domain_admin_email(): string
{
    return hudson_admin_email();
}

/* Sends one notice and records the delivery. Used for all customer and admin notices, not only domains. */
function hudson_domain_send_notice(string $recipient,string $event,string $subject,string $message,?int $domainId=null,?int $userId=null,string $url=''): bool
{
    if(!filter_var($recipient,FILTER_VALIDATE_EMAIL))return false;
    $url=$url?:hudson_site_url('account/');
    $sent=hudson_mail($recipient,substr($subject,0,190),$message."\n\n".$url."\n",hudson_mail_html($subject,'<p>'.nl2br(hudson_escape($message)).'</p>','Open account',$url));
    try{hudson_database()->prepare('INSERT INTO domain_notification_log(domain_id,user_id,event_type,recipient,subject,delivery_status,error_message)VALUES(?,?,?,?,?,?,?)')->execute([$domainId,$userId,substr($event,0,100),$recipient,substr($subject,0,190),$sent?'sent':'failed',$sent?null:'PHP mail returned false']);}catch(Throwable $e){}
    return$sent;
}

function hudson_domain_notify_admin(string $event,string $subject,string $message,?int $domainId=null,?int $userId=null,string $url=''): bool
{
    return hudson_domain_send_notice(hudson_domain_admin_email(),$event,$subject,$message,$domainId,$userId,$url?:hudson_site_url(hudson_admin_url(['view'=>'domains'])));
}

function hudson_domain_retail_from_cost(float $cost): float{return hudson_domain_retail_price($cost);}

function hudson_domain_sync_prices(int $adminId): array
{
    $registrar=hudson_domain_registrar();$synced=[];$failed=[];$db=hudson_database();
    foreach(hudson_domain_tlds()as$tld){$costs=[];try{foreach(['registration'=>10,'transfer'=>19,'renewal'=>16]as$kind=>$productType){$reply=$registrar->getWholesalePrice($tld,$productType);$value=(float)($reply['productprice']['price']??$reply['ProductPrice']['Price']??0);if($value<=0)throw new RuntimeException('No price returned.');$costs[$kind]=$value;}$retail=array_map('hudson_domain_retail_from_cost',$costs);$q=$db->prepare('UPDATE domain_prices SET enom_registration_cost=?,enom_transfer_cost=?,enom_renewal_cost=?,registration_price=?,transfer_price=?,renewal_price=?,synced_at=NOW() WHERE tld=?');$q->execute([$costs['registration'],$costs['transfer'],$costs['renewal'],$retail['registration'],$retail['transfer'],$retail['renewal'],$tld]);$synced[]=$tld;}catch(Throwable $e){$failed[]=$tld;}}
    hudson_domain_notify_admin('domain_prices_synced','Domain pricing synchronized',count($synced).' extensions updated. '.count($failed).' failed.',null,$adminId);
    return['synced'=>$synced,'failed'=>$failed];
}

function hudson_domain_order_create(int $userId,array $selections): int
{
    if(!$selections||count($selections)>10)throw new InvalidArgumentException('Choose between one and 10 domains.');$prices=hudson_domain_prices();$items=[];$clean=[];$registrar=hudson_domain_registrar();
    foreach($selections as$selection)hudson_domain_registration_parts((string)($selection['domain']??''),$prices);
    foreach($selections as$selection){$domain=hudson_domain_normalize((string)($selection['domain']??''));hudson_domain_assert_available_to_customer($domain,$userId);$kind=(string)($selection['kind']??'registration');if(!in_array($kind,['registration','transfer'],true))throw new InvalidArgumentException('Choose registration or transfer.');$years=$kind==='registration'?(int)($selection['years']??1):1;if($years<1||$years>10)throw new InvalidArgumentException('Choose a registration term from one to 10 years.');$tld=hudson_domain_tld($domain,$prices);if(!$tld)throw new InvalidArgumentException('That domain extension is not offered.');$authCode=trim((string)($selection['auth_code']??''));if($kind==='transfer'&&$authCode==='')throw new InvalidArgumentException('Enter the transfer key for '.$domain.'.');if($kind==='registration'&&!hudson_domain_is_available($registrar->checkAvailability($domain)))throw new RuntimeException($domain.' is no longer available.');$price=(float)$prices[$tld][$kind.'_price'];$privacy=!empty($selection['privacy']);$items[]=['product_type'=>'domain_'.$kind,'product_reference'=>$domain,'description'=>ucfirst($kind).': '.$domain.' · '.$years.' '.($years===1?'year':'years').' · Basic privacy included','quantity'=>$years,'unit_price'=>$price];if($privacy)$items[]=['product_type'=>'domain_privacy','product_reference'=>$domain,'description'=>'Advanced privacy: '.$domain.' · '.$years.' '.($years===1?'year':'years'),'quantity'=>$years,'unit_price'=>(float)$prices[$tld]['privacy_price']];$clean[]=['domain'=>$domain,'kind'=>$kind,'price'=>$price,'privacy'=>$privacy,'auth_code'=>$authCode,'years'=>$years];}
    $orderId=hudson_order_create($userId,$items,'pending_admin_approval','pay_later');$endUserIp=filter_var((string)($_SERVER['REMOTE_ADDR']??''),FILTER_VALIDATE_IP)?(string)$_SERVER['REMOTE_ADDR']:null;$db=hudson_database();$db->beginTransaction();try{foreach($clean as$row){$relationship=$row['kind']==='transfer'?'transferred':'registered';$status=$row['kind']==='transfer'?'transferring':'pending_admin_approval';$q=$db->prepare("INSERT INTO domains(user_id,domain_name,registration_relationship,registrar_provider,registration_status,dns_status,payment_status,privacy_selected,privacy_billing_status)VALUES(?,? ,?,'enom',?,'pending_delegation','pending',?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");$q->execute([$userId,$row['domain'],$relationship,$status,$row['privacy']?1:0,$row['privacy']?'pending':'not_selected']);$domainId=(int)$db->lastInsertId();$owner=$db->prepare('SELECT user_id FROM domains WHERE id=?');$owner->execute([$domainId]);if((int)$owner->fetchColumn()!==$userId)throw new RuntimeException('One selected domain is already attached to another account.');$encrypted=$row['auth_code']!==''?hudson_domain_secret_encrypt($row['auth_code']):null;$q=$db->prepare('INSERT INTO domain_orders(order_id,domain_id,user_id,order_type,status,idempotency_key,customer_price,markup,encrypted_auth_code,years,privacy_selected,end_user_ip)VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$orderId,$domainId,$userId,$row['kind'],'pending_payment',hash('sha256',$orderId.'|'.$domainId.'|'.$row['kind']),$row['price'],null,$encrypted,$row['years'],$row['privacy']?1:0,$endUserIp]);$db->prepare("INSERT IGNORE INTO dns_zones(domain_id,provider,provider_zone_id,status)VALUES(?,'powerdns',?,'pending')")->execute([$domainId,$row['domain'].'.']);hudson_domain_audit($domainId,$userId,'customer','domain_order_created',null,['order_id'=>$orderId,'type'=>$row['kind'],'privacy'=>$row['privacy'],'years'=>$row['years']],'store','pending');}$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$db->prepare("UPDATE orders SET status='cancelled',failure_reason='Domain order setup failed' WHERE id=?")->execute([$orderId]);throw$e;}
    hudson_domain_notify_admin('domain_order_created','New domain order','A customer submitted an order containing '.count($clean).' domain service request(s).',null,$userId);
    return$orderId;
}

function hudson_domain_contact_validate(array $input): array
{
    $required=['first_name','last_name','email','phone','address1','city','state_province','postal_code','country_code'];$out=[];foreach($required as$key){$out[$key]=trim((string)($input[$key]??''));if($out[$key]==='')throw new InvalidArgumentException('Complete every required WHOIS contact field.');}$out['organization']=trim((string)($input['organization']??''));$out['address2']=trim((string)($input['address2']??''));if(!filter_var($out['email'],FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid WHOIS email address.');if(!preg_match('/^[A-Z]{2}$/',strtoupper($out['country_code'])))throw new InvalidArgumentException('Use a two-letter country code.');$out['country_code']=strtoupper($out['country_code']);$out['phone']=hudson_phone_for_storage($out['phone'],$out['country_code'])??$out['phone'];foreach($out as$key=>$value)$out[$key]=substr($value,0,in_array($key,['organization','address1','address2','email'],true)?190:100);return$out;
}

function hudson_domain_contact_enom_payload(array $contact): array
{
    $map=['FirstName'=>'first_name','LastName'=>'last_name','OrganizationName'=>'organization','EmailAddress'=>'email','Phone'=>'phone','Address1'=>'address1','Address2'=>'address2','City'=>'city','StateProvince'=>'state_province','PostalCode'=>'postal_code','Country'=>'country_code'];$payload=[];foreach(['Registrant','Admin','Tech','AuxBilling']as$prefix){foreach($map as$suffix=>$key)if(($contact[$key]??'')!=='')$payload[$prefix.$suffix]=$contact[$key];if(($contact['organization']??'')!=='')$payload[$prefix.'JobTitle']='Domain owner';}return$payload;
}

function hudson_dns_reset_defaults(int $domainId,string $domain): void
{
    $dns=hudson_dns_provider();$zone=$dns->zone($domain);if(!$zone){$dns->createZone($domain,hudson_domain_default_records($domain));}
    else{foreach(hudson_dns_supported_rrsets($zone)as$record){$key=$record['name'].'|'.$record['type'];$sets[$key]=[$record['name'],$record['type']];}foreach($sets??[]as[$name,$type])$dns->deleteRecordSet($domain,$name,$type);foreach(hudson_domain_default_records($domain)as$rrset)if($rrset['type']!=='SOA')$dns->replaceRecordSet($domain,$rrset['name'],$rrset['type'],array_map(static fn($record)=>['ttl'=>$rrset['ttl'],'content'=>$record['content']],$rrset['records']));}
    if(!$dns->validateZone($domain)['valid'])throw new RuntimeException('PowerDNS could not validate the reset zone.');hudson_database()->prepare("UPDATE dns_zones SET status='active',last_validated_at=NOW() WHERE domain_id=?")->execute([$domainId]);
}
