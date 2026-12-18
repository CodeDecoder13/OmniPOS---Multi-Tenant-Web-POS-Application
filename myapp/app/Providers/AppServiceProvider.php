<?php

namespace App\Providers;

use App\Events\LowStockReached;
use App\Events\OrderCompleted;
use App\Events\OrderRefunded;
use App\Events\OrderVoided;
use App\Listeners\LogOrderActivity;
use App\Listeners\SendAutoReceiptEmail;
use App\Socialite\SociaMartProvider;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Laravel\Socialite\Facades\Socialite;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // One budget per store so a busy seller cannot starve the others sharing SociaMart's server IP.
        RateLimiter::for('sociamart-stock', fn (Request $request) => Limit::perMinute(300)->by((string) $request->route('slug')));

        $this->configureDefaults();
        $this->registerEvents();

        Socialite::extend('sociamart', fn ($app) => Socialite::buildProvider(SociaMartProvider::class, config('sociamart'))
            ->setScopes(config('sociamart.scopes')));

        // Suppliers, purchase orders, transfers, promotions, tables, refunds etc. live in this subfolder;
        // without this a fresh database never gets them. Each migration skips itself if the table exists.
        $this->loadMigrationsFrom(database_path('migrations/tenant'));
    }

    protected function registerEvents(): void
    {
        // LowStockReached and SendAutoReceiptEmail listeners are auto-discovered from app/Listeners;
        // registering them here too made every one run twice. Only LogOrderActivity needs explicit wiring.
        Event::listen(OrderCompleted::class, LogOrderActivity::class);
        Event::listen(OrderVoided::class, LogOrderActivity::class);
        Event::listen(OrderRefunded::class, LogOrderActivity::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
