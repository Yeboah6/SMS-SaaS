<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum ContactMethod: string
{
    use HasLabels;

    case Phone = 'phone';
    case Sms = 'sms';
    case Email = 'email';
    case WhatsApp = 'whatsapp';

    public function label(): string
    {
        return match ($this) {
            self::Sms => 'SMS',
            self::WhatsApp => 'WhatsApp',
            default => ucfirst($this->value),
        };
    }
}
