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

/* The registrars this software can work with, and what each one needs to connect. */
function hudson_registrars(): array
{
    return [
        'enom' => ['label' => 'eNom', 'username' => 'Reseller username', 'token' => 'API token', 'secret' => '', 'sandbox' => false, 'help' => 'Turn on API access in your eNom reseller account and add this server’s IP address there.'],
        'dynadot' => ['label' => 'Dynadot', 'username' => '', 'token' => 'API key', 'secret' => 'API secret', 'sandbox' => true, 'help' => 'Find both under Tools, then API, in your Dynadot account. Registrations and renewals are paid from your Dynadot balance.'],
    ];
}

function hudson_registrar_label(?string $provider): string
{
    return hudson_registrars()[$provider ?? '']['label'] ?? 'the registrar';
}

function hudson_registrar_rows(bool $refresh = false): array
{
    static $rows = null;
    if ($rows === null || $refresh) {
        $rows = [];
        try {
            foreach (hudson_database()->query('SELECT * FROM domain_provider_settings ORDER BY id')->fetchAll() as $row) $rows[(string) $row['provider']] = $row;
        } catch (Throwable $exception) {
            error_log('HudsonBilling registrar settings could not be loaded: ' . $exception->getMessage());
        }
    }
    return $rows;
}

function hudson_registrar_connected(string $provider): bool
{
    $needs = hudson_registrars()[$provider] ?? null;
    $row = hudson_registrar_rows()[$provider] ?? [];
    return $needs && !empty($row['encrypted_token']) && ($needs['username'] === '' || !empty($row['username'])) && ($needs['secret'] === '' || !empty($row['encrypted_secret']));
}

/* Registrars that are connected and turned on. */
function hudson_registrars_active(): array
{
    return array_values(array_filter(array_keys(hudson_registrars()), static fn (string $provider): bool => !empty(hudson_registrar_rows()[$provider]['active']) && hudson_registrar_connected($provider)));
}

/* Where new domains are bought. With one registrar turned on, it is that one. */
function hudson_registrar_for_new(): string
{
    $active = hudson_registrars_active();
    return in_array(hudson_setting('domain_registrar'), $active, true) ? hudson_setting('domain_registrar') : ($active[0] ?? '');
}

/* Without a name this is the registrar for new domains. An existing domain always stays with the one that holds it. */
function hudson_domain_registrar(?string $provider = null): HudsonBilling\Services\Contracts\DomainRegistrar
{
    $provider = $provider ?: hudson_registrar_for_new();
    if ($provider === '') throw new RuntimeException('Domain registration is temporarily unavailable while the registrar connection is being configured.');
    if (!hudson_registrar_connected($provider)) throw new RuntimeException(hudson_registrar_label($provider) . ' is not connected. Add its login in Domain settings.');
    $row = hudson_registrar_rows()[$provider];
    require_once HUDSON_ROOT . '/app/Services/Contracts/DomainRegistrar.php';
    $token = hudson_domain_secret_decrypt((string) $row['encrypted_token']);
    if ($provider === 'dynadot') {
        require_once HUDSON_ROOT . '/app/Services/Dynadot/DynadotRegistrar.php';
        return new HudsonBilling\Services\Dynadot\DynadotRegistrar($token, hudson_domain_secret_decrypt((string) $row['encrypted_secret']), !empty($row['test_mode']));
    }
    require_once HUDSON_ROOT . '/app/Services/Enom/EnomRegistrar.php';
    return new HudsonBilling\Services\Enom\EnomRegistrar((string) $row['username'], $token, false);
}

