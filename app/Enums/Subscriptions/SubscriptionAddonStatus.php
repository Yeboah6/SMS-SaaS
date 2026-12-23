<?php

namespace App\Enums\Subscriptions;

enum SubscriptionAddonStatus: string
{
    case PendingPayment = 'pending_payment';
    case Active = 'active';
    /** Recurring add-on whose subscription ended, or one-time credits/services that were used up. */
    case Expired = 'expired';
    case Cancelled = 'cancelled';
}
