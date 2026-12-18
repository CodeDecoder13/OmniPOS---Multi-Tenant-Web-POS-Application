<?php

use App\Http\Controllers\Api\SociaMartPlanSyncController;
use App\Http\Controllers\Api\SociaMartStockController;
use Illuminate\Support\Facades\Route;

// Served under /api.

// Signed call from SociaMart (HMAC, not a service token): a store's plan or plan status changed.
Route::post('sociamart/plan-sync', SociaMartPlanSyncController::class)
    ->middleware(['sociamart.enabled', 'throttle:60,1', 'sociamart.signature'])
    ->name('api.sociamart.plan-sync');

// Stock service for SociaMart (static service token). Isolation is by store slug: every call is confined to that store's link.
Route::prefix('v1/stores/{slug}/stock')
    ->middleware(['throttle:sociamart-stock', 'sociamart.enabled', 'sociamart.token'])
    ->group(function () {
        Route::get('/', [SociaMartStockController::class, 'index'])->name('api.stock.index');
        Route::post('deductions', [SociaMartStockController::class, 'deduct'])->name('api.stock.deduct');
        Route::post('restocks', [SociaMartStockController::class, 'restock'])->name('api.stock.restock');
    });
