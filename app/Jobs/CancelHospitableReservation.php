<?php

namespace App\Jobs;

use App\Models\Booking;
use App\Services\HospitableWriter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Cancels the manual reservation Sobi created in Hospitable, which frees the
 * dates on every channel. Reservations from Airbnb, Vrbo and the rest can't be
 * cancelled from here; they are handled in Hospitable.
 */
class CancelHospitableReservation implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $bookingId, public string $initiatedBy = 'host') {}

    public function handle(HospitableWriter $writer): void
    {
        $booking = Booking::find($this->bookingId);

        if (! $booking || ! $booking->hospitable_reservation_id || $booking->source === Booking::SOURCE_HOSPITABLE) {
            return;
        }

        $result = $writer->cancelReservation($booking->property_id, $booking->hospitable_reservation_id, $this->initiatedBy);

        if (! $result['sent']) {
            $booking->update(['hospitable_sync_status' => 'not_sent', 'hospitable_sync_error' => 'Cancellation not sent to Hospitable.']);

            return;
        }

        if (! $result['ok']) {
            $booking->update(['hospitable_sync_status' => 'failed', 'hospitable_sync_error' => $result['error']]);
            $this->release(120);

            return;
        }

        $booking->update(['hospitable_sync_status' => 'synced', 'hospitable_sync_error' => null]);

        RefreshHospitableCalendar::afterChange($booking->property_id, $booking->check_in->toDateString(), $booking->check_out->toDateString());
    }
}
