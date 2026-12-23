<?php

namespace App\Enums\Subscriptions;

/** Delivery of service add-ons (training, onboarding). Other add-ons are not applicable. */
enum FulfilmentStatus: string
{
    case NotApplicable = 'not_applicable';
    case Pending = 'pending';
    case InProgress = 'in_progress';
    case Completed = 'completed';
}
