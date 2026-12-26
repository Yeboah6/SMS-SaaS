<?php

namespace App\Services\Sms;

/**
 * Phase 13. Turns a telephone number as typed on a school record into E.164 (+233241234567), or null when it cannot
 * be a mobile number. Numbers without a country code use config sms.default_country_code (Ghana: a leading 0 is
 * replaced by +233).
 */
final class PhoneNumber
{
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = preg_replace('/[\s().\-\/]/', '', trim($raw)) ?? '';

        if ($value === '') {
            return null;
        }

        if (str_starts_with($value, '00')) {
            $value = '+'.substr($value, 2);
        }

        if (! str_starts_with($value, '+')) {
            $country = preg_replace('/\D/', '', (string) config('sms.default_country_code', '233'));
            $value = str_starts_with($value, '0') ? '+'.$country.substr($value, 1) : (str_starts_with($value, $country) ? '+'.$value : '+'.$country.$value);
        }

        // E.164: + and 8 to 15 digits, no leading zero in the country code.
        return preg_match('/^\+[1-9]\d{7,14}$/', $value) === 1 ? $value : null;
    }
}
