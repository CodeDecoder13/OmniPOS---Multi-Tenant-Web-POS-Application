<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Caps how long a SociaMart sign-in lasts, however busy the session is, so a role SociaMart removed
 * stops working at the next sign-in (the role is re-checked there). Only applies to SociaMart-linked users.
 */
class EnsureSociaMartSessionFresh
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (config('sociamart.enabled') && $user?->sociamart_user_id
            && (int) $request->session()->get('sociamart_checked_at', 0) < now()->subMinutes((int) config('sociamart.session_max_minutes'))->timestamp) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            // An XHR cannot follow the redirect on to SociaMart (another origin): Inertia gets a full-page visit, fetch/axios a 401.
            if ($request->header('X-Inertia')) {
                return Inertia::location('/auth/sociamart/redirect');
            }

            return $request->expectsJson()
                ? response()->json(['message' => 'Your session has ended. Sign in with SociaMart again.'], 401)
                : redirect('/auth/sociamart/redirect', 303);
        }

        return $next($request);
    }
}
