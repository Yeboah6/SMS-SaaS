<?php

namespace App\Exceptions\Subscriptions;

use RuntimeException;

/**
 * Thrown to the payment layer when a payment outcome cannot be applied: unknown or withdrawn billing action,
 * amount or currency mismatch, or a second payment for an action that is already paid. The payment layer
 * (Phase 7) must route these to reconciliation/refund; the subscription is never changed.
 */
class PaymentOutcomeRejected extends RuntimeException
{
    public static function unknown(string $reference): self
    {
        return new self("No billing action [{$reference}].");
    }

    public static function notPayable(string $reference, string $status): self
    {
        return new self("Billing action [{$reference}] is {$status} and cannot be paid.");
    }

    public static function amountMismatch(string $reference, string $expected, string $received): self
    {
        return new self("Billing action [{$reference}] expects {$expected}, the payment was {$received}.");
    }

    public static function alreadyPaid(string $reference): self
    {
        return new self("Billing action [{$reference}] has already been paid by another payment.");
    }
}
