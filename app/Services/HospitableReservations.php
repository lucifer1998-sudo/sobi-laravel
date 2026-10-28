<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Property;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Keeps Sobi's bookings table in step with reservations made on any channel
 * Hospitable manages (Airbnb, Vrbo, Direct, manual). Used by the webhook and
 * by the hourly backfill. Read only towards Hospitable.
 */
class HospitableReservations
{
    public function __construct(private HospitableCalendar $calendar) {}

    /**
     * Saves one reservation as Hospitable sent it (the same shape as
     * GET /reservations with include=properties,guest). Returns null when the
     * property isn't in Sobi.
     */
    public function upsert(array $reservation): ?Booking
    {
        $propertyId = $reservation['properties'][0]['id'] ?? $reservation['property_id'] ?? null;
        $property = $propertyId ? Property::find($propertyId) : null;

        if (! $property) {
            Log::info('Hospitable reservation for a property Sobi does not have', [
                'reservation_id' => $reservation['id'] ?? null,
                'property_id' => $propertyId,
            ]);

            return null;
        }

        $booking = Booking::where('hospitable_reservation_id', $reservation['id'])->first();

        // A reservation Sobi created itself comes back with our reference as its code.
        if (! $booking && ! empty($reservation['code'])) {
            $booking = Booking::where('reference', $reservation['code'])->first();
        }

        $guest = $reservation['guest'] ?? [];
        $guestName = trim(($guest['first_name'] ?? '').' '.($guest['last_name'] ?? ''));

        $attributes = [
            'property_id' => $property->id,
            'hospitable_reservation_id' => $reservation['id'],
            'platform' => $reservation['platform'] ?? null,
            'platform_code' => $reservation['code'] ?? $reservation['platform_id'] ?? null,
            // Hospitable sends local midnight with an offset; the date part is the stay date.
            'check_in' => substr($reservation['arrival_date'], 0, 10),
            'check_out' => substr($reservation['departure_date'], 0, 10),
            'adults' => max(1, (int) ($reservation['guests']['adult_count'] ?? 1)),
            'children' => (int) ($reservation['guests']['child_count'] ?? 0),
            'infants' => (int) ($reservation['guests']['infant_count'] ?? 0),
            'pets' => (int) ($reservation['guests']['pet_count'] ?? 0),
        ];

        if ($guestName !== '') {
            $attributes['guest_name'] = $guestName;
        }
        if (! empty($guest['email'])) {
            $attributes['guest_email'] = $guest['email'];
        }
        if (! empty($guest['phone_numbers'][0])) {
            $attributes['guest_phone'] = $guest['phone_numbers'][0];
        }

        $status = $this->statusFor($reservation, $booking);

        if ($booking) {
            // Sobi and admin bookings run their own status flow (verification,
            // acceptance). Hospitable only gets the last word on cancellations.
            if ($booking->source === Booking::SOURCE_HOSPITABLE || $status === Booking::STATUS_CANCELLED) {
                $attributes['status'] = $status;
            }
            $booking->update($attributes);
        } else {
            $booking = Booking::create(array_merge($attributes, [
                'source' => Booking::SOURCE_HOSPITABLE,
                'status' => $status,
                'currency' => $property->currency ?: 'USD',
            ]));
        }

        $this->refreshCalendar($property, $booking);

        return $booking;
    }

    /**
     * Hospitable's status categories, mapped to Sobi's. Requests and
     * Airbnb's verification checkpoint still hold the dates on every channel,
     * so they hold them on Sobi too.
     */
    private function statusFor(array $reservation, ?Booking $booking): string
    {
        $category = $reservation['reservation_status']['current']['category']
            ?? $reservation['reservation_status']['category']
            ?? null;

        if ($category === 'accepted') {
            return Booking::STATUS_BOOKED;
        }
        if ($category === 'request' || $category === 'checkpoint') {
            return Booking::STATUS_PENDING_REVIEW;
        }
        if ($category === 'cancelled' || $category === 'not accepted') {
            return Booking::STATUS_CANCELLED;
        }

        Log::warning('Unrecognised Hospitable reservation status', [
            'reservation_id' => $reservation['id'] ?? null,
            'status' => $reservation['reservation_status'] ?? null,
        ]);

        return $booking?->status ?? Booking::STATUS_PENDING_REVIEW;
    }

    /**
     * Hospitable has no calendar webhook, so a reservation change is the
     * moment to re-read those nights rather than wait for the 30-minute pull.
     */
    private function refreshCalendar(Property $property, Booking $booking): void
    {
        $from = Carbon::parse($booking->check_in)->max(today());
        $to = Carbon::parse($booking->check_out)->addDay();

        if ($to->gt($from)) {
            $this->calendar->sync($property, $from, $to);
        }
    }
}
