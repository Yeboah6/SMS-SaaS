<?php

namespace App\Contracts\Subscriptions;

use App\Exceptions\Subscriptions\PaymentOutcomeRejected;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Services\Subscriptions\Payments\FailedPayment;
use App\Services\Subscriptions\Payments\VerifiedPayment;

/**
 * The only way a payment outcome reaches the subscription engine. Phase 7 (Paystack, Flutterwave) calls it after it
 * has verified the payment with the provider (signed webhook plus server-side transaction verification).
 * It is never exposed to a browser route.
 *
 * Both methods are idempotent per provider event: delivering the same event twice changes nothing the second time.
 */
interface PaymentOutcomeReceiver
{
    /**
     * @throws PaymentOutcomeRejected when the payment cannot be applied (route it to reconciliation)
     */
    public function paymentSucceeded(VerifiedPayment $payment): SubscriptionBillingAction;

    public function paymentFailed(FailedPayment $failure): SubscriptionBillingAction;
}
