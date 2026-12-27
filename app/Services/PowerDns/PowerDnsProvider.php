<?php
declare(strict_types=1);
namespace HudsonBilling\Services\PowerDns;
use HudsonBilling\Services\Contracts\DnsProvider;
use RuntimeException;
final class PowerDnsProvider implements DnsProvider
{
    public function __construct(private string $baseUrl, private string $apiKey, private string $server = 'localhost') { $host = parse_url($baseUrl, PHP_URL_HOST); if (!in_array($host, ['127.0.0.1','localhost','::1'], true)) throw new RuntimeException('PowerDNS API must use a loopback address in version one.'); }
    private function call(string $method, string $path, ?array $payload = null): array
    {
        if ($this->apiKey === '') throw new RuntimeException('PowerDNS is not configured.');
        $h = curl_init(rtrim($this->baseUrl, '/') . '/servers/' . rawurlencode($this->server) . $path); $headers = ['X-API-Key: ' . $this->apiKey, 'Accept: application/json'];
        $options = [CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>$headers];
        if ($payload !== null) { $headers[]='Content-Type: application/json'; $options[CURLOPT_HTTPHEADER]=$headers; $options[CURLOPT_POSTFIELDS]=json_encode($payload, JSON_THROW_ON_ERROR); }
        curl_setopt_array($h,$options); $body=curl_exec($h); $status=(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE); curl_close($h);
        if ($status===404) return []; if ($status<200||$status>=300) throw new RuntimeException('PowerDNS request failed with status '.$status.'.');
        return is_string($body)&&trim($body)!=='' ? (json_decode($body,true)?:[]) : ['ok'=>true];
    }
    private static function fqdn(string $value): string { return rtrim(strtolower($value),'.').'.'; }
    public function zone(string $domain): ?array { $z=$this->call('GET','/zones/'.rawurlencode(self::fqdn($domain))); return $z?:null; }
    public function createZone(string $domain,array $records): array { return $this->call('POST','/zones',['name'=>self::fqdn($domain),'kind'=>'Native','nameservers'=>[],'rrsets'=>$records]); }
    public function replaceRecordSet(string $domain,string $name,string $type,array $records): array { return $this->call('PATCH','/zones/'.rawurlencode(self::fqdn($domain)),['rrsets'=>[['name'=>self::fqdn($name),'type'=>strtoupper($type),'changetype'=>'REPLACE','ttl'=>(int)($records[0]['ttl']??3600),'records'=>array_map(static fn($r)=>['content'=>$r['content'],'disabled'=>false],$records)]]]); }
    public function deleteRecordSet(string $domain,string $name,string $type): array { return $this->call('PATCH','/zones/'.rawurlencode(self::fqdn($domain)),['rrsets'=>[['name'=>self::fqdn($name),'type'=>strtoupper($type),'changetype'=>'DELETE']]]); }
    public function validateZone(string $domain): array { $z=$this->zone($domain); return ['valid'=>$z!==null&&!empty($z['name']),'zone'=>$z]; }
}
