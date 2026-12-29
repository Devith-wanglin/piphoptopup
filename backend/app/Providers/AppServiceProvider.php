<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\ServiceMode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        ServiceMode::enforce();

        // Shows an N+1 query as an error while we develop. Customers must never see that error.
        Model::preventLazyLoading(! $this->app->isProduction());

        // Error pages with debug mode show settings and code, so a forgotten APP_DEBUG=true must not count here.
        if ($this->app->environment('production')) {
            config(['app.debug' => false]);
        }

        // Every waiting customer asks 20 times per minute, and customers on one Wi-Fi or mobile carrier share an IP
        // address. So each order has its own limit. The second limit is only there to stop floods from one address.
        RateLimiter::for('order-status', fn (Request $request): array => [
            Limit::perMinute(60)->by("order:{$request->ip()}:{$request->route('publicToken')}"),
            Limit::perMinute(600)->by("ip:{$request->ip()}"),
        ]);

        // For all admins together, because one refresh of Topix already takes 4 of its 20 questions per minute.
        RateLimiter::for('inventory-refresh', fn (Request $request): Limit => Limit::perMinute(1)->by((string) $request->route('code')));
    }
}
