<?php
declare(strict_types=1);

namespace HudsonBilling\Services\Dynadot;

use HudsonBilling\Services\Contracts\DomainRegistrar;
use RuntimeException;

/* Dynadot RESTful API, version 2. The key identifies the account; the secret only signs requests and is never sent. */
final class DynadotRegistrar implements DomainRegistrar
{
    private array $lastDiagnostic = [];

    public function __construct(private string $apiKey, private string $apiSecret, private bool $testMode = false, private string $baseUrl = '')
    {
        if ($this->baseUrl === '') $this->baseUrl = $testMode ? 'https://api-sandbox.dynadot.com' : 'https://api.dynadot.com';
    }

    private function request(string $method, string $path, ?array $body = null): array
    {
        if ($this->apiKey === '' || $this->apiSecret === '') throw new RuntimeException('Dynadot is not configured.');
        $target = '/restful/v2' . $path;
        $json = $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // The empty third line is the optional request id, which is signed even when it is not sent.
        $signature = base64_encode(hash_hmac('sha256', $this->apiKey . "\n" . $target . "\n\n" . $json, $this->apiSecret, true));
        $handle = curl_init($this->baseUrl . $target);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->apiKey, 'X-Signature: ' . $signature, 'Content-Type: application/json', 'Accept: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $method === 'GET' ? 20 : 60,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'HudsonBilling',
        ];
        if ($json !== '') $options[CURLOPT_POSTFIELDS] = $json;
        $caBundle = (string) (getenv('HUDSON_CA_BUNDLE') ?: '');
        if ($caBundle !== '' && is_file($caBundle)) $options[CURLOPT_CAINFO] = $caBundle;
        curl_setopt_array($handle, $options);
        $reply = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $error = curl_error($handle);
        $this->lastDiagnostic = ['http_status' => $status, 'elapsed_ms' => (int) round((float) curl_getinfo($handle, CURLINFO_TOTAL_TIME) * 1000), 'test_mode' => $this->testMode];
        curl_close($handle);
        if (!is_string($reply)) throw new RuntimeException('Dynadot could not be reached' . ($error !== '' ? ': ' . $error : '.'));
        $data = json_decode($reply, true);
        if (!is_array($data)) throw new RuntimeException('Dynadot returned an unreadable reply (HTTP ' . $status . ').');
        // Dynadot reports most problems with HTTP 200, so the code inside the reply decides.
        $code = (int) ($data['code'] ?? $status);
        if ($status >= 400 || $code < 200 || $code >= 300) {
            $reason = trim((string) ($data['error']['description'] ?? $data['message'] ?? ''));
            throw new RuntimeException($reason !== '' ? 'Dynadot: ' . $reason : 'Dynadot rejected the request.');
        }
        return (array) ($data['data'] ?? []);
    }

    private static function path(string $domain, string $action = ''): string
    {
        return '/domains/' . rawurlencode(strtolower($domain)) . ($action !== '' ? '/' . $action : '');
    }

    private static function yes(mixed $value): bool
    {
        return $value === true || in_array(strtolower(trim((string) $value)), ['yes', 'true'], true);
    }

    /* Dynadot sends times in milliseconds. */
    private static function date(mixed $time): ?string
    {
        $time = (int) $time;
        if ($time <= 0) return null;
        return gmdate('Y-m-d', $time > 100000000000 ? intdiv($time, 1000) : $time);
    }

    private static function contact(array $contact): array
    {
        [$callingCode, $number] = hudson_phone_parts((string) $contact['phone'], (string) $contact['country_code']);
        return array_filter([
            'organization' => (string) ($contact['organization'] ?? ''),
            'name' => trim($contact['first_name'] . ' ' . $contact['last_name']),
            'email' => (string) $contact['email'],
            'phone_number' => $number,
            'phone_cc' => $callingCode,
            'address1' => (string) $contact['address1'],
            'address2' => (string) ($contact['address2'] ?? ''),
            'city' => (string) $contact['city'],
            'state' => (string) $contact['state_province'],
            'zip' => (string) $contact['postal_code'],
            'country' => strtoupper((string) $contact['country_code']),
        ], static fn (string $value): bool => $value !== '');
    }

    private static function hosts(array $nameservers): array
    {
        return array_values(array_map(static fn (string $host): string => rtrim(strtolower($host), '.'), $nameservers));
    }

    private function order(string $domain, string $action, int $years, array $contact, array $nameservers, array $options, string $authCode = ''): void
    {
        $person = self::contact($contact);
        $order = ['duration' => $years, 'privacy' => !empty($options['privacy']) ? 'full' : 'partial'];
        if ($authCode !== '') $order['auth_code'] = $authCode;
        foreach (['registrant', 'admin', 'tech', 'billing'] as $role) $order[$role . '_contact'] = $person;
        if ($nameservers) $order['name_server_list'] = self::hosts($nameservers);
        try {
            $this->request('POST', self::path($domain, $action), ['domain' => $order]);
        } catch (RuntimeException $exception) {
            // Some extensions do not allow privacy at all. Included privacy is dropped for those; paid privacy is not.
            if (!empty($options['privacy']) || stripos($exception->getMessage(), 'privacy') === false) throw $exception;
            $order['privacy'] = 'off';
            $this->request('POST', self::path($domain, $action), ['domain' => $order]);
        }
    }

    public function isAvailable(string $domain): bool
    {
        $reply = $this->request('GET', self::path($domain, 'search'));
        // Premium names cost more than the store's price, so they are not offered.
        return self::yes($reply['available'] ?? false) && !self::yes($reply['premium'] ?? false);
    }

    public function register(string $domain, int $years, array $contact, array $nameservers, array $options = []): string
    {
        $this->order($domain, 'register', $years, $contact, $nameservers, $options);
        return strtolower($domain);
    }

    public function transfer(string $domain, string $authCode, array $contact, array $nameservers, array $options = []): string
    {
        $this->order($domain, 'transfer_in', 1, $contact, $nameservers, $options, $authCode);
        return strtolower($domain);
    }

    public function renew(string $domain, int $years): string
    {
        $expires = $this->expiration($domain);
        if ($expires === null) throw new RuntimeException('Dynadot does not have ' . $domain . ' in this account.');
        // Dynadot refuses the renewal when the year does not match, so one request can never renew twice.
        $this->request('POST', self::path($domain, 'renew'), ['duration' => $years, 'year' => (int) substr($expires, 0, 4)]);
        return strtolower($domain);
    }

    public function addPrivacy(string $domain, int $years): string
    {
        $this->request('PUT', self::path($domain, 'privacy'), ['privacy_level' => 'full']);
        return strtolower($domain);
    }

    public function updateNameservers(string $domain, array $nameservers): void
    {
        $this->request('PUT', self::path($domain, 'nameservers'), ['nameserver_list' => self::hosts($nameservers)]);
    }

    /* Contacts are shared records at Dynadot, so each change makes a new one instead of altering other domains. */
    public function updateContact(string $domain, array $contact): void
    {
        $id = (int) ($this->request('POST', '/contacts', ['contact' => self::contact($contact)])['contact_id'] ?? 0);
        if ($id < 1) throw new RuntimeException('Dynadot did not save the new contact.');
        $this->request('PUT', self::path($domain, 'contacts'), ['registrant_contact_id' => $id, 'admin_contact_id' => $id, 'technical_contact_id' => $id, 'billing_contact_id' => $id]);
    }

    public function transferKey(string $domain): string
    {
        $key = trim((string) ($this->request('GET', self::path($domain, 'transfer_auth_code') . '?new_code=false&unlock_domain_for_transfer=true')['auth_code'] ?? ''));
        if ($key === '') throw new RuntimeException('Dynadot did not return a transfer key.');
        return $key;
    }

    public function expiration(string $domain): ?string
    {
        try {
            $reply = $this->request('GET', self::path($domain));
        } catch (RuntimeException) {
            return null;
        }
        return self::date($reply['domain_info']['expiration_date'] ?? 0);
    }

    public function prices(string $tld, string $currency): array
    {
        $tld = ltrim(strtolower($tld), '.');
        $reply = $this->request('GET', '/domains/get_tld_price?currency=' . rawurlencode(strtolower($currency)) . '&page_size=50&tlds=' . rawurlencode($tld));
        $money = static fn (mixed $value): float => (float) preg_replace('/[^0-9.]/', '', (string) (is_array($value) ? reset($value) : $value));
        foreach ((array) ($reply['tld_price_list'] ?? []) as $row) {
            if (ltrim(strtolower((string) ($row['tld'] ?? '')), '.') !== $tld) continue;
            $prices = ['registration' => $money($row['all_years_register_price'] ?? 0), 'transfer' => $money($row['transfer_price'] ?? 0), 'renewal' => $money($row['all_years_renew_price'] ?? 0)];
            if (min($prices) > 0) return $prices;
        }
        throw new RuntimeException('Dynadot has no price for .' . $tld . '.');
    }

    public function testConnection(): void
    {
        $this->request('GET', '/accounts/info');
    }

    public function diagnostic(): array
    {
        return $this->lastDiagnostic;
    }
}
