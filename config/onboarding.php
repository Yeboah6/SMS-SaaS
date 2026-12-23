<?php

/*
 * School onboarding (Phase 8). See docs/11-school-onboarding.
 */
return [
    'registration' => [
        // How long the emailed confirmation link of a public registration stays valid.
        'link_ttl_hours' => (int) env('ONBOARDING_LINK_TTL_HOURS', 48),
        // Pending (unconfirmed) registrations allowed per email address at a time; older ones are cancelled.
        'max_pending_per_email' => (int) env('ONBOARDING_MAX_PENDING_PER_EMAIL', 3),
    ],

    // Days without set-up activity before a reminder is emailed (once per quiet spell).
    'reminder_after_days' => (int) env('ONBOARDING_REMINDER_AFTER_DAYS', 3),

    // Days without set-up activity before onboarding is marked abandoned. It resumes when the school continues.
    'abandon_after_days' => (int) env('ONBOARDING_ABANDON_AFTER_DAYS', 30),
];
