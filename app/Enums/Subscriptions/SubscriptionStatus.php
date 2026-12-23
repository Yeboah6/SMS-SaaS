<?php

namespace App\Enums\Subscriptions;

/**
 * Commercial state of a school's subscription. Independent of the school account status (SchoolStatus):
 * a school can be an active account with an expired subscription, and the reverse.
 *
 * Allowed transitions are listed in transitions() and enforced by SubscriptionStateMachine.
 */
enum SubscriptionStatus: string
{
    /** Free 14-day trial of the selected plan. */
    case Trial = 'trial';
    /** A paid subscription (or reactivation) is waiting for its first payment confirmation. No paid access yet. */
    case PendingPayment = 'pending_payment';
    /** Paid up to current_period_end. */
    case Active = 'active';
    /** A renewal payment failed while paid time remained. The grace clock is running. */
    case PastDue = 'past_due';
    /** The paid period ended without a confirmed renewal payment; access continues until grace_ends_at. */
    case GracePeriod = 'grace_period';
    /** Trial or grace period ended without payment. Data is kept; access is restricted. */
    case Expired = 'expired';
    /** Ended by request. Data is kept; access is restricted. */
    case Cancelled = 'cancelled';
    /** Stopped by the platform for a policy reason. Data is kept; no access. */
    case Suspended = 'suspended';

    /**
     * @return array<int, self>
     */
    public function transitions(): array
    {
        return match ($this) {
            self::Trial => [self::Active, self::Expired, self::Cancelled, self::Suspended],
            self::PendingPayment => [self::Active, self::Cancelled, self::Suspended],
            self::Active => [self::PastDue, self::GracePeriod, self::Cancelled, self::Suspended],
            self::PastDue => [self::Active, self::GracePeriod, self::Expired, self::Cancelled, self::Suspended],
            self::GracePeriod => [self::Active, self::PastDue, self::Expired, self::Cancelled, self::Suspended],
            self::Expired => [self::Active, self::Suspended],
            self::Cancelled => [self::Active, self::Suspended],
            self::Suspended => [self::Trial, self::PendingPayment, self::Active, self::PastDue, self::GracePeriod, self::Expired, self::Cancelled],
        };
    }

    public function canTransitionTo(self $to): bool
    {
        return in_array($to, $this->transitions(), true);
    }

    /** States in which the school may use the features and capacity of its plan. */
    public function grantsAccess(): bool
    {
        return in_array($this, [self::Trial, self::Active, self::PastDue, self::GracePeriod], true);
    }

    /** States that end the commercial relationship until a reactivation is paid. */
    public function isEnded(): bool
    {
        return in_array($this, [self::Expired, self::Cancelled], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::Trial => 'Trial',
            self::PendingPayment => 'Pending payment',
            self::Active => 'Active',
            self::PastDue => 'Past due',
            self::GracePeriod => 'Grace period',
            self::Expired => 'Expired',
            self::Cancelled => 'Cancelled',
            self::Suspended => 'Suspended',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $s): string => $s->value, self::cases());
    }
}
