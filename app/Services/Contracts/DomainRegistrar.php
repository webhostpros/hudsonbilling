<?php
declare(strict_types=1);

namespace HudsonBilling\Services\Contracts;

/*
 * What a domain registrar has to do. Every call throws a RuntimeException with a readable reason when it fails.
 * A contact has first_name, last_name, organization, email, phone (+15551234567), address1, address2, city,
 * state_province, postal_code and country_code. An empty nameserver list means the registrar's own nameservers.
 */
interface DomainRegistrar
{
    /* True only when the domain can be registered at the normal price. */
    public function isAvailable(string $domain): bool;

    /* These four return the registrar's reference for the request. */
    public function register(string $domain, int $years, array $contact, array $nameservers, array $options = []): string;
    public function transfer(string $domain, string $authCode, array $contact, array $nameservers, array $options = []): string;
    public function renew(string $domain, int $years): string;
    public function addPrivacy(string $domain, int $years): string;

    public function updateNameservers(string $domain, array $nameservers): void;
    public function updateContact(string $domain, array $contact): void;

    /* Unlocks the domain and returns the key the customer needs to move it away. */
    public function transferKey(string $domain): string;

    /* The expiration date as Y-m-d, or null when the domain is not in this account. */
    public function expiration(string $domain): ?string;

    /* What one year costs the store: registration, transfer and renewal. */
    public function prices(string $tld, string $currency): array;

    /* A read-only request that proves the login works. */
    public function testConnection(): void;
    public function diagnostic(): array;
}
