<?php

namespace App\Services;

use App\Models\BlockedDate;
use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Property;
use App\Models\PropertyBookingSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Decides whether a stay can be booked on Sobi.
 *
 * Hospitable's calendar is the main source (the client manages prices,
 * minimum stays and blocks there), but Sobi checks everything itself:
 * Hospitable's manual reservation endpoint ignores minimum stay and blocked
 * dates for our kind of token. On top of the calendar come Sobi's own
 * bookings that Hospitable may not know about yet, and admin blocks.
 *
 * Nights run from check-in up to, not including, check-out.
 */
class Availability
{
    /**
     * Returns ['available' => bool, 'reason' => ?string, 'min_stay' => ?int].
     * The reason is a short code the frontend turns into a sentence.
     */
    public function check(Property $property, Carbon $checkIn, Carbon $checkOut, ?int $ignoreBookingId = null): array
    {
        $checkIn = $checkIn->copy()->startOfDay();
        $checkOut = $checkOut->copy()->startOfDay();
        $nights = (int) $checkIn->diffInDays($checkOut, false);

        if ($nights < 1) {
            return $this->result('invalid_dates');
        }

        if ($checkIn->lt(today())) {
            return $this->result('in_the_past');
        }

        // One extra day so the check-out day's "closed for checkout" flag is loaded too.
        $days = $this->calendarDays($property, $checkIn, $checkOut->copy()->addDay());

        $arrivalDay = $days->get($checkIn->toDateString());

        if (! $arrivalDay) {
            return $this->result('no_calendar');
        }

        if ($nights < $arrivalDay->min_stay) {
            return $this->result('min_stay', $arrivalDay->min_stay);
        }

        if ($arrivalDay->closed_for_checkin) {
            return $this->result('closed_for_checkin');
        }

        $departureDay = $days->get($checkOut->toDateString());

        if ($departureDay && $departureDay->closed_for_checkout) {
            return $this->result('closed_for_checkout');
        }

        for ($night = $checkIn->copy(); $night->lt($checkOut); $night->addDay()) {
            $day = $days->get($night->toDateString());

            // A night with no price from Hospitable is never sold.
            if (! $day) {
                return $this->result('no_calendar');
            }

            if (! $day->available) {
                return $this->result('unavailable');
            }
        }

        $range = [$checkIn->toDateString(), $checkOut->toDateString()];

        // A stay on the parent or child listing takes these nights too, even
        // before Hospitable has heard about it.
        $stayListings = array_merge([$property->id], $property->linkedPropertyIds());

        // A candidate paying holds its own dates; that hold must not count against it.
        $holding = Booking::whereIn('property_id', $stayListings)->holdingNightsBetween(...$range);
        if ($ignoreBookingId) {
            $holding->whereKeyNot($ignoreBookingId);
        }
        if ($holding->exists()) {
            return $this->result('unavailable');
        }

        if (BlockedDate::where('property_id', $property->id)->coveringNightsBetween(...$range)->exists()) {
            return $this->result('unavailable');
        }

        return ['available' => true, 'reason' => null, 'min_stay' => null];
    }

    /**
     * Day-by-day view for the date pickers. A day is "available" when its night
     * can be sold. Minimum stay and the check-in/check-out closures are passed
     * through so the picker can explain why a range is refused.
     *
     * @return array<int, array<string, mixed>>
     */
    public function days(Property $property, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        $days = $this->calendarDays($property, $from, $to);
        $takenNights = $this->nightsTakenOnSobi($property, $from, $to);
        $settings = PropertyBookingSettings::for($property);

        $result = [];

        for ($date = $from->copy(); $date->lt($to); $date->addDay()) {
            $key = $date->toDateString();
            $day = $days->get($key);

            $available = $day
                && $day->available
                && $date->gte(today())
                && ! isset($takenNights[$key]);

            $result[] = [
                'date' => $key,
                'available' => $available,
                // Guests see the price with the listing's markup.
                'price' => $day?->price === null ? null : $settings->guestPrice((int) $day->price),
                'min_stay' => $day?->min_stay,
                'closed_for_checkin' => (bool) $day?->closed_for_checkin,
                'closed_for_checkout' => (bool) $day?->closed_for_checkout,
            ];
        }

        return $result;
    }

    /**
     * @return Collection<string, CalendarDay>
     */
    private function calendarDays(Property $property, Carbon $from, Carbon $to): Collection
    {
        return CalendarDay::where('property_id', $property->id)
            ->where('date', '>=', $from->toDateString())
            ->where('date', '<', $to->toDateString())
            ->get()
            ->keyBy(fn (CalendarDay $day) => $day->date->toDateString());
    }

    /**
     * Nights held by Sobi bookings (here or on a linked listing) or admin
     * blocks, keyed by date.
     *
     * @return array<string, true>
     */
    private function nightsTakenOnSobi(Property $property, Carbon $from, Carbon $to): array
    {
        $range = [$from->toDateString(), $to->toDateString()];
        $taken = [];

        $stayListings = array_merge([$property->id], $property->linkedPropertyIds());
        $bookings = Booking::whereIn('property_id', $stayListings)->holdingNightsBetween(...$range)->get(['check_in', 'check_out']);
        foreach ($bookings as $booking) {
            $this->markNights($taken, $booking->check_in, $booking->check_out);
        }

        $blocks = BlockedDate::where('property_id', $property->id)->coveringNightsBetween(...$range)->get(['start_date', 'end_date']);
        foreach ($blocks as $block) {
            $this->markNights($taken, $block->start_date, $block->end_date);
        }

        return $taken;
    }

    private function markNights(array &$taken, Carbon $start, Carbon $end): void
    {
        for ($night = $start->copy(); $night->lt($end); $night->addDay()) {
            $taken[$night->toDateString()] = true;
        }
    }

    private function result(string $reason, ?int $minStay = null): array
    {
        return ['available' => false, 'reason' => $reason, 'min_stay' => $minStay];
    }
}
