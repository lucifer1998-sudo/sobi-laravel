<?php

namespace App\Console\Commands;

use App\Models\Property;
use App\Services\HospitableCalendar;
use Illuminate\Console\Command;

class SyncCalendarFromHospitable extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hospitable:sync-calendar
                            {--property= : Sync one property by its id}
                            {--days=365 : How many days ahead to pull}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Copy prices, minimum stays and availability from Hospitable (read only)';

    /**
     * Hospitable has no calendar webhook, so this runs on a schedule to pick up
     * price, minimum stay and block changes made there.
     */
    public function handle(HospitableCalendar $calendar): int
    {
        $propertyId = $this->option('property');

        if ($propertyId) {
            $properties = Property::whereKey($propertyId)->get();
        } else {
            // Only what guests can book on Sobi. Hidden listings are synced
            // when they are published, or by passing --property.
            $properties = Property::where('listed', true)->get();
        }

        if ($properties->isEmpty()) {
            $this->warn('No properties to sync.');

            return self::SUCCESS;
        }

        $from = now()->startOfDay();
        $to = now()->startOfDay()->addDays((int) $this->option('days'));
        $failures = 0;

        foreach ($properties as $property) {
            $saved = $calendar->sync($property, $from, $to);

            if ($saved === null) {
                $failures++;
                $this->error("{$property->name}: Hospitable did not answer.");

                continue;
            }

            $this->line("{$property->name}: {$saved} days.");
        }

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }
}
