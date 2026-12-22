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
            'notes' => $this->notes($booking),
            'language' => $booking->guest_locale ?: 'en',
            'financials' => $this->financials($booking),
        ];
    }

    /**
     * What the guest pays, line by line, in cents. The refundable deposit is
     * left out so it doesn't count as revenue in Hospitable; the note has it.
     */
    private function financials(Booking $booking): array
    {
        $accommodation = $booking->subtotal;
        if ($accommodation === 0) {
            $accommodation = (int) CalendarDay::where('property_id', $booking->property_id)
                ->where('date', '>=', $booking->check_in->toDateString())
                ->where('date', '<', $booking->check_out->toDateString())
                ->sum('price');
        }

        $financials = [
            'accommodation' => $accommodation,
            'currency' => $booking->currency ?: 'USD',
        ];

        $otherFees = [];
        foreach ($booking->price_breakdown['lines'] ?? [] as $line) {
            switch ($line['key']) {
                case 'accommodation':
                case 'security_deposit':
                    break;
                case 'cleaning_fee':
                case 'pet_fee':
                    $financials[$line['key']] = $line['amount'];
                    break;
                case 'other_fee':
                    $otherFees[] = ['label' => $line['name']['en'] ?? 'Other fee', 'amount' => $line['amount']];
                    break;
                default:
                    // e.g. "extra_guest_fee" becomes "Extra guest fee".
                    $otherFees[] = ['label' => ucfirst(str_replace('_', ' ', $line['key'])), 'amount' => $line['amount']];
            }
        }
        if ($otherFees !== []) {
            $financials['other_fees'] = $otherFees;
        }

        if ($booking->tax_total > 0) {
            $financials['pass_through_taxes'] = $booking->tax_total;
        }

        // Hospitable takes discounts as positive amounts.
        if ($booking->discount_total > 0) {
            $code = $booking->price_breakdown['discount']['code'] ?? null;
            $financials['discounts'] = [[
                'label' => $code ? "Discount code {$code}" : 'Discount',
                'amount' => $booking->discount_total,
            ]];
        }

        return $financials;
    }

    private function notes(Booking $booking): string
    {
        $notes = "Sobi booking {$booking->reference}.";

        foreach ($booking->price_breakdown['lines'] ?? [] as $line) {
            if ($line['key'] === 'security_deposit') {
                $amount = number_format($line['amount'] / 100, 2);
                $notes .= " Refundable security deposit of {$amount} {$booking->currency}, not included in the price here.";
            }
        }

        return trim($notes.' '.($booking->trip_reason ?? ''));
    }
}
