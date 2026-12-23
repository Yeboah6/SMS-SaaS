<?php

return [
    /*
     * Spatie team id used for platform-level (KEKStudios) role assignments. School ids start at 1, so 0 can never collide
     * with a school. (Spatie's pivot tables cannot hold NULL team ids.)
     */
    'platform_team_id' => 0,

    'guard' => 'web',

    'invitations' => [
        'ttl_days' => (int) env('INVITATION_TTL_DAYS', 7),
    ],
];
