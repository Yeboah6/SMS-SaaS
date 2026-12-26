<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 12. How a message reaches someone. In-app notifications are stored and shown in the notification centre; email
 * is queued and sent by the queue worker. SMS is an integration point only: it can be chosen as a preference, but
 * nothing is sent, charged or queued until the SMS module (Phase 13) provides a sender.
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
