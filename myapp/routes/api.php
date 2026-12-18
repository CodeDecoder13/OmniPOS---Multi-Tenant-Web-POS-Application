<?php

use App\Http\Controllers\Api\SociaMartPlanSyncController;
use Illuminate\Support\Facades\Route;

// Served under /api. Step 7 adds the stock routes below with a service-token group of their own.

// Signed call from SociaMart (HMAC, not a service token): a store's plan or plan status changed.
Route::post('sociamart/plan-sync', SociaMartPlanSyncController::class)
    ->middleware(['sociamart.enabled', 'throttle:60,1', 'sociamart.signature'])
    ->name('api.sociamart.plan-sync');
