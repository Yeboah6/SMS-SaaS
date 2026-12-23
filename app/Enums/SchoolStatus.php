<?php

namespace App\Enums;

enum SchoolStatus: string
{
    /** Registered, set-up not yet complete or approved. */
    case Onboarding = 'onboarding';
    /** Fully set up and allowed to use the platform. */
    case Active = 'active';
    /** Temporarily blocked by the platform (for example unpaid or policy breach). Data is retained. */
    case Suspended = 'suspended';
    /** Closed permanently or by request. Data is retained according to policy. */
    case Deactivated = 'deactivated';
}
