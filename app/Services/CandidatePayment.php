<?php

namespace App\Services;

use App\Jobs\CreateHospitableReservation;
use App\Mail\Bookings\ApplicationApproved;
use App\Mail\Bookings\BookingConfirmed;
use App\Mail\Bookings\StaffBookingAlert;
use App\Mail\Bookings\ZelleInstructions;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Setting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * Long stays (30+ nights) are applications first. At checkout only the
 * application fee is charged (App\Services\BookingCheckout) and the booking
 * is "applied"; the dates stay open, on Sobi and in Hospitable, so several
 * candidates can apply for the same nights.
 *
 *  1. approve(): staff approve a candidate. Sobi tries the move-in payment
 *     with the card saved at checkout straight away; if that doesn't go
 *     through, the guest is emailed a link to pay it themselves.
 *  2. startPayment() / confirmPayment(): the guest pays from that page. The
 *     dates are held for a few minutes while they do, so two approved
 *     candidates can't pay for the same nights.
 *  3. booked(): the first approved candidate to pay gets the stay. It goes
 *     to Hospitable, and every other candidate for those dates is closed.
 *  4. lapseApprovals(): an approval not paid within the approval window
 *     (Settings, Rules) lapses. Staff can approve again.
 */
class CandidatePayment
{
    public const HOLD_MINUTES = 30;

    public function __construct(
        private StripeBilling $stripe,
        private HospitableCalendar $calendar,
        private Availability $availability,
    ) {}

    /**
     * @return bool whether the move-in payment was charged and the stay booked
     */
    public function approve(Booking $booking): bool
    {
        if (! in_array($booking->status, [Booking::STATUS_APPLIED, Booking::STATUS_APPROVAL_LAPSED], true)) {
            abort(422, 'Only applications waiting for a decision can be approved.');
        }

        if (! $this->datesStillFree($booking)) {
            $this->closeAsTaken($booking);
            abort(422, 'Those dates are no longer available, so this application can\'t be approved.');
        }

        $booking->update([
            'status' => Booking::STATUS_APPROVED,
            'accepted_at' => now(),
            'approval_expires_at' => now()->addHours((int) Setting::get('approval_hours')),
        ]);

        if ($booking->stripe_payment_method_id && $this->chargeSavedCard($booking)) {
            return true;
        }

        $this->tellGuest($booking, new ApplicationApproved($booking->loadMissing('property'), $this->moveInPayment($booking)));

        return false;
    }

    /**
     * Emails the payment link again, e.g. when the guest lost it.
     */
    public function resendPaymentLink(Booking $booking): void
    {
        if ($booking->status !== Booking::STATUS_APPROVED) {
            abort(422, 'Only approved applications have a payment link.');
        }

        $this->tellGuest($booking, new ApplicationApproved($booking->loadMissing('property'), $this->moveInPayment($booking)));
    }

    /**
     * The guest starts paying from the payment page: holds the dates and
     * raises the move-in invoice for the browser to confirm.
     *
     * @return array{client_secret: ?string, booking: Booking}
     */
    public function startPayment(Booking $booking, string $paymentMethodId): array
    {
        $this->ensurePayable($booking);

        if (! $this->stripe->ownsCard($booking->user, $paymentMethodId)) {
            throw ValidationException::withMessages(['payment_method_id' => ['That card could not be used. Please add it again.']]);
        }
        $methodType = $this->stripe->paymentMethodType($paymentMethodId);
        if ($methodType === 'us_bank_account' && ! $this->options($booking)['ach']) {
            throw ValidationException::withMessages(['payment_method_id' => ['Please pay with a card.']]);
        }

        $this->calendar->sync($booking->property, $booking->check_in->copy()->max(today()), $booking->check_out->copy()->addDay());

        $payment = DB::transaction(function () use ($booking, $paymentMethodId, $methodType) {
            $this->lockListings($booking->property);

            if (! $this->datesStillFree($booking)) {
                $this->closeAsTaken($booking);
                throw ValidationException::withMessages(['booking' => ['Those dates are no longer available.']])->status(409);
            }

            $booking->update([
                'payment_hold_until' => now()->addMinutes(self::HOLD_MINUTES),
                'stripe_payment_method_id' => $paymentMethodId,
                'payment_method_type' => $methodType,
            ]);

            return $this->moveInPayment($booking);
        });

        // An invoice from an earlier try (the automatic charge on approval,
        // or another card) is replaced, so only one can ever be paid.
        $this->voidOpenInvoice($payment);

        try {
            $invoice = $this->stripe->invoiceFor($booking->load('user', 'property'), $payment, $payment->discount > 0);
        } catch (\Throwable $e) {
            Log::error('Could not create the move-in invoice', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
            $booking->update(['payment_hold_until' => null]);

            throw ValidationException::withMessages(['payment' => ['We could not set up the payment. Nothing was charged. Please try again.']])->status(502);
        }

        $payment->update(['stripe_invoice_id' => $invoice['invoice_id'], 'status' => Payment::STATUS_PENDING, 'failure_message' => null]);

        if ($invoice['status'] === 'paid') {
            $this->booked($booking->fresh(), $payment->fresh(), $invoice['payment_intent'] ?? null);
        } elseif ($methodType === 'us_bank_account') {
            // A bank debit is started here and takes a few business days to
            // clear. The stay is booked now, as with a card.
            try {
                $status = $this->stripe->payInvoice($invoice['invoice_id'], $paymentMethodId);
            } catch (\Throwable $e) {
                $booking->update(['payment_hold_until' => null]);
                $payment->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $e->getMessage()]);

                throw ValidationException::withMessages(['payment' => ['Your bank account could not be charged. Nothing was taken. Please try another way to pay.']])->status(402);
            }
            $this->booked($booking->fresh(), $payment->fresh(), null, $status === 'paid' ? Payment::STATUS_PAID : Payment::STATUS_PROCESSING);

            return ['client_secret' => null, 'booking' => $booking->fresh()];
        }

