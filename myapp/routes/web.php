<?php

use App\Http\Controllers\Auth\SociaMartController;
use App\Http\Controllers\Auth\VerifyEmailOtpController;
use App\Http\Controllers\ReceiptController;
use App\Http\Middleware\TrackPageVisit;
use App\Models\Plan;
use App\Models\User;
use App\Notifications\LoginAlertNotification;
use App\Notifications\VerifyEmailOtpNotification;
use App\Notifications\WelcomeNotification;
use App\Services\Central\DashboardService;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Route;

// The four SociaMart plans, in tier order; limits come from the plans table (see PlanSeeder).
$sociamartPlans = fn () => Plan::active()
    ->whereIn('slug', array_values(config('sociamart.plan_map')))
    ->get(['id', 'name', 'slug', 'price', 'features', 'max_branches', 'max_users', 'max_products'])
    ->sortBy(fn (Plan $plan) => array_search($plan->slug, array_values(config('sociamart.plan_map'))))
    ->values();

Route::middleware(TrackPageVisit::class)->group(function () use ($sociamartPlans) {
    Route::get('/', fn () => inertia('Welcome', [
        'plans' => $sociamartPlans(),
        'siteStats' => app(DashboardService::class)->getPublicStats(),
    ]))->name('home');

    Route::get('/features', fn () => inertia('Features'))->name('features');

    Route::get('/how-it-works', fn () => inertia('HowItWorks'))->name('how-it-works');

    Route::get('/pricing', fn () => inertia('Pricing', ['plans' => $sociamartPlans()]))->name('pricing');

    Route::get('/about', fn () => inertia('About'))->name('about');

    Route::get('/privacy', fn () => inertia('PrivacyPolicy'))->name('privacy');

    Route::get('/terms', fn () => inertia('TermsOfUse'))->name('terms');
});

// Stores are created from SociaMart now, so there is no public sign-up and no plan can be picked here.
// CreateNewUser/RegisterService stay for internal use (seeders, tests) but no route reaches them.
// Flag on: go to SociaMart sign-in. Flag off: the login page (never a dead end).
Route::match(['get', 'post'], '/register', function () {
    return config('sociamart.enabled')
        ? redirect()->route('sociamart.redirect')
        : redirect()->route('login')->with('status', 'Sign-up is not open here. Sign in with your '.config('brand.company').' account or ask your store owner for access.');
})->name('register');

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
