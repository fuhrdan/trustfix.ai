<?php

return [
    'enabled' => filter_var(env('CALENDAR_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'providers' => [
        'google' => [
            'enabled' => filter_var(env('CALENDAR_GOOGLE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'client_id' => env('CALENDAR_GOOGLE_CLIENT_ID', ''),
            'client_secret' => env('CALENDAR_GOOGLE_CLIENT_SECRET', ''),
        ],
        'microsoft' => [
            'enabled' => filter_var(env('CALENDAR_MICROSOFT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
            'client_id' => env('CALENDAR_MICROSOFT_CLIENT_ID', ''),
            'client_secret' => env('CALENDAR_MICROSOFT_CLIENT_SECRET', ''),
        ],
    ],
    // The exact HTTPS frontend callback is registered with both OAuth providers.
    'redirect_uri' => env('CALENDAR_OAUTH_REDIRECT_URI', ''),
];
