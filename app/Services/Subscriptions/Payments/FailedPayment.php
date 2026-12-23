<?php

namespace App\Services\Subscriptions\Payments;

use Carbon\CarbonImmutable;

/** A failed payment attempt reported by the payment layer. */
final class FailedPayment
{
    public function __construct(
        public readonly string $billingActionReference,
        public readonly string $provider,
        /** The provider's event or attempt id. Used to ignore repeated deliveries of the same failure. */
        public readonly string $providerEventId,
        public readonly string $reason,
        public readonly CarbonImmutable $failedAt,
    ) {}
}
