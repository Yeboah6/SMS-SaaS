<?php

namespace App\Enums\Subscriptions;

/** The commercial add-on types. The type fixes how an add-on is billed and what it entitles. */
enum AddonType: string
{
    case StudentCapacity = 'student_capacity';
    case SmsCredits = 'sms_credits';
    case Storage = 'storage';
    case Training = 'training';
    case Onboarding = 'onboarding';

    /** Recurring add-ons stay attached to the subscription and are billed with every renewal. */
    public function isRecurring(): bool
    {
        return in_array($this, [self::StudentCapacity, self::Storage], true);
    }

    /** Services that are delivered by people and tracked to completion. */
    public function isService(): bool
    {
        return in_array($this, [self::Training, self::Onboarding], true);
    }

    /** Whether unit_quantity means something for this type (students, SMS credits, megabytes). */
    public function hasUnits(): bool
    {
        return ! $this->isService();
    }

    public function unitLabel(): ?string
    {
        return match ($this) {
            self::StudentCapacity => 'students',
            self::SmsCredits => 'SMS credits',
            self::Storage => 'MB',
            default => null,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::StudentCapacity => 'Additional student capacity',
            self::SmsCredits => 'SMS top-up',
            self::Storage => 'Additional storage',
            self::Training => 'Training',
            self::Onboarding => 'Onboarding',
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(fn (self $t): string => $t->value, self::cases());
    }
}
