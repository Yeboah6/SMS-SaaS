<?php

/*
|--------------------------------------------------------------------------
| Payments (Phase 7)
|--------------------------------------------------------------------------
|
| Provider credentials come from the environment only. They are never stored in the database, never sent to the
| browser, and never written to logs or audit records. Use test credentials outside production: the gateways refuse
| live keys unless APP_ENV is production.
|
*/

return [

    // Provider used when the school does not choose one. A platform administrator can override it in the
    // billing settings screen (stored as a non-secret platform setting).
    'default_provider' => env('PAYMENTS_DEFAULT_PROVIDER', 'paystack'),

    // Let schools choose another configured provider at checkout.
    'allow_provider_choice' => (bool) env('PAYMENTS_ALLOW_PROVIDER_CHOICE', true),

    // HTTP timeouts (seconds) for provider API calls.
    'timeout' => (int) env('PAYMENTS_HTTP_TIMEOUT', 20),
    'connect_timeout' => (int) env('PAYMENTS_HTTP_CONNECT_TIMEOUT', 10),

    // A started checkout that the provider still reports as not completed is treated as pending (same provider and
    // reference kept) for this long; after it, a definitive "abandoned" result lets the school start a new attempt.
    'pending_attempt_minutes' => (int) env('PAYMENTS_PENDING_ATTEMPT_MINUTES', 30),

    // Invoices are due this many days after issue unless the billing action carries its own due date.
    'invoice_due_days' => (int) env('PAYMENTS_INVOICE_DUE_DAYS', 7),

    // Shown on receipts and invoices. Business details only, no secrets.
    'issuer' => [
        'name' => env('PAYMENTS_ISSUER_NAME', 'KEKStudios'),
        'address' => env('PAYMENTS_ISSUER_ADDRESS', ''),
        'email' => env('PAYMENTS_ISSUER_EMAIL', ''),
        'tax_id' => env('PAYMENTS_ISSUER_TAX_ID', ''),
    ],

    'providers' => [

        'paystack' => [
            'label' => 'Paystack',
            'enabled' => (bool) env('PAYSTACK_ENABLED', true),
            // test | live. Must match the keys (sk_test_ / sk_live_).
            'mode' => env('PAYSTACK_MODE', 'test'),
            'public_key' => env('PAYSTACK_PUBLIC_KEY'),
            'secret_key' => env('PAYSTACK_SECRET_KEY'),
            // Webhook signing secret (whsec_...) for the Paystack-Signature header.
            'webhook_secret' => env('PAYSTACK_WEBHOOK_SECRET'),
            // Accept the legacy X-Paystack-Signature header (HMAC-SHA512 of the body with the secret key). Enable only
            // for an account that has no webhook signing secret yet.
            'legacy_signature' => (bool) env('PAYSTACK_LEGACY_WEBHOOK_SIGNATURE', false),
            // Maximum age of the Paystack-Signature timestamp, in seconds (replay protection).
            'signature_tolerance' => (int) env('PAYSTACK_SIGNATURE_TOLERANCE', 300),
            'base_url' => env('PAYSTACK_BASE_URL', 'https://api.paystack.co'),
            // Channels enabled on the account, per currency. Only these are offered at checkout.
            'channels' => [
                'GHS' => array_values(array_filter(explode(',', (string) env('PAYSTACK_CHANNELS_GHS', 'card,mobile_money')))),
            ],
        ],

        'flutterwave' => [
            'label' => 'Flutterwave',
            'enabled' => (bool) env('FLUTTERWAVE_ENABLED', true),
            'mode' => env('FLUTTERWAVE_MODE', 'test'),
            'public_key' => env('FLUTTERWAVE_PUBLIC_KEY'),
            'secret_key' => env('FLUTTERWAVE_SECRET_KEY'),
            // The "secret hash" set in the Flutterwave dashboard; sent back in the verif-hash header.
            'secret_hash' => env('FLUTTERWAVE_SECRET_HASH'),
            'base_url' => env('FLUTTERWAVE_BASE_URL', 'https://api.flutterwave.com/v3'),
            'channels' => [
                'GHS' => array_values(array_filter(explode(',', (string) env('FLUTTERWAVE_CHANNELS_GHS', 'card,mobile_money')))),
            ],
        ],

    ],

];
