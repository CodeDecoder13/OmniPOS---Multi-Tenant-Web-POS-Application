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
use App\Http\Middleware\ThrottleRegistration;
use App\Http\Middleware\VerifySociaMartServiceToken;
use App\Http\Middleware\VerifySociaMartSignature;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            require __DIR__.'/../routes/admin.php';
            require __DIR__.'/../routes/tenant.php';
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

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
            'sociamart.signature' => VerifySociaMartSignature::class,
            'sociamart.token' => VerifySociaMartServiceToken::class,
            'tenant' => IdentifyTenant::class,
            'can-do' => CheckPermission::class,
            'branch-feature' => CheckBranchFeature::class,
            'check-plan' => CheckPlanAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Server-to-server callers (SociaMart) may not send Accept: application/json; never answer them with a redirect or HTML.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());

        // Business-rule failures thrown as abort(422, '...') (for example "Only a pending transfer can be shipped")
        // would otherwise show Inertia's generic error page. Send the person back with the message as a toast instead.
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 422 && $e->getMessage() !== '' && $request->header('X-Inertia')) {
                return back()->with('error', $e->getMessage());
            }
        });
    })->create();
