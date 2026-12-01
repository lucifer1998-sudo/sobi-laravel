<?php

namespace App\Console\Commands;

use App\Services\BookingLifecycle;
use Illuminate\Console\Command;

class SendRentReminders extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:rent-reminders';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Remind long-stay guests a week and three days before a month\'s rent is charged';

    public function handle(BookingLifecycle $lifecycle): int
    {
        $this->info('Sent '.$lifecycle->sendRentReminders().' reminders.');

        return self::SUCCESS;
    }
}
