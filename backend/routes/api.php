<?php

declare(strict_types=1);

use App\Http\Controllers\Api\GameController;
use Illuminate\Support\Facades\Route;

Route::middleware('throttle:60,1')->group(function (): void {
    Route::get('/games', [GameController::class, 'index']);
});
