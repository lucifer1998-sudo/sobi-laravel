<?php

namespace App\Console\Commands;

use App\Services\Reviews;
use Illuminate\Console\Command;

class SendReviewRequests extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:review-requests';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Ask guests for a review 24 hours after check-out';

    public function handle(Reviews $reviews): int
    {
        $this->info('Asked '.$reviews->sendRequests().' guests for a review.');

        return self::SUCCESS;
    }
}
