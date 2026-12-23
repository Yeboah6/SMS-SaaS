<?php

namespace App\Enums\Onboarding;

/** Progress of a school's set-up. Separate from the school's operational status and from its subscription status. */
enum OnboardingStatus: string
{
    /** Created (for example by the platform) but nobody from the school has started the set-up yet. */
    case NotStarted = 'not_started';
    case InProgress = 'in_progress';
    /** Every required step is done. Optional settings may still be unconfigured. */
    case Completed = 'completed';
    /** No activity for a long time. Resumes as soon as someone from the school continues. */
    case Abandoned = 'abandoned';

    public function label(): string
    {
        return match ($this) {
            self::NotStarted => 'Not started',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::Abandoned => 'Abandoned',
        };
    }
}
