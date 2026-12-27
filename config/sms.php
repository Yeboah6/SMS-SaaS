<?php

use App\Services\Sms\Providers\FakeSmsProvider;

/*
|--------------------------------------------------------------------------
| SMS (Phase 13)
|--------------------------------------------------------------------------
|
| No live SMS provider has been selected. Providers are configured by platform administrators (Platform → SMS →
| Providers) and stored in sms_providers with their credentials encrypted. A provider record names a "driver": the
| adapter class below that talks to that provider. Only the test adapter exists so far; adding a real provider means
| writing one adapter that implements App\Contracts\Sms\SmsProvider and listing it here (see
| docs/16-sms-storage-and-addons/sms-providers.md). Nothing in the sending, charging or delivery logic changes.
|
*/

return [

    'drivers' => [
        // Test and development adapter: never contacts anyone. Refused in production.
        'fake' => FakeSmsProvider::class,
    ],

    // Drivers that must never be used in production (they do not send real messages).
    'test_drivers' => ['fake'],

    // Numbers without a country code are read as numbers of this country (Ghana: 0241234567 -> +233241234567).
    'default_country_code' => env('SMS_DEFAULT_COUNTRY_CODE', '233'),

    // Defaults of the platform SMS policy (Platform → SMS → Settings stores the values actually used).
    'defaults' => [
        // Credits charged per SMS segment.
        'credits_per_segment' => 1,
        // Return the credits of a message the provider accepted but later reported undelivered. Most providers charge
        // for accepted messages, so this is off: credits are returned only when the provider refuses a message or
        // cannot be reached.
        'refund_undelivered' => false,
        // Unused included allowance. "term_end" (the confirmed commercial policy, Phase 13.1): what is left of a term's
        // allowance expires when that term ends, i.e. once the school closes it or moves to the next term, or after
        // its end date, whichever comes first. Purchased credits never expire. "carry_over" keeps unused included
        // credits in the wallet (the Phase 6 behaviour), and remains available as a platform policy choice.
        'allowance_expiry' => 'term_end',
        // Longest automatic message (alerts, reminders, confirmations), in segments; longer texts are shortened.
        'automatic_max_segments' => 2,
        // Bulk sends: longest message, and most recipients in one send.
        'bulk_max_segments' => 6,
        'bulk_max_recipients' => 2000,
        // A delivery report not received after this many hours is recorded as "not reported".
        'delivery_report_window_hours' => 72,
    ],

];
