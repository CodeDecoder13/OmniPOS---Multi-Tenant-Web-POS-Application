<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Validation\Rule;

class PaletteController extends Controller
{
    /** Save the signed-in user's colour palette (SMART-63). */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'palette' => ['required', 'string', Rule::in(User::PALETTES)],
        ]);

        $request->user()->forceFill(['color_palette' => $data['palette']])->save();

        // The cookie lets the login page (no user yet) show the palette this browser last used.
        Cookie::queue(Cookie::make('palette', $data['palette'], 60 * 24 * 365, '/', null, null, false, false, 'lax'));

        return back();
    }
}
