<?php

namespace App\Enums\Subscriptions;

/** Entries in the append-only subscription history. */
enum SubscriptionEventType: string
{
    case Created = 'created';
    case TrialStarted = 'trial_started';
    case TrialEnding = 'trial_ending';
    case TrialExpired = 'trial_expired';
    case PaymentRequested = 'payment_requested';
    case Activated = 'activated';
    case RenewalDue = 'renewal_due';
    case Renewed = 'renewed';
    case PaymentFailed = 'payment_failed';
    case GraceStarted = 'grace_started';
    case GraceEnding = 'grace_ending';
    case Expired = 'expired';
    case UpgradeRequested = 'upgrade_requested';
    case Upgraded = 'upgraded';
    case DowngradeScheduled = 'downgrade_scheduled';
    case DowngradeCancelled = 'downgrade_cancelled';
    case DowngradeBlocked = 'downgrade_blocked';
    case Downgraded = 'downgraded';
    case ChangeCancelled = 'change_cancelled';
    case AddonRequested = 'addon_requested';
    case AddonPurchased = 'addon_purchased';
    case AddonRemoved = 'addon_removed';
    case AddonFulfilment = 'addon_fulfilment';
    /** A school withdrew an add-on request before paying for it (Phase 13). */
    case AddonWithdrawn = 'addon_withdrawn';
    case CancellationRequested = 'cancellation_requested';
    case Cancelled = 'cancelled';
    case Suspended = 'suspended';
    case Unsuspended = 'unsuspended';
    case ReactivationRequested = 'reactivation_requested';
    case Reactivated = 'reactivated';
    case CapacityChanged = 'capacity_changed';
    case CapacityWarning = 'capacity_warning';
    case CapacityReached = 'capacity_reached';
    case SmsAllowanceAllocated = 'sms_allowance_allocated';
    case EntitlementsConfigured = 'entitlements_configured';

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $t): string => $t->value, self::cases());
    }
}
