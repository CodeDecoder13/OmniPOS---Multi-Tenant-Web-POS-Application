<?php

return [

    // Master switch for the SociaMart link (sign-in, provisioning, sync). Off until the pilot.
    'enabled' => (bool) env('SOCIAMART_LINK_ENABLED', false),

    'base_url' => env('SOCIAMART_BASE_URL', 'https://sociamart.com'),

    // Secrets come from the environment only, never from this file.
    'client_id' => env('SOCIAMART_CLIENT_ID'),
    'client_secret' => env('SOCIAMART_CLIENT_SECRET'),
    'redirect' => env('SOCIAMART_REDIRECT_URI', rtrim((string) env('APP_URL', ''), '/').'/auth/sociamart/callback'),

    'scopes' => ['openid', 'profile', 'email'],

    // SociaMart plan tier => OmniPOS plan slug.
    'plan_map' => [
        'micro' => 'micro',
        'small' => 'small',
        'medium' => 'medium',
        'enterprise' => 'enterprise',
    ],
];
