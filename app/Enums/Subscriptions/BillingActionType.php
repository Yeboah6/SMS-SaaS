<?php

namespace App\Enums\Subscriptions;

/** Why an amount is due. A billing action is the hand-over point to the payment layer (Phase 7). */
enum BillingActionType: string
{
    /** First payment of a paid subscription, including conversion from a trial. */
    case NewSubscription = 'new_subscription';
    case Renewal = 'renewal';
    case Upgrade = 'upgrade';
    case AddonPurchase = 'addon_purchase';
    case Reactivation = 'reactivation';

    public function label(): string
    {
        return match ($this) {
            self::NewSubscription => 'New subscription',
            self::Renewal => 'Renewal',
            self::Upgrade => 'Upgrade',
            self::AddonPurchase => 'Add-on purchase',
            self::Reactivation => 'Reactivation',
        };
    }
}
