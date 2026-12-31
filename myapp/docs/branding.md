# Branding: what is a placeholder and where to change it

The product is **SociaMart POS**. "OmniPOS" appears only as the footer credit
`OmniPOS, an in-house product of SociaMart`. SociaMart's real logo, colours and fonts are not in the repo,
so everything below marked PLACEHOLDER must be replaced before launch.

## Change these (and only these)

| What | Where |
| ---- | ----- |
| Product name | `APP_NAME` in `.env` (also set it on Railway). Read by `config/brand.php`, the Inertia `brand` prop, emails, receipts, page titles (`VITE_APP_NAME` follows `APP_NAME`, rebuild the front end after changing it). |
| Tagline, description, footer credit, support email, domain | `config/brand.php` (`BRAND_DOMAIN` and `BRAND_SUPPORT_EMAIL` can be set in `.env`). |
| Colours | `resources/css/app.css`, block "SOCIAMART THEME": the `--color-brand-*` scale (primary) and `--color-brand-alt-*` scale (accent). The shadcn tokens (`--primary`, `--ring`, sidebar, charts) already point at them. |
| Fonts | `--font-brand-sans` and `--font-brand-display` in the same block, plus the `<link>` to the font in `resources/views/app.blade.php`. |
| Corner radius | `--brand-radius` in the same block. |
| Email colours | `color`, `color_mid`, `color_light`, `color_tint` in `config/brand.php` (inline styles cannot read CSS variables), and the same hex values at the top of `resources/views/vendor/mail/html/themes/default.css`. Keep both in step with the brand scale. |
| Logo mark in the app | `resources/js/components/BrandMark.vue` (a rounded square with the initial). Replace its template with the real logo. |
| Wordmark file | `public/images/logo.svg` and `public/images/icon.svg` |
| Favicon | `public/favicon.svg`, `public/favicon.ico` (32x32), `public/apple-touch-icon.png` (180x180) |
| Social share image | `public/og-image.png` (1200x630; this is the one the meta tags use) and `public/og-image.svg` (source) |
| Domain in static files | `public/sitemap.xml` and `public/robots.txt` hard-code `pos.sociamart.com`. Replace it with the real domain. |

The palette is green (`#1b9e4b`), white and grey. The PNG/ICO files were generated from the same colour; regenerate
them from the real logo.

## Deliberately not changed

- `omnipos-session` cookie and `omnipos-cache-` prefix (`SESSION_COOKIE`, `CACHE_PREFIX`): renaming them would log everyone out.
- Database names, composer package name, PHP namespaces, class names, env var names.
- Chart series colours inside report charts (`resources/js/components/reports/*`) are a data-visualisation palette, not brand colours.
- The seeded super admin email `admin@omnipos.com` (`database/seeders/AdminSeeder.php`) is a login, not branding.
- Terms of Use and Privacy Policy: only product and company names were swapped. The legal wording needs review.
