<?php
declare(strict_types=1);

namespace HudsonBilling\Services\Contracts;

interface HostingProvisioner
{
    public function provision(array $service): string;

    public function suspend(string $externalId): void;

    public function terminate(string $externalId): void;
}

