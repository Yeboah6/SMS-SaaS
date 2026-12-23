<?php

namespace App\Enums\Subscriptions;

enum SubscriptionChangeType: string
{
    /** Takes effect immediately once the prorated amount is paid. */
    case Upgrade = 'upgrade';
    /** Takes effect at the next renewal. */
    case Downgrade = 'downgrade';
}
