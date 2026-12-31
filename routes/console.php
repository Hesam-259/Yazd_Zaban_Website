<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Shared hosting: add this cron entry: * * * * * php /path/to/artisan schedule:run >> /dev/null 2>&1
Schedule::command('orders:expire')->everyMinute()->withoutOverlapping();
Schedule::command('payments:recover')->everyMinute()->withoutOverlapping();
Schedule::command('otp:deliver')->everyMinute()->withoutOverlapping();
Schedule::command('otp:prune')->dailyAt('03:15')->withoutOverlapping();
Schedule::command('certificates:reconcile')->hourly()->withoutOverlapping();
Schedule::command('auth:clear-resets')->daily();
Schedule::command('cache:prune-stale-tags')->hourly();
