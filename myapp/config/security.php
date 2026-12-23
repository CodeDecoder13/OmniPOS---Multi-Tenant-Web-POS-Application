<?php

return [
    // Master switch for the response security headers (SecurityHeaders middleware).
    'headers' => (bool) env('SECURITY_HEADERS_ENABLED', true),

    // Content-Security-Policy: 'enforce', 'report-only' (browser only logs violations) or 'off'.
    'csp' => env('SECURITY_CSP_MODE', 'enforce'),

    // Where browsers may POST violation reports; leave empty to just see them in the browser console.
    'csp_report_uri' => env('SECURITY_CSP_REPORT_URI'),

    // HSTS lifetime in seconds, sent on HTTPS responses only. 0 turns it off.
    'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 31536000),
];
