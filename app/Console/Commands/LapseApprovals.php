<?php

namespace App\Console\Commands;

use App\Services\CandidatePayment;
use Illuminate\Console\Command;

class LapseApprovals extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:lapse-approvals';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Lapse long-stay approvals that were not paid within the approval window';

    public function handle(CandidatePayment $candidates): int
    {
        $this->info('Lapsed '.$candidates->lapseApprovals().' approvals.');

        return self::SUCCESS;
    }
}
