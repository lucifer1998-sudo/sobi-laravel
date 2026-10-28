<?php

namespace App\Console\Commands;

use App\Http\Traits\HospitableTrait;
use App\Models\Property;
use App\Services\HospitableReservations;
use Illuminate\Console\Command;

class SyncReservationsFromHospitable extends Command
{
    use HospitableTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hospitable:sync-reservations
                            {--days-back=30 : Include stays that checked out this many days ago}
                            {--days-ahead=365 : How far ahead to look}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill reservations from Hospitable in case a webhook was missed (read only)';

    public function handle(HospitableReservations $reservations): int
    {
        $propertyIds = Property::where('hospitable_status', 'active')->pluck('id')->all();

        if (count($propertyIds) === 0) {
            $this->warn('No properties to sync.');

            return self::SUCCESS;
        }

        $page = 1;
        $saved = 0;

        do {
            // Without explicit dates Hospitable only returns check-ins in the
            // next two weeks. Filtering on checkout catches stays in progress.
            $response = $this->executeApiCall('GET', 'reservations', [], [
                'properties' => $propertyIds,
                'start_date' => now()->subDays((int) $this->option('days-back'))->toDateString(),
                'end_date' => now()->addDays((int) $this->option('days-ahead'))->toDateString(),
                'date_query' => 'checkout',
                'include' => 'properties,guest',
                'per_page' => 100,
                'page' => $page,
            ]);

            if ($response === null) {
                $this->error("Hospitable did not answer (page {$page}).");

                return self::FAILURE;
            }

            foreach ($response['data'] ?? [] as $reservation) {
                if ($reservations->upsert($reservation)) {
                    $saved++;
                }
            }

            $lastPage = $response['meta']['last_page'] ?? $page;
            $page++;
        } while ($page <= $lastPage);

        $this->info("Saved {$saved} reservations.");

        return self::SUCCESS;
    }
}
