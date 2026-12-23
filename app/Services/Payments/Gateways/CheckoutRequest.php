<?php

namespace App\Services\Payments\Gateways;

use App\Support\Money;

final readonly class CheckoutRequest
{
    /**
     * @param  array<string, scalar>  $metadata  Safe, non-sensitive identifiers echoed back by the provider.
     */
    public function __construct(
        public string $reference,
        public Money $amount,
        public string $email,
        public string $customerName,
        public string $callbackUrl,
        public string $description,
        public ?string $method,
        public array $metadata,
    ) {}
}
