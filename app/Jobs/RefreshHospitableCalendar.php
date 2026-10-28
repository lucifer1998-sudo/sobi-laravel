<?php

namespace App\Jobs;

use App\Models\Property;
use App\Services\HospitableCalendar;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Reads a run of nights back from Hospitable after Sobi changed them there
 * (a reservation created or cancelled, a block added or removed). Hospitable
 * applies those changes a little later, so this is queued a minute after the
 * change; otherwise Sobi keeps the old nights until the next 30-minute sync.
 */
class RefreshHospitableCalendar implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    /**
     * How long Hospitable is given to apply a change before it is read back.
     */
    public const DELAY_SECONDS = 60;

    public function __construct(public string $propertyId, public string $startDate, public string $endDate) {}

    public static function afterChange(string $propertyId, string $startDate, string $endDate): void
    {
        static::dispatch($propertyId, $startDate, $endDate)->delay(now()->addSeconds(self::DELAY_SECONDS));
    }

    public function handle(HospitableCalendar $calendar): void
    {
        $property = Property::find($this->propertyId);
        $from = Carbon::parse($this->startDate)->max(today());
        // One extra day so the checkout day's rules come back too.
        $to = Carbon::parse($this->endDate)->addDay();

        if ($property && $to->gt($from)) {
            $calendar->sync($property, $from, $to);
        }
    }
}
