<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Symfony\Component\HttpFoundation\Response;

class HandleAppearance
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        View::share('appearance', $request->cookie('appearance') ?? 'system');

        // A signed-in user's saved palette wins; guests (the login page) get the one this browser last used.
        $palette = $request->user()?->color_palette ?? $request->cookie('palette');
        View::share('palette', in_array($palette, User::PALETTES, true) ? $palette : User::PALETTES[0]);

        return $next($request);
    }
}
