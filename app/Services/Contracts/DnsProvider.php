<?php
declare(strict_types=1);
namespace HudsonBilling\Services\Contracts;
interface DnsProvider
{
    public function zone(string $domain): ?array;
    public function createZone(string $domain, array $records): array;
    public function replaceRecordSet(string $domain, string $name, string $type, array $records): array;
    public function deleteRecordSet(string $domain, string $name, string $type): array;
    public function validateZone(string $domain): array;
}
