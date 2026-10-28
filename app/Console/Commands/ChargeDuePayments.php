<?php

namespace App\Console\Commands;

use App\Services\BookingLifecycle;
use Illuminate\Console\Command;

class ChargeDuePayments extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:charge-due';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Charge installments and monthly rent that are due, with the card saved at checkout';

    public function handle(BookingLifecycle $lifecycle): int
    {
        $result = $lifecycle->chargeDuePayments();
        $this->info("Charged {$result['charged']}, failed {$result['failed']}.");

        return self::SUCCESS;
    }
}
