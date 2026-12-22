<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The number in withoutOverlapping() is how many minutes a lock lasts if a task
// is killed before it can release it. The default is 24 hours, long enough for
// one bad run to make the next day's rent charges be skipped.
Schedule::command('hospitable:check-token')->dailyAt('08:00');
Schedule::command('hospitable:sync-calendar')->everyThirtyMinutes()->withoutOverlapping(60);
Schedule::command('hospitable:sync-reservations')->hourly()->withoutOverlapping(60);
Schedule::command('hospitable:sync-taxes')->dailyAt('03:00')->withoutOverlapping(60);
Schedule::command('hospitable:sync-reviews --all')->dailyAt('04:00')->withoutOverlapping(60);

// Works the queue (webhooks and other background jobs) from cron alone, so
// no long-running worker has to be kept alive on the server. The lock lasts 5
// minutes: with the default of 24 hours, a worker the host killed kept every
// later one from starting for a day.
Schedule::command('queue:work --stop-when-empty --max-time=50')->everyMinute()->withoutOverlapping(5);
Schedule::command('bookings:expire-abandoned')->everyFiveMinutes()->withoutOverlapping(60);
Schedule::command('bookings:expire-unverified')->everyFifteenMinutes()->withoutOverlapping(60);
Schedule::command('bookings:lapse-approvals')->everyFifteenMinutes()->withoutOverlapping(60);
Schedule::command('bookings:charge-due')->dailyAt('10:00')->withoutOverlapping(60);
Schedule::command('bookings:rent-reminders')->dailyAt('14:00')->withoutOverlapping(60);
Schedule::command('bookings:condition-statements')->dailyAt('15:00')->withoutOverlapping(60);
Schedule::command('bookings:review-requests')->hourly()->withoutOverlapping(60);
