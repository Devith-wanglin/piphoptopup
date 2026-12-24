<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The lock expires after 10 minutes. With the default of 24 hours, one killed run would stop all payment checks for a day.
Schedule::command('payments:poll-pending')->everyTenSeconds()->withoutOverlapping(10);
Schedule::command('topix:poll-pending')->everyMinute()->withoutOverlapping(10);
