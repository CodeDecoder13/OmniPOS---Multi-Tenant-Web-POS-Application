<?php

use App\Http\Controllers\Auth\SociaMartController;
use App\Http\Controllers\Auth\VerifyEmailOtpController;
use App\Http\Controllers\ReceiptController;
use App\Http\Middleware\TrackPageVisit;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\User;
use App\Notifications\LoginAlertNotification;
use App\Notifications\VerifyEmailOtpNotification;
use App\Notifications\WelcomeNotification;
use App\Services\Central\DashboardService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Features;

Route::middleware(TrackPageVisit::class)->group(function () {
    Route::get('/', function () {
        $publicStats = app(DashboardService::class)->getPublicStats();

        return inertia('Welcome', [
            'canRegister' => Features::enabled(Features::registration()),
            'plans' => Plan::active()->orderBy('price')->get(['name', 'slug', 'price', 'features', 'max_branches', 'max_users', 'max_products']),
            'siteStats' => $publicStats,
        ]);
    })->name('home');

    Route::get('/features', fn () => inertia('Features', [
        'canRegister' => Features::enabled(Features::registration()),
    ]))->name('features');

    Route::get('/how-it-works', fn () => inertia('HowItWorks', [
        'canRegister' => Features::enabled(Features::registration()),
    ]))->name('how-it-works');

    Route::get('/pricing', fn () => inertia('Pricing', [
        'canRegister' => Features::enabled(Features::registration()),
        'plans' => Plan::active()->orderBy('price')->get(['id', 'name', 'slug', 'price', 'features', 'max_branches', 'max_users', 'max_products']),
    ]))->name('pricing');

    Route::get('/about', function () {
        return inertia('About', [
            'canRegister' => Features::enabled(Features::registration()),
        ]);
    })->name('about');

    Route::get('/privacy', function () {
        return inertia('PrivacyPolicy', [
            'canRegister' => Features::enabled(Features::registration()),
        ]);
    })->name('privacy');

    Route::get('/terms', function () {
        return inertia('TermsOfUse', [
            'canRegister' => Features::enabled(Features::registration()),
        ]);
    })->name('terms');
});

// 404 unless SOCIAMART_LINK_ENABLED, so with the flag off sign-in behaves exactly as before.
Route::middleware(['sociamart.enabled', 'throttle:10,1'])->group(function () {
    Route::get('auth/sociamart/redirect', [SociaMartController::class, 'redirect'])->name('sociamart.redirect');
    Route::get('auth/sociamart/callback', [SociaMartController::class, 'callback'])->name('sociamart.callback');

    Route::middleware('guest')->group(function () {
        Route::get('auth/sociamart/link', [SociaMartController::class, 'showLink'])->name('sociamart.link');
        Route::post('auth/sociamart/link', [SociaMartController::class, 'confirmLink'])->name('sociamart.link.confirm');
    });
});

Route::middleware(['auth', 'throttle:6,1'])->group(function () {
    Route::post('/email/verify-otp', [VerifyEmailOtpController::class, 'verify'])
        ->name('verification.verify-otp');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', function () {
        $user = auth()->user();
        $tenant = $user->tenants()->first();

        if ($tenant) {
            return redirect("/{$tenant->slug}/dashboard")->with('showWelcome', true);
        }

        return inertia('Dashboard');
    })->name('dashboard');
});

Route::post('/promo-codes/validate', function (Request $request) {
    $request->validate([
        'code' => ['required', 'string'],
        'plan' => ['required', 'string'],
    ]);

    $promo = PromoCode::where('code', strtoupper($request->code))->first();

    if (! $promo || ! $promo->isValidForPlan($request->plan)) {
        return response()->json([
            'valid' => false,
            'message' => 'Invalid or expired promo code.',
        ], 422);
    }

    $message = $promo->discount_type->value === 'percentage'
        ? "{$promo->discount_value}% discount applied!"
        : '₱'.number_format($promo->discount_value, 2).' discount applied!';

    return response()->json([
        'valid' => true,
        'message' => $message,
        'discount_type' => $promo->discount_type->value,
        'discount_value' => $promo->discount_value,
    ]);
})->middleware('throttle:10,1');

// Mail preview routes (local only)
if (app()->isLocal()) {
    Route::get('/mail-preview/{type}', function (string $type) {
        $notification = match ($type) {
            'welcome' => new WelcomeNotification('My Coffee Shop'),
            'login' => new LoginAlertNotification('127.0.0.1', 'Mozilla/5.0 Chrome/120.0'),
            'verify' => new VerifyEmailOtpNotification('482916'),
            'reset' => new ResetPassword('fake-token-preview'),
            default => abort(404),
        };

        $user = User::first() ?? new User(['name' => 'John Doe', 'email' => 'john@example.com']);

        if ($type === 'verify') {
            return $notification->toMail($user)->render();
        }

        return $notification->toMail($user)->render();
    })->name('mail.preview');
}

// Public receipt route (no auth required)
Route::get('/receipts/{token}', [ReceiptController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('receipts.show')
    ->where('token', '[A-Za-z0-9]{64}');

require __DIR__.'/settings.php';
