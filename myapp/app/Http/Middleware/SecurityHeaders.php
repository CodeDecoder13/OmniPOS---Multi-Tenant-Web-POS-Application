<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the standard browser security headers to every response.
 *
 * The Content-Security-Policy only goes on HTML pages (it is what the browser applies to the page, and adding it to
 * downloads such as receipt PDFs gains nothing and can upset the built-in viewers). Inline scripts must carry the
 * per-request nonce (Vite::cspNonce()); the Vite tags add it by themselves.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('security.headers')) {
            return $next($request);
        }

        $mode = (string) config('security.csp');
        $nonce = $mode !== 'off' ? Vite::useCspNonce() : null;

        $response = $next($request);

        // PHP adds X-Powered-By (it names the PHP version) itself; it is not part of the Laravel response, so remove it here.
        header_remove('X-Powered-By');
        $response->headers->remove('X-Powered-By');

        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => 'same-origin-allow-popups',
        ];

        $maxAge = (int) config('security.hsts_max_age');
        if ($maxAge > 0 && $request->isSecure()) {
            // No includeSubDomains/preload: store subdomains and the SociaMart link must not be forced by this header.
            $headers['Strict-Transport-Security'] = "max-age={$maxAge}";
        }

        $isHtml = str_contains((string) $response->headers->get('Content-Type'), 'text/html');
        if ($nonce !== null && $isHtml && in_array($mode, ['enforce', 'report-only'], true)) {
            $headers[$mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only'] = $this->policy($nonce);
        }

        foreach ($headers as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    private function policy(string $nonce): string
    {
        $dev = $this->viteDevServer();
        $fonts = 'https://fonts.bunny.net https://rsms.me';

        $directives = [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'".($dev ? " {$dev}" : ''),
            // Vue binds inline style attributes all over the app, so styles keep 'unsafe-inline'.
            "style-src 'self' 'unsafe-inline' {$fonts}".($dev ? " {$dev}" : ''),
            "font-src 'self' data: {$fonts}".($dev ? " {$dev}" : ''),
            "img-src 'self' data: blob: https:",
            "connect-src 'self'".($dev ? " {$dev} ".str_replace('http', 'ws', $dev) : ''),
            "object-src 'none'",
            "base-uri 'self'",
            "frame-ancestors 'none'",
            $this->formAction(),
        ];
        if (config('app.env') === 'production') {
            $directives[] = 'upgrade-insecure-requests';
        }
        if ($uri = config('security.csp_report_uri')) {
            $directives[] = 'report-uri '.$uri;
        }

        return implode('; ', $directives);
    }

    /**
     * Forms may only post to this app. The SociaMart sign-in is started from a form on /login and redirects off-site, and
     * Chrome applies form-action to those redirects too, so the SociaMart origin and its subdomains (seller, admin) are allowed.
     */
    private function formAction(): string
    {
        $sources = ["'self'"];
        $host = parse_url((string) config('sociamart.base_url'), PHP_URL_HOST);
        // Only a plain hostname may become a source: a space or `*` in the setting would otherwise add tokens to the policy.
        if (is_string($host) && preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $host) === 1) {
            $sources[] = "https://{$host}";
            $sources[] = "https://*.{$host}";
        }

        return 'form-action '.implode(' ', $sources);
    }

    /** While `npm run dev` runs, the page loads scripts from the Vite server: allow exactly that origin. */
    private function viteDevServer(): ?string
    {
        $hot = public_path('hot');
        if (! is_file($hot)) {
            return null;
        }
        $parts = parse_url(trim((string) file_get_contents($hot)));

        return isset($parts['scheme'], $parts['host']) ? $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '') : null;
    }
}
