<?php

namespace App\Services;

use App\Http\Traits\HospitableTrait;
use App\Models\CalendarDay;
use App\Models\Property;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Copies a property's calendar from Hospitable into calendar_days. Read only:
 * this never writes anything back to Hospitable.
 */
class HospitableCalendar
{
    use HospitableTrait;

    /**
     * Returns how many days were saved, or null when Hospitable did not answer.
     */
    public function sync(Property $property, Carbon $from, Carbon $to): ?int
    {
        $response = $this->getPropertyCalendar($property->id, $from->toDateString(), $to->toDateString());

        if ($response === null) {
            return null;
        }

        $days = $response['data']['days'] ?? [];
        $syncedAt = now();
        $rows = [];

        foreach ($days as $day) {
            $rows[] = [
                'property_id' => $property->id,
                'date' => $day['date'],
                'available' => (bool) ($day['status']['available'] ?? false),
                'status_reason' => $day['status']['reason'] ?? null,
                'status_source' => $day['status']['source_type'] ?? null,
                'price' => $day['price']['amount'] ?? null,
                'currency' => $day['price']['currency'] ?? null,
                'min_stay' => max(1, (int) ($day['min_stay'] ?? 1)),
                'closed_for_checkin' => (bool) ($day['closed_for_checkin'] ?? false),
                'closed_for_checkout' => (bool) ($day['closed_for_checkout'] ?? false),
                'note' => $day['note'] ?? null,
                'synced_at' => $syncedAt,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            CalendarDay::upsert($chunk, ['property_id', 'date'], [
                'available', 'status_reason', 'status_source', 'price', 'currency', 'min_stay',
                'closed_for_checkin', 'closed_for_checkout', 'note', 'synced_at',
            ]);
        }

        if (count($rows) === 0) {
            Log::warning('Hospitable returned an empty calendar', ['property_id' => $property->id]);
        }

        return count($rows);
    }
}
