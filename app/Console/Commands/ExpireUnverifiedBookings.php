<?php

namespace App\Console\Commands;

use App\Services\BookingLifecycle;
use Illuminate\Console\Command;

class ExpireUnverifiedBookings extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:expire-unverified';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Cancel Sobi bookings whose ID was not verified in time and flag the refund';

    public function handle(BookingLifecycle $lifecycle): int
    {
        $this->info('Expired '.$lifecycle->expireUnverified().' unverified bookings.');

        return self::SUCCESS;
    }
}
