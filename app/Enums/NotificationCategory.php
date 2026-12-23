<?php

namespace App\Enums;

/** Platform notification categories. Only the ones with a real source are produced today. */
enum NotificationCategory: string
{
    case SchoolRegistration = 'school_registration';
    case SchoolStatus = 'school_status';
    case Subscription = 'subscription';
    case Payment = 'payment';
    case Support = 'support';
    case System = 'system';

    public function label(): string
    {
        return match ($this) {
            self::SchoolRegistration => 'School registration',
            self::SchoolStatus => 'School status',
            self::Subscription => 'Subscription alerts',
            self::Payment => 'Failed payments',
            self::Support => 'Support tickets',
            self::System => 'System announcements',
        };
    }
}
