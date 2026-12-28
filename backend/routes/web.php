<?php

declare(strict_types=1);

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// For monitoring. No session and no rate limit, because both need the services that are checked here.
Route::get('/healthz', HealthController::class)->withoutMiddleware('web');
