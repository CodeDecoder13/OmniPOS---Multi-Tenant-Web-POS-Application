<?php

return [

    // Master switch for the SociaMart link (sign-in, provisioning, sync). Off until the pilot.
    'enabled' => (bool) env('SOCIAMART_LINK_ENABLED', false),

    'base_url' => env('SOCIAMART_BASE_URL', 'https://sociamart.com'),

    // Secrets come from the environment only, never from this file.
    'client_id' => env('SOCIAMART_CLIENT_ID'),
    'client_secret' => env('SOCIAMART_CLIENT_SECRET'),
    'redirect' => env('SOCIAMART_REDIRECT_URI', rtrim((string) env('APP_URL', ''), '/').'/auth/sociamart/callback'),

    // ---- Private SociaMart API (SociaMart POS calls it; SociaMart POS exposes no API of its own). See docs/sociamart-api-client.md. ----

    // Master switch for every API call (plan/staff sync, order pull, stock push). Off: no HTTP request is ever made.
    'api_enabled' => (bool) env('SOCIAMART_API_ENABLED', false),
    // Origin of the SociaMart API, https only (for example https://sociamart.com). Paths are fixed under /api/pos/v1.
    'api_url' => env('SOCIAMART_API_URL'),
    // Used by tests only (not read from the environment): allows an http:// api_url.
    'api_allow_insecure_http' => false,
    // client_id and client_secret above also serve the client_credentials login. The signing secret is separate.
    'signing_secret' => env('SOCIAMART_SIGNING_SECRET'),
    'api_scopes' => ['pos:seller:read', 'pos:orders:read', 'pos:stock:write', 'pos:coupons:redeem'],
    // Asked for as well, but dropped (for an hour) when an older SociaMart refuses it as an unknown scope.
    'api_optional_scopes' => ['pos:buyers:read'],
    'api_timeout' => 5, // seconds
    'api_retries' => 3, // retries after the first attempt, on connection errors and 5xx only
    'api_backoff_ms' => [200, 1000, 3000],
    'sync_interval_minutes' => (int) env('SOCIAMART_SYNC_INTERVAL', 15),
    'order_poll_minutes' => (int) env('SOCIAMART_ORDER_POLL_MINUTES', 1),
    'stock_push_debounce_seconds' => (int) env('SOCIAMART_STOCK_PUSH_DEBOUNCE', 30),

    // Alerts (sociamart:check-health): minutes without a successful order fetch, and failed pulls in a row.
    'alert_orders_stale_minutes' => (int) env('SOCIAMART_ALERT_STALE_MINUTES', 10),
    'alert_failure_threshold' => (int) env('SOCIAMART_ALERT_FAILURES', 5),

    // A SociaMart sign-in lasts at most this long, however active; then the user signs in again and the role is re-checked.
    'session_max_minutes' => (int) env('SOCIAMART_SESSION_MAX_MINUTES', 480),

    'scopes' => ['openid', 'profile', 'email'],

    // SociaMart plan tier => SociaMart POS plan slug.
    'plan_map' => [
        'micro' => 'micro',
        'small' => 'small',
        'medium' => 'medium',
        'enterprise' => 'enterprise',
    ],
];
