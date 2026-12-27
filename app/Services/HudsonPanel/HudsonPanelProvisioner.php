<?php
declare(strict_types=1);

namespace HudsonBilling\Services\HudsonPanel;

use HudsonBilling\Services\Contracts\HostingProvisioner;
use RuntimeException;

final class HudsonPanelProvisioner implements HostingProvisioner
{
    public function __construct(private string $baseUrl, private string $apiKey)
    {
        $this->baseUrl = rtrim($this->baseUrl, '/');
        if ($this->baseUrl === '' || $this->apiKey === '') throw new RuntimeException('HudsonPanel is not configured.');
    }

    public function provision(array $service): string
    {
        $requestedPlanId = filter_var($service['plan_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($requestedPlanId === false) throw new RuntimeException('A HudsonPanel plan ID is required before provisioning.');
        $response = $this->request('POST', '/api/v1/ai-builder/accounts', $service);
        $id = (int) ($response['id'] ?? 0);
        if ($id < 1 || ($response['status'] ?? '') !== 'active') throw new RuntimeException('HudsonPanel did not activate the hosting account.');
        $assignedPlanId = (int) ($response['plan']['id'] ?? 0);
        if ($assignedPlanId !== (int) $requestedPlanId) throw new RuntimeException('HudsonPanel assigned plan ID ' . $assignedPlanId . ' instead of requested plan ID ' . (int) $requestedPlanId . '.');
        return (string) $id;
    }

    public function status(string $externalId): array
    {
        return $this->request('GET', '/api/v1/ai-builder/accounts/' . rawurlencode($externalId));
    }

    public function singleSignOn(string $externalId, string $nextPath = ''): string
    {
        $response = $this->request('POST', '/api/v1/hosting-platform/accounts/' . rawurlencode($externalId) . '/sso', []);
        $url = trim((string) ($response['url'] ?? ''));
        $urlHost = strtolower((string) parse_url($url, PHP_URL_HOST));
        $baseHost = strtolower((string) parse_url($this->baseUrl, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ((string) parse_url($url, PHP_URL_SCHEME) !== 'https' || $urlHost === '' || !hash_equals($baseHost, $urlHost) || !preg_match('#^/hosting-platform/sso/[A-Za-z0-9_-]{40,100}$#D', $path)) {
            throw new RuntimeException('HudsonPanel returned an invalid sign-in link.');
        }
        if ($nextPath !== '') $url .= '?' . http_build_query(['next' => $nextPath], '', '&', PHP_QUERY_RFC3986);
        return $url;
    }

    public function suspend(string $externalId): void
    {
        $this->request('POST', '/api/v1/accounts/' . rawurlencode($externalId) . '/suspend');
    }

    public function activate(string $externalId): void
    {
        $this->request('POST', '/api/v1/accounts/' . rawurlencode($externalId) . '/activate');
    }

    public function terminate(string $externalId): void
    {
        $this->request('DELETE', '/api/v1/ai-builder/accounts/' . rawurlencode($externalId));
    }

    public function website(string $externalId): array
    {
        return $this->request('GET', '/api/v1/ai-builder/accounts/' . rawurlencode($externalId) . '/website');
    }

    public function connectDomain(string $externalId, string $domain): void
    {
        $this->request('POST', '/api/v1/ai-builder/accounts/' . rawurlencode($externalId) . '/domain/connect', ['domain'=>$domain]);
    }

    public function uploadWebsite(string $externalId, string $archive): string
    {
        $response=$this->request('POST','/api/v1/ai-builder/accounts/'.rawurlencode($externalId).'/files',['filename'=>'website.zip','content_base64'=>base64_encode($archive)]);
        $id=trim((string)($response['deployment_id']??$response['deployment']['id']??''));
        if($id==='')throw new RuntimeException('HudsonPanel did not return a deployment ID.');
        return $id;
    }

    public function publishWebsite(string $externalId,string $deploymentId): array
    {
        return $this->request('POST','/api/v1/ai-builder/accounts/'.rawurlencode($externalId).'/publish/'.rawurlencode($deploymentId),[]);
    }

    private function request(string $method, string $path, ?array $payload = null): array
    {
        $handle = curl_init($this->baseUrl . $path);
        $headers = ['Authorization: Bearer ' . $this->apiKey, 'Accept: application/json'];
        $options = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 180, CURLOPT_HTTPHEADER => $headers];
        if ($payload !== null) {$headers[] = 'Content-Type: application/json'; $options[CURLOPT_HTTPHEADER] = $headers; $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_THROW_ON_ERROR);}
        curl_setopt_array($handle, $options);
        $body = curl_exec($handle); $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE); $error = curl_error($handle); curl_close($handle);
        if ($body === false) throw new RuntimeException('HudsonPanel connection failed: ' . $error);
        $data = json_decode($body, true);
        if (!is_array($data)) throw new RuntimeException('HudsonPanel returned an invalid response.');
        if ($status < 200 || $status >= 300) throw new RuntimeException((string) ($data['error'] ?? 'HudsonPanel request failed.'));
        return $data;
    }
}
