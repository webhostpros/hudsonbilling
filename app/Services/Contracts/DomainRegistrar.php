<?php
declare(strict_types=1);

namespace HudsonBilling\Services\Contracts;

interface DomainRegistrar
{
    public function checkAvailability(string $domain): array;

    public function register(array $registration): array;
    public function transfer(array $transfer): array;
    public function transferStatus(string $domain): array;
    public function renew(string $domain, int $years, string $idempotencyKey): array;
    public function addPrivacy(string $domain, int $years, string $idempotencyKey): array;
    public function setRegistrarLock(string $domain, bool $locked, string $idempotencyKey): array;
    public function getAuthorizationCode(string $domain): array;
    public function updateNameservers(string $domain, array $nameservers, string $idempotencyKey): array;
    public function getContacts(string $domain): array;
    public function updateContacts(string $domain, array $contacts, string $idempotencyKey): array;
    public function getDomainStatus(string $domain): array;
    public function getSupportedTlds(): array;
    public function getWholesalePrice(string $tld, int $productType): array;
    public function testConnection(): array;
}
