<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('hospitable:check-token')->dailyAt('08:00');
Schedule::command('hospitable:sync-calendar')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('hospitable:sync-reservations')->hourly()->withoutOverlapping();
Schedule::command('hospitable:sync-taxes')->dailyAt('03:00')->withoutOverlapping();
Schedule::command('hospitable:sync-reviews --all')->dailyAt('04:00')->withoutOverlapping();

// Works the queue (webhooks and other background jobs) from cron alone, so
// no long-running worker has to be kept alive on the server. The lock lasts 5
// minutes: with the default of 24 hours, a worker the host killed kept every
// later one from starting for a day.
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(5);
Schedule::command('bookings:expire-abandoned')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('bookings:expire-unverified')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('bookings:lapse-approvals')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('bookings:charge-due')->dailyAt('10:00')->withoutOverlapping();
Schedule::command('bookings:rent-reminders')->dailyAt('14:00')->withoutOverlapping();
Schedule::command('bookings:condition-statements')->dailyAt('15:00')->withoutOverlapping();
Schedule::command('bookings:review-requests')->hourly()->withoutOverlapping();
