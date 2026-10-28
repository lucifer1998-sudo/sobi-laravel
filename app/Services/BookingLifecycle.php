<?php

namespace App\Services;

use App\Jobs\CancelHospitableReservation;
use App\Mail\Bookings\BookingLapsed;
use App\Mail\Bookings\ScheduledPaymentFailed;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Setting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What happens to Sobi bookings over time, run from the scheduler:
 *
 *  - expireUnverified(): a guest who hasn't been verified when the window
 *    closes loses the booking. The dates go back on the market and staff are
 *    told to refund what was paid, less the non-refundable percentage and
 *    Stripe's processing fees, in the Stripe dashboard. Sobi never refunds
 *    by itself.
 *  - chargeDuePayments(): later installments and monthly rent are charged on
 *    their due date with the card saved at checkout.
 */
class BookingLifecycle
{
    public function __construct(private StripeBilling $stripe) {}

    public function expireUnverified(): int
    {
        $lapsed = Booking::where('source', Booking::SOURCE_SOBI)
            ->whereIn('status', [Booking::STATUS_RESERVED, Booking::STATUS_PENDING_REVIEW])
            ->whereNull('verified_at')
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($lapsed as $booking) {
            $booking->update([
                'status' => Booking::STATUS_EXPIRED,
                'cancelled_at' => now(),
                'refund_due' => $this->refundDue($booking, (int) Setting::get('non_refundable_percent')),
            ]);
            $booking->payments()->where('status', Payment::STATUS_SCHEDULED)->update(['status' => Payment::STATUS_CANCELLED]);

            CancelHospitableReservation::dispatch($booking->id);

            $this->tellGuest($booking, new BookingLapsed($booking->loadMissing('property')));
            $this->tellStaff($booking, StaffBookingAlert::REFUND_DUE);
        }

        return $lapsed->count();
    }

    /**
     * What to refund on a booking that ends early: what was paid, less the
     * percentage kept, less what Stripe kept for processing each payment.
     * Taxes are part of what was paid, so the same share of them comes back.
     */
    public function refundDue(Booking $booking, int $keepPercent): int
    {
        $paid = $booking->amountPaid();
        $keep = (int) round($paid * $keepPercent / 100);

        return max(0, $paid - $keep - $this->stripeFees($booking));
    }

    /**
     * Stripe's processing fees on the booking's paid payments, read from
     * Stripe the first time and kept on the payment after that.
     */
    private function stripeFees(Booking $booking): int
    {
        $fees = 0;

        foreach ($booking->payments()->where('status', Payment::STATUS_PAID)->get() as $payment) {
            if ($payment->stripe_fee === null) {
                try {
                    $intentId = $payment->stripe_payment_intent_id
                        ?? ($payment->stripe_invoice_id ? $this->stripe->invoiceStatus($payment->stripe_invoice_id)['payment_intent'] : null);
                    if ($intentId) {
                        $payment->update(['stripe_payment_intent_id' => $intentId, 'stripe_fee' => $this->stripe->processingFee($intentId)]);
                    }
                } catch (\Throwable $e) {
                    // Staff still see the refund; it just doesn't have this fee taken off.
                    Log::warning('Could not read the Stripe fee for a payment', ['booking' => $booking->reference, 'payment' => $payment->id, 'error' => $e->getMessage()]);
                }
            }
            $fees += (int) $payment->stripe_fee;
        }

        return $fees;
    }

    /**
     * @return array{charged: int, failed: int}
     */
    public function chargeDuePayments(): array
    {
        $due = Payment::with('booking.property', 'booking.user')
            ->where('status', Payment::STATUS_SCHEDULED)
            ->where('due_date', '<=', today()->toDateString())
            ->whereHas('booking', fn ($bookings) => $bookings->whereIn('status', Booking::HOLDING_STATUSES))
            ->orderBy('due_date')
            ->get();

        $charged = 0;
        $failed = 0;

        foreach ($due as $payment) {
            $booking = $payment->booking;
            // A percentage code applies to every payment; a fixed amount only
            // came off the first one (see App\Services\Quote).
            $percentDiscount = ! empty($booking->price_breakdown['discount']['percent_off'] ?? null);

            try {
                if (! $payment->stripe_invoice_id) {
                    $invoice = $this->stripe->invoiceFor($booking, $payment, $percentDiscount);
                    $payment->update(['stripe_invoice_id' => $invoice['invoice_id'], 'status' => Payment::STATUS_PENDING]);
                }

                $status = $this->stripe->payInvoice($payment->stripe_invoice_id, $booking->stripe_payment_method_id);

                if ($status !== 'paid') {
                    throw new \RuntimeException("Stripe left the invoice {$status}.");
                }

                $invoice = $this->stripe->invoiceStatus($payment->stripe_invoice_id);
                $payment->update([
                    'status' => Payment::STATUS_PAID,
                    'paid_at' => now(),
                    'stripe_payment_intent_id' => $invoice['payment_intent'],
                    'failure_message' => null,
                ]);
                $charged++;
            } catch (\Throwable $e) {
                $payment->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $e->getMessage()]);
                $failed++;

                Log::warning('A scheduled booking payment failed', ['booking' => $booking->reference, 'payment' => $payment->id, 'error' => $e->getMessage()]);
                $this->tellGuest($booking, new ScheduledPaymentFailed($booking, $payment));
                $this->tellStaff($booking, StaffBookingAlert::PAYMENT_FAILED, $payment);
            }
        }

        return ['charged' => $charged, 'failed' => $failed];
    }

    private function tellGuest(Booking $booking, $mail): void
    {
        if (! $booking->guest_email) {
            return;
        }

        try {
            Mail::to($booking->guest_email)->locale($booking->guest_locale ?: 'en')->queue($mail);
        } catch (\Throwable $e) {
            Log::error('Could not email the guest', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }

    private function tellStaff(Booking $booking, string $kind, ?Payment $payment = null): void
    {
        $adminEmail = config('mail.admin_address');
        if (! $adminEmail) {
            return;
        }

        try {
            Mail::to($adminEmail)->queue(new StaffBookingAlert($booking->loadMissing('property'), $kind, $payment));
        } catch (\Throwable $e) {
            Log::error('Could not email staff about a booking', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }
}
