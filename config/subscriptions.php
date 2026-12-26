<?php

/*
 * SaaS subscription engine (Phase 6). See docs/09-saas-subscriptions.
 *
 * These values are the approved commercial rules. Prices are NOT configured here: they live in the `prices` table,
 * are set by platform administrators, and stay unset until the costing exercise is complete.
 */
return [
    'currency' => env('SUBSCRIPTION_CURRENCY', 'GHS'),

    'trial' => [
        // Length of the free trial, in days.
        'days' => 14,
        // Days before the trial ends when the "trial nearing expiry" notice is sent (once).
        'reminder_days' => 3,
    ],

    'billing' => [
        // Annual price = monthly price x 12 x (100 - discount) / 100.
        'annual_discount_percent' => '10',
        // Length of a termly billing period in months. Independent of the school's academic calendar.
        'termly_months' => (int) env('SUBSCRIPTION_TERMLY_MONTHS', 4),
        // Days before the end of a paid period when the renewal amount is raised for the payment layer.
        'renewal_lead_days' => 7,
    ],

    'grace' => [
        // Grace period after a failed renewal payment or an unpaid renewal, in days.
        'days' => 7,
        // Days before the grace period ends when the "grace period ending" notice is sent (once).
        'reminder_days' => 2,
    ],

    'capacity' => [
        // Additional student capacity is sold in blocks of this many students.
        'block_size' => 50,
        // Percentage of permitted capacity at which the "capacity approaching limit" notice is sent.
        'warning_percent' => 90,
    ],

    'sms' => [
        // Whether a school on trial receives its plan's termly SMS allowance (trials include the plan's full feature set).
        'allowance_during_trial' => true,
    ],

    // Phase 13: school file storage. The quota is the plan's storage_quota_mb plus active storage add-ons (null = no
    // limit). Uploads that do not fit are refused on the server; the storage page warns from this percentage on.
    'storage' => [
        'warning_percent' => 90,
    ],
];
