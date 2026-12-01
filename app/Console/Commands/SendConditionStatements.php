<?php

namespace App\Console\Commands;

use App\Services\ConditionStatements;
use Illuminate\Console\Command;

class SendConditionStatements extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'bookings:condition-statements';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Email long-stay guests their condition statement the day before check-in';

    public function handle(ConditionStatements $statements): int
    {
        $this->info('Sent '.$statements->sendDue().' condition statements.');

        return self::SUCCESS;
    }
}
