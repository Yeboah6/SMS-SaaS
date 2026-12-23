<?php

namespace App\Services\Payments\Gateways;

use App\Enums\Payments\PaymentStatus;
use App\Support\Money;
use Carbon\CarbonImmutable;

/** A provider transaction, normalised. Only the gateway that produced it knows the provider's own words. */
final readonly class GatewayTransaction
{
    /**
     * @param  array<string, scalar|null>  $metadata  Metadata the provider echoed back (our own identifiers).
     */
    public function __construct(
        public bool $found,
        public string $reference,
        public ?string $transactionId = null,
        public ?PaymentStatus $status = null,
        public ?Money $amount = null,
        public ?string $method = null,
        public ?CarbonImmutable $paidAt = null,
        public ?string $providerStatus = null,
        public ?string $message = null,
        public array $metadata = [],
    ) {}

    public static function notFound(string $reference): self
    {
        return new self(found: false, reference: $reference);
    }
}
