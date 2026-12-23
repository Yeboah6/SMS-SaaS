<?php

namespace App\Enums\Onboarding;

/** The onboarding wizard, in order. Required steps must be done before set-up can be completed. */
enum OnboardingStep: string
{
    case School = 'school';
    case Administrator = 'administrator';
    case Plan = 'plan';
    case Identity = 'identity';
    case Profile = 'profile';
    case Academic = 'academic';
    case Grading = 'grading';
    case Attendance = 'attendance';
    case Finance = 'finance';
    case Notifications = 'notifications';
    case Review = 'review';

    public function label(): string
    {
        return match ($this) {
            self::School => 'School information',
            self::Administrator => 'School administrator',
            self::Plan => 'Subscription plan',
            self::Identity => 'Identity and subdomain',
            self::Profile => 'Profile and branding',
            self::Academic => 'Academic year and terms',
            self::Grading => 'Grading',
            self::Attendance => 'Attendance',
            self::Finance => 'Financial settings',
            self::Notifications => 'Notification preferences',
            self::Review => 'Review and complete',
        };
    }

    public function isRequired(): bool
    {
        return in_array($this, [self::School, self::Administrator, self::Plan, self::Identity, self::Academic], true);
    }

    /** Optional steps can be skipped; the school then sees a "not configured" state until it sets them. */
    public function isSkippable(): bool
    {
        return ! $this->isRequired() && $this !== self::Review;
    }

    /**
     * @return array<int, self>
     */
    public static function required(): array
    {
        return array_values(array_filter(self::cases(), fn (self $step): bool => $step->isRequired()));
    }
}
