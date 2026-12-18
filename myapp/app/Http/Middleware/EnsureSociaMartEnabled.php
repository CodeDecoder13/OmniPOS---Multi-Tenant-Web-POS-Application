<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSociaMartEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('sociamart.enabled'), 404);

        return $next($request);
    }
}
