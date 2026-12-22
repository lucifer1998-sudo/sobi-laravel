<?php

namespace App\Services;

use App\Jobs\CancelHospitableReservation;
use App\Mail\Bookings\BookingLapsed;
use App\Mail\Bookings\RentReminder;
use App\Mail\Bookings\ScheduledPaymentFailed;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Setting;
use App\Support\QueueNow;
use App\Support\StaffEmails;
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
 *    their due date with the card saved at checkout; monthly rent that fails
 *    is tried again on day 3 and day 5 (the due date being day 1), with
 *    emails to the guest and staff.
 *    After that staff decide.
 *  - sendRentReminders(): a week and three days before a month's rent.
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

            QueueNow::dispatch(new CancelHospitableReservation($booking->id));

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
    public function stripeFees(Booking $booking): int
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
     * Charges what is due today, and retries monthly rent that failed: on day
     * 3 and day 5, counting the due date as day 1 (Payment::RENT_RETRY_DAYS).
     *
     * @return array{charged: int, failed: int}
     */
    public function chargeDuePayments(): array
    {
        // Zelle bookings are never charged; staff mark them paid (see zelleOverdue).
        $holding = fn ($bookings) => $bookings->whereIn('status', Booking::HOLDING_STATUSES)
            ->where(fn ($method) => $method->whereNull('payment_method_type')->orWhere('payment_method_type', '!=', 'zelle'));

        $due = Payment::with('booking.property', 'booking.user')
            ->where('status', Payment::STATUS_SCHEDULED)
            ->where('due_date', '<=', today()->toDateString())
            ->whereHas('booking', $holding)
            ->orderBy('due_date')
            ->get();

        $retries = Payment::with('booking.property', 'booking.user')
            ->where('status', Payment::STATUS_FAILED)
            ->where('kind', Payment::KIND_RENT)
            ->where('attempts', '<=', count(Payment::RENT_RETRY_DAYS))
            ->whereHas('booking', $holding)
            ->orderBy('due_date')
            ->get()
            ->filter(fn (Payment $payment) => $this->retryIsDue($payment));

        $charged = 0;
        $failed = 0;

        foreach ($due->concat($retries) as $payment) {
            if ($this->charge($payment)) {
                $charged++;
            } else {
                $failed++;
            }
        }

        $this->zelleOverdue();

        return ['charged' => $charged, 'failed' => $failed];
    }

    /**
     * Whether a failed month's rent is due its next try: attempt 2 on day 3,
     * attempt 3 on day 5, counting the due date as day 1.
     */
    private function retryIsDue(Payment $payment): bool
    {
        $retryDay = Payment::RENT_RETRY_DAYS[$payment->attempts - 1] ?? null;

        return $retryDay !== null && $payment->due_date->copy()->addDays($retryDay)->lte(today());
    }

    /**
     * One attempt to charge a payment with the card or account saved at
     * checkout. Tells the guest and staff when it fails; for monthly rent
     * the email depends on which attempt it was.
     */
    private function charge(Payment $payment): bool
    {
        $booking = $payment->booking;
        // A percentage code applies to every payment; a fixed amount only
        // came off the first one (see App\Services\Quote).
        $percentDiscount = ! empty($booking->price_breakdown['discount']['percent_off'] ?? null);
        $payment->update(['attempts' => $payment->attempts + 1]);

        try {
            if (! $payment->stripe_invoice_id) {
                $invoice = $this->stripe->invoiceFor($booking, $payment, $percentDiscount);
                $payment->update(['stripe_invoice_id' => $invoice['invoice_id'], 'status' => Payment::STATUS_PENDING]);
            }

            $status = $this->stripe->payInvoice($payment->stripe_invoice_id, $booking->stripe_payment_method_id);

            // A bank debit (ACH) clears in a few business days; the webhook
            // marks it paid, or failed (paymentFailed).
            if ($status === 'processing') {
                $payment->update(['status' => Payment::STATUS_PROCESSING, 'failure_message' => null]);

                return true;
            }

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

            return true;
        } catch (\Throwable $e) {
            $payment->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $e->getMessage()]);

            Log::warning('A scheduled booking payment failed', ['booking' => $booking->reference, 'payment' => $payment->id, 'attempt' => $payment->attempts, 'error' => $e->getMessage()]);
            $this->tellAboutFailure($payment);

            return false;
        }
    }

    /**
     * Stripe said a payment failed after it had started: a bank debit (ACH)
     * returned days later. Told to the guest and staff like a declined card;
     * monthly rent is then retried on day 3 and day 5 as usual.
     */
    public function paymentFailed(Payment $payment, string $message): void
    {
        $payment->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $message]);
        $this->tellAboutFailure($payment->fresh('booking.property'));
    }

    /**
     * The guest hears about a failed payment (with a link to pay it another
     * way) and so do staff. For monthly rent the email depends on which
     * attempt it was.
     */
    private function tellAboutFailure(Payment $payment): void
    {
        $booking = $payment->booking;

        if ($payment->kind === Payment::KIND_RENT && $payment->attempts === 2) {
            $payment->update(['overdue_3_sent_at' => now()]);
            $this->tellGuest($booking, new RentReminder($booking, $payment, RentReminder::OVERDUE));
        } elseif ($payment->kind === Payment::KIND_RENT && $payment->attempts >= 3) {
            $payment->update(['overdue_5_sent_at' => now()]);
            $this->tellGuest($booking, new RentReminder($booking, $payment, RentReminder::FINAL));
        } else {
            $this->tellGuest($booking, new ScheduledPaymentFailed($booking, $payment));
        }
        $this->tellStaff($booking, StaffBookingAlert::PAYMENT_FAILED, $payment);
    }

    /**
     * Rent paid by Zelle that staff haven't marked paid: the overdue email on
     * day 3 and the final notice on day 5 (the due date being day 1), with
     * staff told each time.
     */
    private function zelleOverdue(): void
    {
        $unpaid = Payment::with('booking.property')
            ->where('status', Payment::STATUS_SCHEDULED)
            ->where('kind', Payment::KIND_RENT)
            ->where('due_date', '<=', today()->subDays(Payment::RENT_RETRY_DAYS[0])->toDateString())
            ->whereHas('booking', fn ($bookings) => $bookings->whereIn('status', Booking::HOLDING_STATUSES)->where('payment_method_type', 'zelle'))
            ->get();

        foreach ($unpaid as $payment) {
            $booking = $payment->booking;
            $finalDay = $payment->due_date->copy()->addDays(Payment::RENT_RETRY_DAYS[1]);

            if ($finalDay->lte(today()) && ! $payment->overdue_5_sent_at) {
                $payment->update(['overdue_5_sent_at' => now(), 'overdue_3_sent_at' => $payment->overdue_3_sent_at ?? now()]);
                $this->tellGuest($booking, new RentReminder($booking, $payment, RentReminder::FINAL));
                $this->tellStaff($booking, StaffBookingAlert::PAYMENT_FAILED, $payment);
            } elseif ($finalDay->gt(today()) && ! $payment->overdue_3_sent_at) {
                $payment->update(['overdue_3_sent_at' => now()]);
                $this->tellGuest($booking, new RentReminder($booking, $payment, RentReminder::OVERDUE));
                $this->tellStaff($booking, StaffBookingAlert::PAYMENT_FAILED, $payment);
            }
        }
    }

    /**
     * Reminds long-stay guests that a month's rent is coming up: a week
     * before and three days before it is charged. A rent booked less than a
     * week ahead only gets the three-day one.
     */
    public function sendRentReminders(): int
    {
        $upcoming = Payment::with('booking.property')
            ->where('status', Payment::STATUS_SCHEDULED)
            ->where('kind', Payment::KIND_RENT)
            ->where('due_date', '>', today()->toDateString())
            ->where('due_date', '<=', today()->addDays(7)->toDateString())
            ->whereHas('booking', fn ($bookings) => $bookings->whereIn('status', Booking::HOLDING_STATUSES))
            ->get();

        $sent = 0;

        foreach ($upcoming as $payment) {
            $daysLeft = (int) today()->diffInDays($payment->due_date);

            // Zelle guests send the money themselves, so their reminders say where.
            $byZelle = $payment->booking->payment_method_type === 'zelle';

            if ($daysLeft <= 3 && ! $payment->reminder_3_sent_at) {
                $payment->update(['reminder_3_sent_at' => now(), 'reminder_7_sent_at' => $payment->reminder_7_sent_at ?? now()]);
                $this->tellGuest($payment->booking, new RentReminder($payment->booking, $payment, $byZelle ? RentReminder::ZELLE_DUE : RentReminder::DAYS));
                $sent++;
            } elseif ($daysLeft > 3 && ! $payment->reminder_7_sent_at) {
                $payment->update(['reminder_7_sent_at' => now()]);
                $this->tellGuest($payment->booking, new RentReminder($payment->booking, $payment, $byZelle ? RentReminder::ZELLE_DUE : RentReminder::WEEK));
                $sent++;
            }
        }

        return $sent;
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
        $staffEmails = StaffEmails::all();
        if ($staffEmails === []) {
            return;
        }

        try {
            Mail::to($staffEmails)->queue(new StaffBookingAlert($booking->loadMissing('property'), $kind, $payment));
        } catch (\Throwable $e) {
            Log::error('Could not email staff about a booking', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }
}
