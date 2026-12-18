<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Static bearer token shared with SociaMart (config sociamart.service_token). Empty token disables the API. */
class VerifySociaMartServiceToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('sociamart.service_token');

        abort_if($token === '', 503, 'Not configured.');
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401, 'Unauthorized.');

        return $next($request);
    }
}
