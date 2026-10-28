<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Models\CalendarDay;
use App\Services\HospitableWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Puts a Sobi or admin booking into Hospitable as a manual reservation, so
 * the dates close on every channel and it shows in the client's inbox and
 * reports. While writes are off it only logs what it would send.
 */
class CreateHospitableReservation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $bookingId) {}

    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(HospitableWriter $writer): void
    {
        $booking = Booking::find($this->bookingId);

        if (! $booking || $booking->hospitable_reservation_id || ! in_array($booking->status, Booking::HOLDING_STATUSES, true)) {
            return;
        }

        $result = $writer->createReservation($booking->property_id, $this->payload($booking));

        if (! $result['sent']) {
            $booking->update(['hospitable_sync_status' => 'not_sent', 'hospitable_sync_error' => $result['error']]);

            return;
        }

        if (! $result['ok']) {
            $booking->update(['hospitable_sync_status' => 'failed', 'hospitable_sync_error' => $result['error']]);

            // 422 means Hospitable refused the dates, usually because another
            // channel booked them first. Retrying won't help; an admin decides.
            if ($result['status'] !== 422) {
                $this->release($this->backoff()[$this->attempts() - 1] ?? 300);
            }

            return;
        }

        $booking->update([
            'hospitable_reservation_id' => $result['data']['data']['id'] ?? null,
            'hospitable_sync_status' => 'synced',
            'hospitable_sync_error' => null,
        ]);

        RefreshHospitableCalendar::afterChange($booking->property_id, $booking->check_in->toDateString(), $booking->check_out->toDateString());
    }

    private function payload(Booking $booking): array
    {
        $nameParts = explode(' ', trim((string) $booking->guest_name), 2);

        // Amounts are in cents, the unit Hospitable's calendar uses. The
        // manual reservation endpoint's unit is still to be confirmed with a
        // test property before writes are switched on.
        $accommodation = $booking->subtotal;
        if ($accommodation === 0) {
            $accommodation = (int) CalendarDay::where('property_id', $booking->property_id)
                ->where('date', '>=', $booking->check_in->toDateString())
                ->where('date', '<', $booking->check_out->toDateString())
                ->sum('price');
        }

        return [
            'check_in' => $booking->check_in->toDateString(),
            'check_out' => $booking->check_out->toDateString(),
            'guests' => [
                'adults' => $booking->adults,
                'children' => $booking->children,
                'infants' => $booking->infants,
                'pets' => $booking->pets,
            ],
            'guest' => [
                'first_name' => $nameParts[0] ?: 'Guest',
                'last_name' => $nameParts[1] ?? '-',
                'email' => $booking->guest_email,
                'phone' => $booking->guest_phone,
            ],
            // Our reference comes back on the reservation webhook, which is how
            // the echoed reservation is matched to this booking.
            'reservation_code' => $booking->reference,
            'notes' => trim("Sobi booking {$booking->reference}. ".($booking->trip_reason ?? '')),
            'language' => $booking->guest_locale ?: 'en',
            'financials' => [
                'accommodation' => $accommodation,
                'currency' => $booking->currency ?: 'USD',
            ],
        ];
    }
}
