<?php
declare(strict_types=1);
namespace HudsonBilling\Services\Enom;
use HudsonBilling\Services\Contracts\DomainRegistrar;
use RuntimeException;
final class EnomRegistrar implements DomainRegistrar
{
    private array $lastDiagnostic=[];
    public function __construct(private string $username, private string $token, private bool $testMode=false,private string $baseUrl='') {}
    private function request(string $command,array $parameters=[]): array
    {
        if($this->username===''||$this->token==='') throw new RuntimeException('eNom is not configured.');
        $endpoint=$this->baseUrl!==''?$this->baseUrl:($this->testMode?'https://resellertest.enom.com/interface.asp':'https://reseller.enom.com/interface.asp');
        $query=array_merge(['UID'=>$this->username,'PW'=>$this->token,'Command'=>$command,'ResponseType'=>'XML'],$parameters);
        $h=curl_init($endpoint);$options=[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>http_build_query($query,'','&',PHP_QUERY_RFC3986),CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_USERAGENT=>'HudsonBilling'];$caBundle=(string)(getenv('HUDSON_CA_BUNDLE')?:'');if($caBundle!==''&&is_file($caBundle))$options[CURLOPT_CAINFO]=$caBundle;curl_setopt_array($h,$options);
        $body=curl_exec($h);$status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE);$error=curl_error($h);$this->lastDiagnostic=['http_status'=>$status,'local_ip'=>(string)curl_getinfo($h,CURLINFO_LOCAL_IP),'remote_ip'=>(string)curl_getinfo($h,CURLINFO_PRIMARY_IP),'elapsed_ms'=>(int)round((float)curl_getinfo($h,CURLINFO_TOTAL_TIME)*1000),'test_mode'=>$this->testMode];curl_close($h);
        if(!is_string($body)||$status<200||$status>=300){if(stripos($error,'certificate')!==false||stripos($error,'issuer certificate')!==false)throw new RuntimeException('The server cannot verify eNom TLS. Install or configure a current CA certificate bundle for PHP cURL.');throw new RuntimeException('The registrar request failed'.($error!==''?': '.$error:'.'));}
        $previous=libxml_use_internal_errors(true);$xml=simplexml_load_string($body,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOCDATA);libxml_clear_errors();libxml_use_internal_errors($previous);if(!$xml instanceof \SimpleXMLElement)throw new RuntimeException('The registrar returned an unreadable XML response.');
        $result=json_decode(json_encode($xml,JSON_THROW_ON_ERROR),true,512,JSON_THROW_ON_ERROR);if(!is_array($result))throw new RuntimeException('The registrar returned an unreadable XML response.');
        if((int)($result['ErrCount']??0)>0){$errors=$result['errors']??[];$message=is_array($errors)?(string)($errors['Err1']??reset($errors)??''):(string)$errors;throw new RuntimeException($message!==''?$message:'The registrar rejected the request.');}
        return $result;
    }
    private static function parts(string $domain):array{$labels=explode('.',strtolower($domain),2);return['SLD'=>$labels[0]??'','TLD'=>$labels[1]??''];}
    private static function find(array $reply,string $name): string{$found='';array_walk_recursive($reply,static function($value,$key)use($name,&$found):void{if($found===''&&strcasecmp((string)$key,$name)===0)$found=trim((string)$value);});return$found;}
    private static function contactFields(array $contact): array
    {
        [$callingCode,$number]=hudson_phone_parts((string)$contact['phone'],(string)$contact['country_code']);$contact['phone']='+'.$callingCode.'.'.$number;
        $map=['FirstName'=>'first_name','LastName'=>'last_name','OrganizationName'=>'organization','EmailAddress'=>'email','Phone'=>'phone','Address1'=>'address1','Address2'=>'address2','City'=>'city','StateProvince'=>'state_province','PostalCode'=>'postal_code','Country'=>'country_code'];$fields=[];
        foreach(['Registrant','Admin','Tech','AuxBilling']as$prefix){foreach($map as$suffix=>$key)if(($contact[$key]??'')!=='')$fields[$prefix.$suffix]=$contact[$key];if(($contact['organization']??'')!=='')$fields[$prefix.'JobTitle']='Domain owner';}
        return$fields;
    }
    private static function nameserverFields(array $nameservers): array{$fields=[];foreach(array_values($nameservers)as$i=>$host)$fields['NS'.($i+1)]=$host;return$fields?:['UseDNS'=>'default'];}
    private static function confirmed(array $reply,string $message): string
    {
        $id=self::find($reply,'OrderID');$code=self::find($reply,'RRPCode');
        if($id===''||($code!==''&&!in_array((int)$code,[200,1300],true)))throw new RuntimeException($message);
        return$id;
    }

    public function isAvailable(string $domain): bool
    {
        $reply=$this->request('Check',self::parts($domain));$code=(int)($reply['RRPCode']??0);$text=strtolower(trim((string)(is_array($reply['RRPText']??'')?'':$reply['RRPText']??'')));
        return$code===210||($code===0&&$text==='domain available');
    }
    public function register(string $domain,int $years,array $contact,array $nameservers,array $options=[]): string
    {
        $reply=$this->request('Purchase',self::parts($domain)+['NumYears'=>$years,'EndUserIP'=>(string)($options['end_user_ip']??''),'RenewName'=>!empty($options['auto_renew'])?'1':'0','IDProtect'=>!empty($options['privacy'])?'on':'off']+self::nameserverFields($nameservers)+self::contactFields($contact));
        if(self::find($reply,'RRPCode')==='')throw new RuntimeException('eNom did not confirm the registration.');
        return self::confirmed($reply,'eNom did not confirm the registration.');
    }
    public function transfer(string $domain,string $authCode,array $contact,array $nameservers,array $options=[]): string
    {
        $parts=self::parts($domain);$id=self::find($this->request('TP_CreateOrder',['OrderType'=>'AutoVerification','DomainCount'=>1,'SLD1'=>$parts['SLD'],'TLD1'=>$parts['TLD'],'AuthInfo1'=>$authCode,'UseContacts'=>1]),'transferorderid');
        if($id==='')throw new RuntimeException('eNom did not confirm the transfer order.');return$id;
    }
    public function renew(string $domain,int $years): string{return self::confirmed($this->request('Extend',self::parts($domain)+['NumYears'=>$years]),'eNom did not confirm the renewal.');}
    public function addPrivacy(string $domain,int $years): string{return self::confirmed($this->request('PurchaseServices',self::parts($domain)+['Service'=>'WPPS','NumYears'=>$years,'RenewName'=>1,'EmailNotify'=>0]),'eNom did not confirm the privacy purchase.');}
    public function updateNameservers(string $domain,array $nameservers): void{$this->request('ModifyNS',self::parts($domain)+self::nameserverFields($nameservers));}
    public function updateContact(string $domain,array $contact): void{$this->request('Contacts',self::parts($domain)+self::contactFields($contact));}
    public function transferKey(string $domain): string
    {
        $reply=$this->request('GetDomainInfo',self::parts($domain)+['InfoType'=>'AuthInfo']);$key=self::find($reply,'AuthInfo')?:self::find($reply,'authorizationkey');
        if($key==='')throw new RuntimeException('eNom did not return a transfer key.');
        $this->request('SetRegLock',self::parts($domain)+['UnlockRegistrar'=>'1']);return$key;
    }
    public function expiration(string $domain): ?string
    {
        try{$time=strtotime(self::find($this->request('GetDomainInfo',self::parts($domain)),'expiration'));}catch(RuntimeException){return null;}
        return$time?date('Y-m-d',$time):null;
    }
    public function prices(string $tld,string $currency): array
    {
        $prices=[];
        foreach(['registration'=>10,'transfer'=>19,'renewal'=>16]as$kind=>$product){$prices[$kind]=(float)self::find($this->request('PE_GetResellerPrice',['TLD'=>strtolower(ltrim($tld,'.')),'ProductType'=>$product,'Years'=>1]),'price');if($prices[$kind]<=0)throw new RuntimeException('eNom has no price for .'.ltrim($tld,'.').'.');}
        return$prices;
    }
    public function testConnection(): void{$this->request('Check',['SLD'=>'hudsonbilling-api-connection-test','TLD'=>'com']);}
    public function diagnostic(): array{return$this->lastDiagnostic;}
}
