<?php

namespace App\Enums\Payments;

use App\Enums\Subscriptions\AddonType;
use App\Enums\Subscriptions\BillingActionType;

enum PaymentPurpose: string
{
    case InitialSubscription = 'initial_subscription';
    case Reactivation = 'reactivation';
    case Renewal = 'renewal';
    case Upgrade = 'upgrade';
    case StudentCapacity = 'student_capacity';
    case SmsTopUp = 'sms_topup';
    case Storage = 'storage';
    case Training = 'training';
    case Onboarding = 'onboarding';
    /** An add-on request that bundles several add-on types. */
    case AddOns = 'addons';

    public static function for(BillingActionType $type, ?AddonType $addon = null): self
    {
        return match ($type) {
            BillingActionType::NewSubscription => self::InitialSubscription,
            BillingActionType::Reactivation => self::Reactivation,
            BillingActionType::Renewal => self::Renewal,
            BillingActionType::Upgrade => self::Upgrade,
            BillingActionType::AddonPurchase => match ($addon) {
                AddonType::StudentCapacity => self::StudentCapacity,
                AddonType::SmsCredits => self::SmsTopUp,
                AddonType::Storage => self::Storage,
                AddonType::Training => self::Training,
                AddonType::Onboarding => self::Onboarding,
                null => self::AddOns,
            },
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::InitialSubscription => 'Subscription',
            self::Reactivation => 'Reactivation',
            self::Renewal => 'Renewal',
            self::Upgrade => 'Plan upgrade',
            self::StudentCapacity => 'Additional student capacity',
            self::SmsTopUp => 'SMS top-up',
            self::Storage => 'Storage add-on',
            self::Training => 'Training',
            self::Onboarding => 'Onboarding',
            self::AddOns => 'Add-ons',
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
