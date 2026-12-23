<?php

namespace App\Enums\Onboarding;

/** How the school wants to start on its chosen plan. */
enum PlanOption: string
{
    /** The plan's free trial (one per school). */
    case Trial = 'trial';
    /** A paid subscription, active only after a provider-verified payment. */
    case Paid = 'paid';
    /** Enterprise: terms are arranged with the platform team. */
    case Custom = 'custom';
}
