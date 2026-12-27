<?php
declare(strict_types=1);

namespace HudsonBilling\Services\Contracts;

interface VpsProvider
{
    public function provision(array $service): string;

    public function powerAction(string $externalId, string $action): void;

    public function status(string $externalId): array;
}

