<?php

declare(strict_types=1);

use App\Http\Controllers\Api\BakongWebhookController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

// For monitoring. No session and no rate limit, because both need the services that are checked here.
Route::get('/healthz', HealthController::class)->withoutMiddleware('web');

// Server-to-server call: it has no session and no CSRF token, and is protected by its signature instead.
// The limit is per IP and all payments come from the same gateway, so it is higher than on the public API.
Route::post('/webhook/bakong', BakongWebhookController::class)
    ->withoutMiddleware('web')
    ->middleware('throttle:300,1');
