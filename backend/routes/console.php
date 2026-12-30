<?php

declare(strict_types=1);

use App\Jobs\PruneInventoryJob;
use App\Services\Inventory\StockSyncService;
use App\Services\Inventory\SupplierBalanceService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// These run inside the scheduler. A PHP process of its own for every run would need seconds to start on Docker for Windows,
// and the log would only say "failed with exit code [1]" and not why.
foreach (['payments:poll-pending', 'topix:poll-pending'] as $command) {
    Schedule::call(fn (): int => Artisan::call($command))
        ->name($command)
        ->everyTenSeconds()
        // With the default of 24 hours, one killed run would stop all payment checks for a day.
        ->withoutOverlapping(10);
}

// Only queues a job. A request to a supplier in here would make the payment checks above wait.
Schedule::call(fn () => app(StockSyncService::class)->dispatchDue())
    ->name('inventory:dispatch-due')
    ->everyMinute()
    ->when(fn (): bool => config('inventory.sync_enabled'))
    ->withoutOverlapping(10);

Schedule::call(fn () => app(SupplierBalanceService::class)->dispatchChecks())
    ->name('suppliers:check-balances')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

Schedule::job(new PruneInventoryJob)->name('inventory:prune')->dailyAt('04:10')->timezone('Asia/Phnom_Penh');

// The alert outbox and the stuck orders. They only queue jobs and write rows, so they never call a supplier or Telegram.
foreach (['alerts:sweep', 'alerts:check-stuck-orders'] as $command) {
    Schedule::call(fn (): int => Artisan::call($command))
        ->name($command)
        ->everyMinute()
        ->withoutOverlapping(10);
}
