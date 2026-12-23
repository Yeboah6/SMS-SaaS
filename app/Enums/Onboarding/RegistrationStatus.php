<?php

namespace App\Enums\Onboarding;

enum RegistrationStatus: string
{
    /** Waiting for the administrator to open the emailed link. */
    case Pending = 'pending';
    /** Confirmed: the school and its onboarding exist. */
    case Completed = 'completed';
    case Expired = 'expired';
    /** Replaced by a newer registration for the same address and school. */
    case Cancelled = 'cancelled';
}