function hudson_registrar_save(string $provider, array $input): void
{
    $needs = hudson_registrars()[$provider] ?? throw new InvalidArgumentException('Choose a registrar.');
    $row = hudson_registrar_rows()[$provider] ?? [];
    $keep = static fn (string $field, ?string $saved): ?string => trim((string) ($input[$field] ?? '')) !== '' ? hudson_domain_secret_encrypt(trim((string) $input[$field])) : $saved;
    $token = $keep('api_token', $row['encrypted_token'] ?? null);
    $secret = $needs['secret'] === '' ? null : $keep('api_secret', $row['encrypted_secret'] ?? null);
    $username = trim((string) ($input['username'] ?? ''));
    if (isset($input['active']) && (!$token || ($needs['secret'] !== '' && !$secret) || ($needs['username'] !== '' && $username === ''))) throw new InvalidArgumentException('Enter the ' . $needs['label'] . ' login before turning it on.');
    hudson_database()->prepare('UPDATE domain_provider_settings SET active=?,username=?,encrypted_token=?,encrypted_secret=?,test_mode=?,use_default_nameservers=? WHERE provider=?')
        ->execute([isset($input['active']) ? 1 : 0, $username ?: null, $token, $secret, $needs['sandbox'] && isset($input['test_mode']) ? 1 : 0, isset($input['use_default_nameservers']) ? 1 : 0, $provider]);
    hudson_registrar_rows(true);
}

/* A read-only check of the saved login. The result is kept for the settings and monitor pages. */
function hudson_registrar_test(string $provider): string
{
    $label = hudson_registrar_label($provider);
    $registrar = hudson_domain_registrar($provider);
    $problem = null;
    try {
        $registrar->testConnection();
    } catch (Throwable $exception) {
        $row = hudson_registrar_rows()[$provider];
        $private = array_filter([(string) $row['username'], hudson_domain_secret_decrypt((string) $row['encrypted_token']), !empty($row['encrypted_secret']) ? hudson_domain_secret_decrypt((string) $row['encrypted_secret']) : '']);
        $problem = preg_replace('/[^a-zA-Z0-9 .,:;_\[\]\/\-]/', '', str_ireplace($private, '[hidden]', str_replace($label . ': ', '', $exception->getMessage())));
        if (stripos($problem, 'party ID') !== false) $problem = 'the login was not recognized. Create a new API token once eNom has turned on API access.';
    }
    $details = $registrar->diagnostic();
    $message = substr(($problem === null ? 'Connected to ' . $label . '.' : $label . ' refused the test: ' . $problem) . ' HTTP ' . (int) ($details['http_status'] ?? 0) . ', ' . (int) ($details['elapsed_ms'] ?? 0) . ' ms.', 0, 500);
    hudson_database()->prepare('UPDATE domain_provider_settings SET last_test_status=?,last_test_message=?,last_test_at=NOW() WHERE provider=?')->execute([$problem === null ? 'success' : 'failed', $message, $provider]);
    if ($problem !== null) throw new RuntimeException($message);
    return $message;
}

function hudson_domain_search(array $domains): array
{
    $registrar=hudson_domain_registrar();$results=[];
    foreach($domains as$domain){try{$results[]=['domain'=>$domain,'available'=>$registrar->isAvailable($domain),'error'=>''];}catch(Throwable $e){$results[]=['domain'=>$domain,'available'=>null,'error'=>'Availability could not be confirmed.'];}}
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
    foreach(hudson_domain_tlds()as$tld){try{$costs=$registrar->prices($tld,hudson_currency());$retail=array_map('hudson_domain_retail_from_cost',$costs);$q=$db->prepare('UPDATE domain_prices SET enom_registration_cost=?,enom_transfer_cost=?,enom_renewal_cost=?,registration_price=?,transfer_price=?,renewal_price=?,synced_at=NOW() WHERE tld=?');$q->execute([$costs['registration'],$costs['transfer'],$costs['renewal'],$retail['registration'],$retail['transfer'],$retail['renewal'],$tld]);$synced[]=$tld;}catch(Throwable $e){$failed[]=$tld;}}
    hudson_domain_notify_admin('domain_prices_synced','Domain pricing synchronized',count($synced).' extensions updated. '.count($failed).' failed.',null,$adminId);
    return['synced'=>$synced,'failed'=>$failed];
}

