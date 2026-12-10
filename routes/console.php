<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Needs the scheduler: `* * * * * php artisan schedule:run` (cron) in
// production, or `php artisan schedule:work` locally. Runs hourly so a
// missed run (server down at midnight) is caught up within the hour; the
// command is idempotent, so extra runs change nothing.
Schedule::command('subscriptions:expire')
    ->hourly()
    ->withoutOverlapping()
    ->onOneServer();
