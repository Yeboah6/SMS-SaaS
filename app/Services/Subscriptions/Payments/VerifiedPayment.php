<?php

namespace App\Services\Subscriptions\Payments;

use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * A payment the payment layer has verified with its provider. Holds references only: no card, wallet or account data.
 */
final class VerifiedPayment
{
    public function __construct(
        public readonly string $billingActionReference,
        public readonly string $provider,
        /** The provider's transaction reference. Unique: one payment settles at most one billing action. */
        public readonly string $providerReference,
        public readonly Money $amount,
        public readonly CarbonImmutable $paidAt,
    ) {}
}
