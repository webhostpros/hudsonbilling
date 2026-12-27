<?php
declare(strict_types=1);

namespace HudsonBilling\Services\Contracts;

interface PaymentGateway
{
    public function createCheckoutSession(array $order): string;

    public function handleWebhook(string $payload, string $signature): void;
}

