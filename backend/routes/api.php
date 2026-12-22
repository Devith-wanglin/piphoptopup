<?php

declare(strict_types=1);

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
