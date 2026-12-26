<?php

namespace App\Enums\Sms;

/** Phase 13. GSM-7 (the standard SMS alphabet) or UCS-2 (anything outside it, such as emoji or many accents). */
enum SmsEncoding: string
{
    case Gsm7 = 'gsm7';
    case Ucs2 = 'ucs2';

    public function label(): string
    {
        return match ($this) {
            self::Gsm7 => 'Standard (GSM-7)',
            self::Ucs2 => 'Unicode (UCS-2)',
        };
    }
}
