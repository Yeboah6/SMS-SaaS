<?php

use Laravel\Fortify\Features;

return [
    'guard' => 'web',
    'middleware' => ['web'],
    'auth_middleware' => 'auth',
    'passwords' => 'users',
    'username' => 'email',
    'email' => 'email',
    'views' => true,
    'home' => '/platform',
    'prefix' => '',
    'domain' => null,
    'lowercase_usernames' => true,
    'limiters' => [
        'login' => 'login',
    ],
    'paths' => [],
    'redirects' => [],

    // Public registration is intentionally disabled: schools and their users are
    // onboarded by KEKStudios or invited (later phases). Only password reset is enabled.
    'features' => [
        Features::resetPasswords(),
    ],
];