function hudson_domain_order_create(int $userId,array $selections): int
{
    if(!$selections||count($selections)>10)throw new InvalidArgumentException('Choose between one and 10 domains.');$prices=hudson_domain_prices();$items=[];$clean=[];$registrar=hudson_domain_registrar();
    foreach($selections as$selection)hudson_domain_registration_parts((string)($selection['domain']??''),$prices);
    foreach($selections as$selection){$domain=hudson_domain_normalize((string)($selection['domain']??''));hudson_domain_assert_available_to_customer($domain,$userId);$kind=(string)($selection['kind']??'registration');if(!in_array($kind,['registration','transfer'],true))throw new InvalidArgumentException('Choose registration or transfer.');$years=$kind==='registration'?(int)($selection['years']??1):1;if($years<1||$years>10)throw new InvalidArgumentException('Choose a registration term from one to 10 years.');$tld=hudson_domain_tld($domain,$prices);if(!$tld)throw new InvalidArgumentException('That domain extension is not offered.');$authCode=trim((string)($selection['auth_code']??''));if($kind==='transfer'&&$authCode==='')throw new InvalidArgumentException('Enter the transfer key for '.$domain.'.');if($kind==='registration'&&!$registrar->isAvailable($domain))throw new RuntimeException($domain.' is no longer available.');$price=(float)$prices[$tld][$kind.'_price'];$privacy=!empty($selection['privacy']);$items[]=['product_type'=>'domain_'.$kind,'product_reference'=>$domain,'description'=>ucfirst($kind).': '.$domain.' · '.$years.' '.($years===1?'year':'years').' · Basic privacy included','quantity'=>$years,'unit_price'=>$price];if($privacy)$items[]=['product_type'=>'domain_privacy','product_reference'=>$domain,'description'=>'Advanced privacy: '.$domain.' · '.$years.' '.($years===1?'year':'years'),'quantity'=>$years,'unit_price'=>(float)$prices[$tld]['privacy_price']];$clean[]=['domain'=>$domain,'kind'=>$kind,'price'=>$price,'privacy'=>$privacy,'auth_code'=>$authCode,'years'=>$years];}
    $orderId=hudson_order_create($userId,$items,'pending_admin_approval','pay_later');$endUserIp=filter_var((string)($_SERVER['REMOTE_ADDR']??''),FILTER_VALIDATE_IP)?(string)$_SERVER['REMOTE_ADDR']:null;$db=hudson_database();$db->beginTransaction();try{foreach($clean as$row){$relationship=$row['kind']==='transfer'?'transferred':'registered';$status=$row['kind']==='transfer'?'transferring':'pending_admin_approval';$q=$db->prepare("INSERT INTO domains(user_id,domain_name,registration_relationship,registrar_provider,registration_status,dns_status,payment_status,privacy_selected,privacy_billing_status)VALUES(?,?,?,?,?,'pending_delegation','pending',?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");$q->execute([$userId,$row['domain'],$relationship,hudson_registrar_for_new(),$status,$row['privacy']?1:0,$row['privacy']?'pending':'not_selected']);$domainId=(int)$db->lastInsertId();$owner=$db->prepare('SELECT user_id FROM domains WHERE id=?');$owner->execute([$domainId]);if((int)$owner->fetchColumn()!==$userId)throw new RuntimeException('One selected domain is already attached to another account.');$encrypted=$row['auth_code']!==''?hudson_domain_secret_encrypt($row['auth_code']):null;$q=$db->prepare('INSERT INTO domain_orders(order_id,domain_id,user_id,order_type,status,idempotency_key,customer_price,markup,encrypted_auth_code,years,privacy_selected,end_user_ip)VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$orderId,$domainId,$userId,$row['kind'],'pending_payment',hash('sha256',$orderId.'|'.$domainId.'|'.$row['kind']),$row['price'],null,$encrypted,$row['years'],$row['privacy']?1:0,$endUserIp]);$db->prepare("INSERT IGNORE INTO dns_zones(domain_id,provider,provider_zone_id,status)VALUES(?,'powerdns',?,'pending')")->execute([$domainId,$row['domain'].'.']);hudson_domain_audit($domainId,$userId,'customer','domain_order_created',null,['order_id'=>$orderId,'type'=>$row['kind'],'privacy'=>$row['privacy'],'years'=>$row['years']],'store','pending');}$db->commit();}catch(Throwable $e){if($db->inTransaction())$db->rollBack();$db->prepare("UPDATE orders SET status='cancelled',failure_reason='Domain order setup failed' WHERE id=?")->execute([$orderId]);throw$e;}
    hudson_domain_notify_admin('domain_order_created','New domain order','A customer submitted an order containing '.count($clean).' domain service request(s).',null,$userId);
    return$orderId;
}

function hudson_domain_contact_validate(array $input): array
{
    $required=['first_name','last_name','email','phone','address1','city','state_province','postal_code','country_code'];$out=[];foreach($required as$key){$out[$key]=trim((string)($input[$key]??''));if($out[$key]==='')throw new InvalidArgumentException('Complete every required WHOIS contact field.');}$out['organization']=trim((string)($input['organization']??''));$out['address2']=trim((string)($input['address2']??''));if(!filter_var($out['email'],FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid WHOIS email address.');if(!preg_match('/^[A-Z]{2}$/',strtoupper($out['country_code'])))throw new InvalidArgumentException('Use a two-letter country code.');$out['country_code']=strtoupper($out['country_code']);$out['phone']=hudson_phone_for_storage($out['phone'],$out['country_code'])??$out['phone'];foreach($out as$key=>$value)$out[$key]=substr($value,0,in_array($key,['organization','address1','address2','email'],true)?190:100);return$out;
}

/* Sends one paid domain order to the registrar. Returns a note when the domain is fine but something else needs attention. */
function hudson_domain_order_approve(int $domainOrderId, int $adminId): string
{
    return hudson_with_lock('domain_order_' . $domainOrderId, 90, static fn (): string => hudson_domain_order_approve_now($domainOrderId, $adminId));
}

function hudson_domain_order_approve_now(int $domainOrderId, int $adminId): string
{
    $db = hudson_database();
    $query = $db->prepare("SELECT o.*,d.domain_name,d.auto_renew,d.registrar_provider,u.email AS account_email,c.first_name,c.last_name,c.organization,c.email,c.phone,c.address1,c.address2,c.city,c.state_province,c.postal_code,c.country_code,ord.status AS payment_order_status
        FROM domain_orders o INNER JOIN domains d ON d.id=o.domain_id INNER JOIN users u ON u.id=o.user_id INNER JOIN orders ord ON ord.id=o.order_id LEFT JOIN domain_contacts c ON c.domain_id=d.id
        WHERE o.id=? AND o.status='pending_admin_approval' LIMIT 1");
    $query->execute([$domainOrderId]);
    $order = $query->fetch();
    if (!$order || $order['payment_order_status'] !== 'paid') throw new RuntimeException('This domain order is not paid and ready for approval.');
    $type = (string) $order['order_type'];
    $new = in_array($type, ['registration', 'transfer'], true);
    if ($new && (empty($order['first_name']) || empty($order['address1']))) throw new RuntimeException('The customer must complete WHOIS contact details before approval.');
    $domain = (string) $order['domain_name'];
    $domainId = (int) $order['domain_id'];
    $years = max(1, (int) $order['years']);
    // A new domain goes to the registrar chosen now; anything else goes to the one that holds the domain.
    $provider = $new ? hudson_registrar_for_new() : (string) ($order['registrar_provider'] ?: hudson_registrar_for_new());
    $registrar = hudson_domain_registrar($provider);
    $options = ['privacy' => !empty($order['privacy_selected']), 'auto_renew' => !empty($order['auto_renew']), 'end_user_ip' => $order['end_user_ip'] ?: (string) ($_SERVER['REMOTE_ADDR'] ?? '')];
    $note = '';

    if ($type === 'registration') {
        // Already in the account means an earlier try went through and only the answer was lost.
        $reference = $registrar->expiration($domain) !== null ? $domain : $registrar->register($domain, $years, $order, hudson_domain_new_nameservers($provider), $options);
        $expires = $registrar->expiration($domain) ?? date('Y-m-d', strtotime('+' . $years . ' years'));
        $db->prepare("UPDATE domain_orders SET status='complete',provider_request_id=? WHERE id=?")->execute([$reference, $domainOrderId]);
        $db->prepare("UPDATE domains SET registrar_provider=?,registration_status='active',payment_status='paid',registrar_domain_id=?,privacy_billing_status=IF(privacy_selected=1,'paid','not_selected'),privacy_verified_status=IF(privacy_selected=1,'active','inactive'),actual_expiration_date=?,renewal_due_date=?,last_registrar_sync_at=NOW() WHERE id=?")
            ->execute([$provider, $reference, $expires, hudson_domain_renewal_due($expires), $domainId]);
        if (hudson_setting('powerdns_key') !== '') {
            try {
                hudson_dns_reset_defaults($domainId, $domain);
            } catch (Throwable $exception) {
                error_log('HudsonBilling could not create the DNS zone for ' . $domain . ': ' . $exception->getMessage());
                $note = $domain . ' is registered, but its DNS zone could not be created. Open DNS zones to create it.';
            }
        }
    } elseif ($type === 'transfer') {
        $reference = $registrar->transfer($domain, hudson_domain_secret_decrypt((string) $order['encrypted_auth_code']), $order, hudson_domain_new_nameservers($provider), $options);
        $db->prepare("UPDATE domain_orders SET status='processing',provider_request_id=?,encrypted_auth_code=NULL WHERE id=?")->execute([$reference, $domainOrderId]);
        $db->prepare("UPDATE domains SET registrar_provider=?,registration_status='transferring',payment_status='paid',registrar_domain_id=?,last_registrar_sync_at=NOW() WHERE id=?")->execute([$provider, $reference, $domainId]);
    } elseif ($type === 'privacy') {
        $reference = $registrar->addPrivacy($domain, $years);
        $db->prepare("UPDATE domain_orders SET status='complete',provider_request_id=? WHERE id=?")->execute([$reference, $domainOrderId]);
        $db->prepare("UPDATE domains SET privacy_selected=1,privacy_billing_status='paid',privacy_verified_status='active',last_registrar_sync_at=NOW() WHERE id=?")->execute([$domainId]);
    } elseif ($type === 'renewal') {
        // The date before the first try is kept, so a lost answer can never renew the domain twice.
        $now = $registrar->expiration($domain);
        $before = str_starts_with((string) $order['provider_request_id'], 'from:') ? substr((string) $order['provider_request_id'], 5) : $now;
        if ($before) $db->prepare('UPDATE domain_orders SET provider_request_id=? WHERE id=?')->execute(['from:' . $before, $domainOrderId]);
        $target = date('Y-m-d', strtotime(($before ?: 'today') . ' +' . $years . ' years'));
        $done = $before && $now && strtotime($now) >= strtotime($target . ' -10 days');
        $reference = $done ? $domain : $registrar->renew($domain, $years);
        $expires = $done ? $now : ($registrar->expiration($domain) ?? $target);
        $db->prepare("UPDATE domain_orders SET status='complete',provider_request_id=? WHERE id=?")->execute([$reference, $domainOrderId]);
        $db->prepare('UPDATE domains SET actual_expiration_date=?,renewal_due_date=?,last_registrar_sync_at=NOW() WHERE id=?')->execute([$expires, hudson_domain_renewal_due($expires), $domainId]);
    } else {
        throw new RuntimeException('That domain order type cannot be approved here.');
    }
    $label = hudson_registrar_label($provider);
    hudson_domain_audit($domainId, $adminId, 'admin', 'domain_order_approved', null, ['domain_order_id' => $domainOrderId, 'provider_request_id' => $reference, 'order_type' => $type], $provider);
    $message = ['registration' => $domain . ' is registered.', 'transfer' => 'The transfer of ' . $domain . ' has started. It can take several days.', 'privacy' => 'Privacy is on for ' . $domain . '.', 'renewal' => $domain . ' is renewed.'][$type];
    hudson_domain_send_notice((string) $order['account_email'], 'domain_order_approved', 'Domain order approved', $message, $domainId, (int) $order['user_id']);
    hudson_domain_notify_admin('domain_order_approved', 'Domain order submitted', $domain . ' was approved and submitted to ' . $label . '.', $domainId, (int) $order['user_id']);
    return $note;
}

/* A transfer is finished once the domain shows up in the registrar account. */
function hudson_domain_transfers_finish(): int
{
    $db = hudson_database();
    $finished = 0;
    foreach ($db->query("SELECT d.id,d.user_id,d.domain_name,d.registrar_provider,u.email FROM domains d INNER JOIN users u ON u.id=d.user_id WHERE d.registration_status='transferring' AND EXISTS(SELECT 1 FROM domain_orders o WHERE o.domain_id=d.id AND o.order_type='transfer' AND o.status='processing')")->fetchAll() as $row) {
        try {
            $expires = hudson_domain_registrar((string) $row['registrar_provider'])->expiration((string) $row['domain_name']);
        } catch (Throwable) {
            continue;
        }
        if ($expires === null || $expires <= date('Y-m-d')) continue;
        $db->prepare("UPDATE domains SET registration_status='active',actual_expiration_date=?,renewal_due_date=?,last_registrar_sync_at=NOW() WHERE id=?")->execute([$expires, hudson_domain_renewal_due($expires), (int) $row['id']]);
        $db->prepare("UPDATE domain_orders SET status='complete' WHERE domain_id=? AND order_type='transfer' AND status='processing'")->execute([(int) $row['id']]);
        hudson_domain_send_notice((string) $row['email'], 'domain_transferred', 'Domain transfer complete', $row['domain_name'] . ' has moved to us. It expires ' . date('F j, Y', strtotime($expires)) . '.', (int) $row['id'], (int) $row['user_id']);
        $finished++;
    }
    return $finished;
}

function hudson_domain_transfer_key_approve(int $requestId, int $adminId): void
{
    $db = hudson_database();
    $query = $db->prepare("SELECT r.*,d.domain_name,d.registration_status,d.registrar_provider,u.email FROM domain_service_requests r INNER JOIN domains d ON d.id=r.domain_id INNER JOIN users u ON u.id=r.user_id WHERE r.id=? AND r.request_type='transfer_code' AND r.status='pending' LIMIT 1");
    $query->execute([$requestId]);
    $request = $query->fetch();
    if (!$request || $request['registration_status'] !== 'active') throw new RuntimeException('That transfer-key request is no longer valid.');
    $key = hudson_domain_registrar((string) $request['registrar_provider'])->transferKey((string) $request['domain_name']);
    $db->prepare("UPDATE domain_service_requests SET status='completed',encrypted_result=?,valid_at=NOW(),expires_at=DATE_ADD(NOW(),INTERVAL 7 DAY),admin_user_id=? WHERE id=?")->execute([hudson_domain_secret_encrypt($key), $adminId, $requestId]);
    hudson_domain_audit((int) $request['domain_id'], $adminId, 'admin', 'transfer_code_approved', null, ['request_id' => $requestId], (string) $request['registrar_provider']);
    hudson_domain_send_notice((string) $request['email'], 'transfer_code_approved', 'Transfer key approved', 'Your transfer key is ready in Account Manager.', (int) $request['domain_id'], (int) $request['user_id']);
}

function hudson_dns_reset_defaults(int $domainId,string $domain): void
{
    $dns=hudson_dns_provider();$zone=$dns->zone($domain);if(!$zone){$dns->createZone($domain,hudson_domain_default_records($domain));}
    else{foreach(hudson_dns_supported_rrsets($zone)as$record){$key=$record['name'].'|'.$record['type'];$sets[$key]=[$record['name'],$record['type']];}foreach($sets??[]as[$name,$type])$dns->deleteRecordSet($domain,$name,$type);foreach(hudson_domain_default_records($domain)as$rrset)if($rrset['type']!=='SOA')$dns->replaceRecordSet($domain,$rrset['name'],$rrset['type'],array_map(static fn($record)=>['ttl'=>$rrset['ttl'],'content'=>$record['content']],$rrset['records']));}
    if(!$dns->validateZone($domain)['valid'])throw new RuntimeException('PowerDNS could not validate the reset zone.');hudson_database()->prepare("UPDATE dns_zones SET status='active',last_validated_at=NOW() WHERE domain_id=?")->execute([$domainId]);
}
