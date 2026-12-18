<?php

return [

    // Master switch for the SociaMart link (sign-in, provisioning, sync). Off until the pilot.
    'enabled' => (bool) env('SOCIAMART_LINK_ENABLED', false),

    'base_url' => env('SOCIAMART_BASE_URL', 'https://sociamart.com'),

    // Secrets come from the environment only, never from this file.
    'client_id' => env('SOCIAMART_CLIENT_ID'),
    'client_secret' => env('SOCIAMART_CLIENT_SECRET'),
    'redirect' => env('SOCIAMART_REDIRECT_URI', rtrim((string) env('APP_URL', ''), '/').'/auth/sociamart/callback'),

    // Shared HMAC secret for the signed plan-sync call from SociaMart; empty means the endpoint refuses everything.
    'webhook_secret' => env('SOCIAMART_WEBHOOK_SECRET'),
    // Static bearer token SociaMart sends on /api/v1 stock calls; empty means those endpoints answer 503.
    'service_token' => env('SOCIAMART_SERVICE_TOKEN'),

    'webhook_window' => (int) env('SOCIAMART_WEBHOOK_WINDOW', 300), // seconds a signed call stays valid

    // A SociaMart sign-in lasts at most this long, however active; then the user signs in again and the role is re-checked.
    'session_max_minutes' => (int) env('SOCIAMART_SESSION_MAX_MINUTES', 480),

    'scopes' => ['openid', 'profile', 'email'],

    // SociaMart plan tier => OmniPOS plan slug.
    'plan_map' => [
        'micro' => 'micro',
        'small' => 'small',
        'medium' => 'medium',
        'enterprise' => 'enterprise',
    ],
];
