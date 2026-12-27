<?php
declare(strict_types=1);
namespace HudsonBilling\Services\Enom;
use HudsonBilling\Services\Contracts\DomainRegistrar;
use RuntimeException;
final class EnomRegistrar implements DomainRegistrar
{
    private array $lastDiagnostic=[];
    public function __construct(private string $username, private string $token, private bool $testMode=false) {}
    private function request(string $command,array $parameters=[]): array
    {
        if($this->username===''||$this->token==='') throw new RuntimeException('eNom is not configured.');
        $endpoint=$this->testMode?'https://resellertest.enom.com/interface.asp':'https://reseller.enom.com/interface.asp';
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
    public function checkAvailability(string $domain):array{return $this->request('Check',self::parts($domain));}
    public function register(array $registration):array{return $this->request('Purchase',$registration);}
    public function transfer(array $transfer):array{return $this->request('TP_CreateOrder',$transfer);}
    public function transferStatus(string $domain):array{return $this->request('TP_GetOrderDetail',self::parts($domain));}
    public function renew(string $domain,int $years,string $idempotencyKey):array{return $this->request('Extend',self::parts($domain)+['NumYears'=>$years]);}
    public function addPrivacy(string $domain,int $years,string $idempotencyKey):array{return $this->request('PurchaseServices',self::parts($domain)+['Service'=>'WPPS','NumYears'=>$years,'RenewName'=>1,'EmailNotify'=>0]);}
    public function setRegistrarLock(string $domain,bool $locked,string $idempotencyKey):array{return $this->request('SetRegLock',self::parts($domain)+['UnlockRegistrar'=>$locked?'0':'1']);}
    public function getAuthorizationCode(string $domain):array{return $this->request('GetDomainInfo',self::parts($domain)+['InfoType'=>'AuthInfo']);}
    public function updateNameservers(string $domain,array $nameservers,string $idempotencyKey):array{$p=self::parts($domain);foreach(array_values($nameservers)as$i=>$ns)$p['NS'.($i+1)]=$ns;return$this->request('ModifyNS',$p);}
    public function getContacts(string $domain):array{return $this->request('GetContacts',self::parts($domain));}
    public function updateContacts(string $domain,array $contacts,string $idempotencyKey):array{return $this->request('Contacts',self::parts($domain)+$contacts);}
    public function getDomainStatus(string $domain):array{return $this->request('GetDomainInfo',self::parts($domain));}
    public function getSupportedTlds():array{return $this->request('GetTLDList');}
    public function getWholesalePrice(string $tld,int $productType):array{if(!in_array($productType,[10,16,19,72,73],true))throw new RuntimeException('Unsupported eNom pricing product.');return$this->request('PE_GetResellerPrice',['TLD'=>strtolower(ltrim($tld,'.')),'ProductType'=>$productType,'Years'=>1]);}
    public function testConnection():array{return $this->request('Check',['SLD'=>'hudsonbilling-api-connection-test','TLD'=>'com']);}
    public function diagnostic():array{return$this->lastDiagnostic;}
}
