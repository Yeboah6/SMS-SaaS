<?php

namespace App\Enums\Subscriptions;

enum BillingActionStatus: string
{
    /** Waiting for the payment layer. Failed attempts are counted but leave the action payable. */
    case Pending = 'pending';
    /** A verified payment confirmation was received. */
    case Paid = 'paid';
    /** Withdrawn (replaced, cancelled by request, or out of date). It can no longer be paid. */
    case Cancelled = 'cancelled';
}
