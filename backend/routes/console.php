<?php

declare(strict_types=1);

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
