<?php

namespace App\Console\Commands;

use App\Services\BookingCheckout;
use Illuminate\Console\Command;

class ExpireAbandonedCheckouts extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:expire-abandoned';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Free the dates of checkouts that were never paid (held for 30 minutes)';

    public function handle(BookingCheckout $checkout): int
    {
        $count = $checkout->expireAbandoned();
        $this->info("Expired {$count} unpaid checkouts.");

        return self::SUCCESS;
    }
}
