<?php

namespace App\Enums\Onboarding;

enum OnboardingSource: string
{
    /** Registered by a school representative on the public registration page. */
    case SelfRegistration = 'self_registration';
    /** Created by a platform administrator. */
    case Platform = 'platform';

    public function label(): string
    {
        return match ($this) {
            self::SelfRegistration => 'Public registration',
            self::Platform => 'Created by platform',
        };
    }
}
