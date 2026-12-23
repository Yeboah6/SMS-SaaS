<?php

namespace App\Enums;

enum SupportTicketCategory: string
{
    case General = 'general';
    case Billing = 'billing';
    case Technical = 'technical';
    case Account = 'account';
    case Onboarding = 'onboarding';
    case Other = 'other';
}
