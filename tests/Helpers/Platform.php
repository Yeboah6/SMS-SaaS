<?php

/**
 * A complete, valid platform settings form body, optionally with overrides.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function settingsPayload(array $overrides = []): array
{
    return array_merge([
        'general_platform_name' => 'School Management System',
        'general_platform_description' => '',
        'general_support_email' => 'support@kek.test',
        'general_support_phone' => '',
        'general_default_timezone' => 'Africa/Accra',
        'general_default_currency' => 'GHS',
        'regional_default_country' => 'GH',
        'regional_default_locale' => 'en',
        'regional_supported_currencies' => ['GHS'],
        'notifications_school_registration' => true,
        'notifications_school_status' => true,
        'notifications_support' => true,
        'notifications_admin_email' => '',
    ], $overrides);
}
