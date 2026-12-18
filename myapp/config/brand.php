<?php

/*
 * One place for the product identity shown to people: web pages (shared to Inertia as `brand`),
 * emails, receipts, page titles and meta tags. The real SociaMart values are not in the repo yet:
 * every value marked PLACEHOLDER must be confirmed. See docs/branding.md.
 */
return [

    // Product name shown everywhere. Set APP_NAME in .env (this reads config('app.name')).
    'name' => env('APP_NAME', 'SociaMart POS'),

    // Short company name, used in sentences ("a SociaMart seller").
    'company' => 'SociaMart',

    'tagline' => 'The point of sale for SociaMart sellers',

    'description' => 'SociaMart POS is the cloud point-of-sale for SociaMart sellers: sell in store, manage stock and staff, and keep your online and in-store inventory in step.',

    // PLACEHOLDER: public domain of the POS. Also hard-coded in public/sitemap.xml and public/robots.txt.
    'domain' => env('BRAND_DOMAIN', 'pos.sociamart.com'),

    // PLACEHOLDER: support address shown in emails, receipts-by-email and the deactivated page.
    'support_email' => env('BRAND_SUPPORT_EMAIL', 'support@sociamart.com'),

    // The only place the old product name may appear.
    'footer_credit' => 'OmniPOS, an in-house product of SociaMart',

    // PLACEHOLDER palette for emails (inline styles cannot read CSS variables).
    // Keep in step with the --brand-* scale in resources/css/app.css.
    'color' => '#4f46e5',       // brand-600
    'color_mid' => '#6366f1',   // brand-500
    'color_light' => '#818cf8', // brand-400
    'color_tint' => '#eef2ff',  // brand-50
];
