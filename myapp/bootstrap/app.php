<?php

use App\Http\Middleware\CheckBranchFeature;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckPlanAccess;
use App\Http\Middleware\EnsureSociaMartEnabled;
use App\Http\Middleware\EnsureSociaMartSessionFresh;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\ThrottleRegistration;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            require __DIR__.'/../routes/admin.php';
            require __DIR__.'/../routes/tenant.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->encryptCookies(except: ['appearance', 'palette', 'sidebar_state']);

        // Every response (web, API and health check) gets the browser security headers.
        $middleware->append(SecurityHeaders::class);

        $middleware->web(append: [
            ThrottleRegistration::class,
            EnsureSociaMartSessionFresh::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'sociamart.enabled' => EnsureSociaMartEnabled::class,
            'tenant' => IdentifyTenant::class,
            'can-do' => CheckPermission::class,
            'branch-feature' => CheckBranchFeature::class,
            'check-plan' => CheckPlanAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Business-rule failures thrown as abort(422, '...') (for example "Only a pending transfer can be shipped")
        // would otherwise show Inertia's generic error page. Send the person back with the message as a toast instead.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 422 && $e->getMessage() !== '' && $request->header('X-Inertia')) {
                return back()->with('error', $e->getMessage());
            }
        });
    })->create();
