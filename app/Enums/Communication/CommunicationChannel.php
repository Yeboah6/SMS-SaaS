<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 12. How a message reaches someone. In-app notifications are stored and shown in the notification centre; email
 * is queued and sent by the queue worker. SMS (Phase 13) is queued to the member's mobile number through SmsDispatcher
 * and charged to the school's SMS wallet.
 */
enum CommunicationChannel: string
{
    use HasLabels;

    case InApp = 'in_app';
    case Email = 'email';
    case Sms = 'sms';

    public function label(): string
    {
        return match ($this) {
            self::InApp => 'In the app',
            self::Email => 'Email',
            self::Sms => 'SMS',
        };
    }
}