        return ['client_secret' => $invoice['client_secret'], 'booking' => $booking->fresh()];
    }

    /**
     * The guest will pay the move-in payment by Zelle (stays of 60 nights or
     * more, where the listing takes it). Nothing can be checked
     * automatically: the booking waits until staff see the money and mark it
     * paid (markPaid), and the approval doesn't lapse meanwhile.
     */
    public function chooseZelle(Booking $booking): Booking
    {
        $this->ensurePayable($booking);

        if (! $this->options($booking)['zelle']) {
            throw ValidationException::withMessages(['booking' => ['Zelle isn\'t available for this stay.']]);
        }

        $payment = $this->moveInPayment($booking);
        // Already chosen: the instructions went out the first time.
        if ($payment->status === Payment::STATUS_AWAITING_ZELLE) {
            return $booking->fresh();
        }

        $this->voidOpenInvoice($payment);
        $payment->update(['status' => Payment::STATUS_AWAITING_ZELLE, 'zelle_chosen_at' => now(), 'zelle_sent_at' => null, 'failure_message' => null]);
        $booking->update(['payment_method_type' => 'zelle', 'payment_hold_until' => null]);

        $this->tellGuest($booking, new ZelleInstructions($booking->loadMissing('property'), $payment->fresh()));
        $this->tellStaff($booking, StaffBookingAlert::ZELLE_PENDING, $payment->fresh());

        return $booking->fresh();
    }

    /**
     * The guest says they've sent the Zelle payment. It only changes what
     * they and staff see: staff still check the bank and mark it paid. From
     * here the guest can't pay another way, so they can't pay twice.
     */
    public function zelleSent(Booking $booking): Booking
    {
        $this->ensurePayable($booking);

        $payment = $this->moveInPayment($booking);
        if ($payment->status !== Payment::STATUS_AWAITING_ZELLE) {
            throw ValidationException::withMessages(['booking' => ['Choose Zelle first.']]);
        }

        $payment->update(['zelle_sent_at' => now()]);
        $this->tellStaff($booking, StaffBookingAlert::ZELLE_SENT, $payment->fresh());

        return $booking->fresh();
    }

    /**
     * Staff saw a Zelle payment arrive. For the move-in payment this books
     * the stay, if the dates are still free (otherwise staff refund it).
     */
    public function markPaid(Booking $booking, Payment $payment): void
    {
        if ($payment->kind === 'move_in' && $booking->isCandidate()) {
            $this->booked($booking, $payment, null);

            return;
        }

        $payment->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'failure_message' => null]);
    }

    /**
     * What the stay can be paid with, from its quote.
     *
     * @return array{card: bool, ach: bool, zelle: bool}
     */
    public function options(Booking $booking): array
    {
        return $booking->price_breakdown['payment_options'] ?? ['card' => true, 'ach' => false, 'zelle' => false];
    }

    /**
     * Brings the booking in line with its move-in invoice on Stripe. Safe to
     * call any number of times (browser return and webhook both call it).
     */
    public function confirmPayment(Booking $booking): Booking
    {
        $payment = $this->moveInPayment($booking);

        if (! $payment || ! $payment->stripe_invoice_id || $payment->status === Payment::STATUS_PAID) {
            return $booking;
        }

        $invoice = $this->stripe->invoiceStatus($payment->stripe_invoice_id);

        // A bank debit that has now cleared: the stay was already booked.
        if ($payment->status === Payment::STATUS_PROCESSING) {
            if ($invoice['status'] === 'paid') {
                $payment->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'stripe_payment_intent_id' => $invoice['payment_intent']]);
            }

            return $booking->fresh();
        }

        if ($invoice['status'] === 'paid') {
            $this->booked($booking, $payment, $invoice['payment_intent']);
        } elseif ($invoice['failure']) {
            $payment->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $invoice['failure']]);
        }

        return $booking->fresh();
    }

    /**
     * Approvals not paid in time lapse. Runs from the scheduler.
     */
    public function lapseApprovals(): int
    {
        $overdue = Booking::where('status', Booking::STATUS_APPROVED)
            ->where('approval_expires_at', '<=', now())
            // Paying by Zelle: staff decide once they've checked the bank.
            ->where(fn ($method) => $method->whereNull('payment_method_type')->orWhere('payment_method_type', '!=', 'zelle'))
            ->where(fn ($hold) => $hold->whereNull('payment_hold_until')->orWhere('payment_hold_until', '<=', now()))
            ->get();

        $lapsed = 0;
        foreach ($overdue as $booking) {
            // In case the payment went through and the webhook hasn't arrived.
            if ($this->confirmPayment($booking)->status !== Booking::STATUS_APPROVED) {
                continue;
            }

            $this->voidOpenInvoice($this->moveInPayment($booking));
            $booking->update(['status' => Booking::STATUS_APPROVAL_LAPSED, 'payment_hold_until' => null]);
            $lapsed++;
        }

        return $lapsed;
    }

    /**
     * Why a candidate can't pay right now, or null when they can.
     */
    public function payBlocker(Booking $booking): ?string
    {
        return match (true) {
            $booking->status === Booking::STATUS_BOOKED => 'already_booked',
            $booking->status === Booking::STATUS_DATES_TAKEN => 'dates_taken',
            $booking->status === Booking::STATUS_APPROVED && $this->zelleState($booking) === 'sent' => 'zelle_sent',
            $booking->status === Booking::STATUS_APPROVAL_LAPSED,
            $booking->status === Booking::STATUS_APPROVED && $booking->approval_expires_at?->isPast() && $this->zelleState($booking) === null => 'approval_lapsed',
            $booking->status !== Booking::STATUS_APPROVED => 'not_approved',
            default => null,
        };
    }

    /**
     * Where a move-in payment by Zelle stands: 'waiting' for the guest to
     * send it, 'sent' when they say they have, or null when they haven't
     * chosen Zelle (or switched to paying another way). A Zelle approval
     * doesn't lapse, as staff decide once they've checked the bank.
     */
    public function zelleState(Booking $booking): ?string
    {
        $payment = $this->moveInPayment($booking);

        if ($payment?->status !== Payment::STATUS_AWAITING_ZELLE) {
            return null;
        }

        return $payment->zelle_sent_at ? 'sent' : 'waiting';
    }

    public function moveInPayment(Booking $booking): ?Payment
    {
        return $booking->payments()->where('kind', 'move_in')->first();
    }

    /**
     * Tries the move-in payment off-session with the card saved at checkout.
     */
    private function chargeSavedCard(Booking $booking): bool
    {
        $payment = $this->moveInPayment($booking);

        try {
            if (! $payment->stripe_invoice_id) {
                $invoice = $this->stripe->invoiceFor($booking->load('user', 'property'), $payment, $payment->discount > 0);
                $payment->update(['stripe_invoice_id' => $invoice['invoice_id'], 'status' => Payment::STATUS_PENDING]);
            }

            $status = $this->stripe->payInvoice($payment->stripe_invoice_id, $booking->stripe_payment_method_id);
            if ($status !== 'paid') {
                throw new \RuntimeException("Stripe left the invoice {$status}.");
            }

            $invoice = $this->stripe->invoiceStatus($payment->stripe_invoice_id);
            $this->booked($booking, $payment->fresh(), $invoice['payment_intent']);

            return true;
        } catch (\Throwable $e) {
            // The guest pays from the link instead, which replaces this invoice.
            Log::info('The move-in payment could not be charged automatically', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
            $payment->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * The move-in payment is paid: the stay is booked, unless (in the moment
     * between checking and paying) someone else booked the dates, in which
     * case staff are told to refund it.
     */
    private function booked(Booking $booking, Payment $payment, ?string $paymentIntent, string $paymentStatus = Payment::STATUS_PAID): void
    {
        $result = DB::transaction(function () use ($booking, $payment, $paymentIntent, $paymentStatus) {
            $this->lockListings($booking->property);
            $booking->refresh();

            if (in_array($payment->fresh()->status, [Payment::STATUS_PAID, Payment::STATUS_PROCESSING], true)) {
                return 'already';
            }

            $payment->update([
                'status' => $paymentStatus,
                'paid_at' => $paymentStatus === Payment::STATUS_PAID ? now() : null,
                'stripe_payment_intent_id' => $paymentIntent,
                'failure_message' => null,
            ]);

            if (! $this->datesStillFree($booking)) {
                $booking->update(['status' => Booking::STATUS_DATES_TAKEN, 'payment_hold_until' => null, 'refund_due' => $payment->amount]);

                return 'taken';
            }

            $booking->update([
                'status' => Booking::STATUS_BOOKED,
                'payment_hold_until' => null,
                'approval_expires_at' => null,
                'hospitable_sync_status' => 'pending',
            ]);

            $this->closeOtherCandidates($booking);

            return 'booked';
        });

        if ($result === 'booked') {
            CreateHospitableReservation::dispatch($booking->id);
            $this->tellGuest($booking, new BookingConfirmed($booking->loadMissing('property'), $payment->fresh()));
            $this->tellStaff($booking, StaffBookingAlert::MOVE_IN_PAID, $payment);
        } elseif ($result === 'taken') {
            $this->tellStaff($booking->fresh(), StaffBookingAlert::DATES_TAKEN, $payment);
        }
    }

    /**
     * Once one candidate has the stay, the others for overlapping dates (on
     * this listing or a linked one) can't go further. They aren't emailed.
     */
    private function closeOtherCandidates(Booking $booking): void
    {
        $others = Booking::whereIn('property_id', $this->stayListings($booking->property))
            ->whereKeyNot($booking->id)
            ->whereIn('status', Booking::CANDIDATE_STATUSES)
            ->where('check_in', '<', $booking->check_out->toDateString())
            ->where('check_out', '>', $booking->check_in->toDateString())
            ->get();

        foreach ($others as $other) {
            $this->closeAsTaken($other);
        }
    }

    private function closeAsTaken(Booking $booking): void
    {
        $this->voidOpenInvoice($this->moveInPayment($booking));
        $booking->update(['status' => Booking::STATUS_DATES_TAKEN, 'payment_hold_until' => null]);
    }

    private function ensurePayable(Booking $booking): void
    {
        $blocker = $this->payBlocker($booking);

        if ($blocker !== null) {
            throw ValidationException::withMessages(['booking' => [__("messages.move_in.{$blocker}")]])->status(409);
        }
    }

    private function datesStillFree(Booking $booking): bool
    {
        $verdict = $this->availability->check($booking->property, $booking->check_in, $booking->check_out, $booking->id);

        // Minimum stay and check-in rules were met when the guest applied; only
        // nights taken since then matter now.
        return $verdict['available'] || ! in_array($verdict['reason'], ['unavailable', 'no_calendar'], true);
    }

    private function voidOpenInvoice(?Payment $payment): void
    {
        if (! $payment?->stripe_invoice_id || $payment->status === Payment::STATUS_PAID) {
            return;
        }

        try {
            $this->stripe->voidInvoice($payment->stripe_invoice_id);
        } catch (\Throwable $e) {
            Log::warning('Could not void a move-in invoice', ['payment' => $payment->id, 'error' => $e->getMessage()]);
        }

        $payment->update(['stripe_invoice_id' => null, 'status' => Payment::STATUS_SCHEDULED]);
    }

    /**
     * One payment per listing at a time, the parent and child listings too,
     * in id order, as at checkout.
     */
    private function lockListings(Property $property): void
    {
        Property::whereIn('id', $this->stayListings($property))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function stayListings(Property $property): array
    {
        return array_merge([$property->id], $property->linkedPropertyIds());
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

    private function tellStaff(Booking $booking, string $kind, Payment $payment): void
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
