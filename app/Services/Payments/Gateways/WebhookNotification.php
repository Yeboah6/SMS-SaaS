<?php

namespace App\Services\Payments\Gateways;

/** A verified webhook, normalised. Values are hints only: payments are always re-verified with the provider API. */
final readonly class WebhookNotification
{
    public const CHARGE = 'charge';

    public const REFUND = 'refund';

    public const OTHER = 'other';

    /**
     * @param  array<string, scalar|null>  $summary  Non-sensitive fields kept with the stored event.
     */
    public function __construct(
        public string $kind,
        public string $eventType,
        public string $dedupeKey,
        public ?string $reference = null,
        public ?string $transactionId = null,
        public ?string $refundReference = null,
        public array $summary = [],
    ) {}
}
