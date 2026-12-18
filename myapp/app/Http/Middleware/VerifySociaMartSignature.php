<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * HMAC-SHA256 over "{timestamp}.{raw body}" with the shared secret, sent as X-SociaMart-Timestamp and
 * X-SociaMart-Signature (hex, optional "sha256=" prefix). Stale timestamps and repeated signatures are rejected.
 */
class VerifySociaMartSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('sociamart.webhook_secret');
        $timestamp = (string) $request->header('X-SociaMart-Timestamp');
        $signature = strtolower(preg_replace('/^sha256=/i', '', (string) $request->header('X-SociaMart-Signature')));
        $window = (int) config('sociamart.webhook_window', 300);

        abort_if($secret === '', 503, 'Not configured.');
        abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= $window, 401, 'Stale or missing timestamp.');
        abort_unless(hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secret), $signature), 401, 'Bad signature.');

        // Only a valid signature is remembered, so junk cannot fill the cache; the entry outlives the window.
        abort_unless(Cache::add('sociamart:sig:'.$signature, 1, $window * 2), 409, 'Replay.');

        return $next($request);
    }
}
