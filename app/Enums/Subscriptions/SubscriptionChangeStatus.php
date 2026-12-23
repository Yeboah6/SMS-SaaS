<?php

namespace App\Enums\Subscriptions;

enum SubscriptionChangeStatus: string
{
    /** Upgrade waiting for its prorated payment. */
    case PendingPayment = 'pending_payment';
    /** Downgrade waiting for the next renewal. */
    case Scheduled = 'scheduled';
    case Applied = 'applied';
    case Cancelled = 'cancelled';

    public function isOpen(): bool
    {
        return in_array($this, [self::PendingPayment, self::Scheduled], true);
    }
}
