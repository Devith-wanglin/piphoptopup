<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AuthController as AdminAuthController;
use App\Http\Controllers\Api\GameController;
use App\Http\Controllers\Api\MlbbController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PackageController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/games', [GameController::class, 'index']);
    Route::get('/packages', [PackageController::class, 'index']);
    Route::post('/mlbb/lookup', [MlbbController::class, 'lookup']);
    Route::post('/orders', [OrderController::class, 'store']);
    Route::get('/orders/{orderNumber}', [OrderController::class, 'show']);
});

Route::prefix('admin')->group(function (): void {
    // The third value gives this limit its own counter. Without it, the public API calls of the same IP would count too.
    Route::post('/login', [AdminAuthController::class, 'login'])->middleware('throttle:10,1,admin-login');

    Route::middleware(['auth:sanctum', 'role:admin', 'throttle:120,1,admin'])->whereNumber('id')->group(function (): void {
        Route::post('/logout', [AdminAuthController::class, 'logout']);
    });
});
