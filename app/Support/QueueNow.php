<?php

namespace App\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * For jobs that shouldn't wait for the queue worker, which cron starts once a
 * minute. The job goes on the queue as usual, so it is kept and retried if it
 * fails, and this request works the queue itself once the person has their
 * answer. If that doesn't happen for any reason, cron picks the job up.
 */
class QueueNow
{
    /** No more jobs are started after this many seconds; cron does the rest. */
    private const MAX_SECONDS = 20;

    public static function dispatch(ShouldQueue $job): void
    {
        dispatch($job);

        // A sync queue has already run it.
        if (config('queue.default') === 'sync') {
            return;
        }

        app()->terminating(function () {
            // The guest closing the page mustn't stop it halfway.
            ignore_user_abort(true);

            try {
                Artisan::call('queue:work', ['--stop-when-empty' => true, '--max-time' => self::MAX_SECONDS]);
            } catch (\Throwable $e) {
                Log::warning('Could not work the queue after the request, leaving it to cron', ['error' => $e->getMessage()]);
            }
        });
    }
}
