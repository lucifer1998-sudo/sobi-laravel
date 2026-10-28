<?php

namespace App\Console\Commands;

use App\Jobs\ProcessHospitableEvent;
use App\Models\WebhookEvent;
use Illuminate\Console\Command;

class ReplayHospitableEvent extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hospitable:replay-event {id : The webhook_events row id}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Process a stored Hospitable webhook again, for example after a bug fix';

    public function handle(): int
    {
        $event = WebhookEvent::find($this->argument('id'));

        if (! $event) {
            $this->error('No webhook event with that id.');

            return self::FAILURE;
        }

        $event->update(['processed_at' => null, 'error' => null]);
        ProcessHospitableEvent::dispatchSync($event->id);

        $event->refresh();
        $this->info("{$event->action} ({$event->event_id}): ".($event->error ?: 'processed'));

        return $event->error ? self::FAILURE : self::SUCCESS;
    }
}
