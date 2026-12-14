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
    protected $description = 'Ask guests for a review after check-out, with two reminders';

    public function handle(Reviews $reviews): int
    {
        $this->info('Sent '.$reviews->sendRequests().' review emails.');

        return self::SUCCESS;
    }
}
