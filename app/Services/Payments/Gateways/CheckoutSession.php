<?php

namespace App\Services\Payments\Gateways;

final readonly class CheckoutSession
{
    public function __construct(
        public string $reference,
        public string $checkoutUrl,
        public ?string $providerTransactionId = null,
    ) {}
}
