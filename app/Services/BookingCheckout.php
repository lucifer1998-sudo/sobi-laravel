<?php

namespace App\Services;

use App\Jobs\CreateHospitableReservation;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * A guest booking on the Sobi website, from "Confirm and pay" to a reserved
 * booking:
 *
 *  1. start(): re-read Hospitable's calendar for those nights, price the stay
 *     again on the server, hold the dates for 30 minutes as
 *     "awaiting_payment", and raise a Stripe invoice for the first payment.
 *  2. The browser confirms that invoice's payment with Stripe (3D Secure if
 *     the bank asks).
 *  3. confirm(): ask Stripe whether the invoice is paid. If it is, a short
 *     stay is reserved (or waits for review) and goes to Hospitable; a long
 *     stay (30+ nights, only its application fee charged) becomes an
 *     application, see App\Services\CandidatePayment.
 *     The Stripe webhook calls confirm() too, in case the browser never comes back.
 */
class BookingCheckout
{
    public const HOLD_MINUTES = 30;

    public function __construct(
        private Quote $quote,
        private HospitableCalendar $calendar,
        private StripeBilling $stripe,
        private BookingVerification $verification,
    ) {}

    /**
     * @return array{booking: Booking, client_secret: ?string}
     */
    public function start(User $user, Property $property, array $data): array
    {
        $checkIn = Carbon::parse($data['check_in']);
        $checkOut = Carbon::parse($data['check_out']);

        // Prices or availability may have changed in Hospitable since the
        // guest looked; read those nights again before taking any money.
        $this->calendar->sync($property, $checkIn->copy()->max(today()), $checkOut->copy()->addDay());

        $guests = [
            'adults' => (int) $data['adults'],
            'children' => (int) ($data['children'] ?? 0),
            'infants' => (int) ($data['infants'] ?? 0),
            'pets' => (int) ($data['pets'] ?? 0),
        ];

        if (! $this->stripe->ownsCard($user, $data['payment_method_id'])) {
            throw ValidationException::withMessages(['payment_method_id' => ['That card could not be used. Please add it again.']]);
        }
        $methodType = $this->stripe->paymentMethodType($data['payment_method_id']);

        // A guest trying again after a declined card would otherwise collide
        // with their own unpaid attempt, which still holds the dates.
        $earlierAttempts = Booking::where('user_id', $user->id)
            ->where('property_id', $property->id)
            ->where('status', Booking::STATUS_AWAITING_PAYMENT)
            ->get();
        foreach ($earlierAttempts as $attempt) {
            $this->release($attempt);
        }

        $booking = DB::transaction(function () use ($user, $property, $checkIn, $checkOut, $guests, $data, $methodType) {
            // One checkout per listing at a time, so two guests can't both be
            // told the same nights are free. The parent or child listings are
            // locked too, since a stay on one closes the others. Always in id
            // order, so two checkouts can't wait on each other.
            $lockedIds = array_merge([$property->id], $property->linkedPropertyIds());
            Property::whereIn('id', $lockedIds)->orderBy('id')->lockForUpdate()->get(['id']);

            $quote = $this->quote->for($property, $checkIn, $checkOut, $guests, $data['discount_code'] ?? null);

            if (! $quote['available']) {
                throw ValidationException::withMessages(['check_in' => ['Those dates are no longer available.']])
                    ->status(409);
            }

            if (! empty($data['discount_code']) && $quote['discount_error']) {
                throw ValidationException::withMessages(['discount_code' => [$quote['discount_error']]]);
            }

            // A bank account (ACH) only where the listing takes it, and never
            // for a long stay's application fee, which is card only.
            if ($methodType === 'us_bank_account' && (! $quote['payment_options']['ach'] || $quote['stay_type'] === 'monthly')) {
                throw ValidationException::withMessages(['payment_method_id' => ['Please pay with a card.']]);
            }

            $booking = Booking::create([
                'property_id' => $property->id,
                'user_id' => $user->id,
                'source' => Booking::SOURCE_SOBI,
                'platform' => 'sobi',
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'adults' => $guests['adults'],
                'children' => $guests['children'],
                'infants' => $guests['infants'],
                'pets' => $guests['pets'],
                'guest_name' => $user->name,
                'guest_email' => $user->email,
                'guest_phone' => $user->phone,
                'guest_locale' => $data['locale'] ?? 'en',
                'trip_reason' => $data['trip_reason'],
                'status' => Booking::STATUS_AWAITING_PAYMENT,
                'acceptance' => $quote['acceptance'],
                'stay_type' => $quote['stay_type'],
                'expires_at' => now()->addMinutes(self::HOLD_MINUTES),
                'currency' => $quote['currency'],
                'subtotal' => $quote['lines'][0]['amount'],
                'fees_total' => $quote['subtotal'] - $quote['lines'][0]['amount'],
                'discount_total' => $quote['discount']['amount'] ?? 0,
                'tax_total' => $quote['tax_total'],
                'total' => $quote['total'],
                'price_breakdown' => $quote,
                'stripe_payment_method_id' => $data['payment_method_id'],
                'payment_method_type' => $methodType,
                'stripe_promotion_code_id' => $quote['discount']['promotion_code_id'] ?? null,
                'stripe_coupon_id' => $quote['discount']['coupon_id'] ?? null,
                'save_card' => (bool) ($data['save_card'] ?? false),
                'terms_accepted_at' => now(),
            ]);

            foreach ($quote['payments'] as $index => $planned) {
                $booking->payments()->create([
                    'sequence' => $index + 1,
                    'kind' => $planned['kind'],
                    'status' => $index === 0 ? Payment::STATUS_PENDING : Payment::STATUS_SCHEDULED,
                    'due_date' => $planned['due_date'],
                    'amount' => $planned['amount'],
                    'discount' => $planned['discount'],
                    'items' => $planned['items'],
                ]);
            }

            return $booking;
        });

        $first = $booking->payments()->where('sequence', 1)->first();

        // A long stay whose listing charges no application fee has nothing to
        // pay yet: the card is saved for the move-in payment and that's it.
        if ($first->amount === 0) {
            $this->firstPaid($booking, $first, null);

            return ['booking' => $booking->fresh(), 'client_secret' => null];
        }

        try {
            // The application fee is never discounted; Stripe applies a code
            // to the move-in payment instead.
            $invoice = $this->stripe->invoiceFor($booking->load('user', 'property'), $first, $first->kind !== 'application');
        } catch (\Throwable $e) {
            Log::error('Could not create the Stripe invoice for a booking', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
            $booking->update(['status' => Booking::STATUS_EXPIRED, 'expires_at' => now()]);
            $first->update(['status' => Payment::STATUS_FAILED, 'failure_message' => 'The payment could not be set up.']);

            throw ValidationException::withMessages(['payment' => ['We could not set up the payment. Nothing was charged. Please try again.']])
                ->status(502);
        }

        $first->update(['stripe_invoice_id' => $invoice['invoice_id']]);

        // A fully discounted first payment is settled as soon as it's finalized.
        if ($invoice['status'] === 'paid') {
            $this->confirm($booking->fresh());
        }

        // A bank debit is started here rather than in the browser. It takes a
        // few business days to clear, but the booking is confirmed now; the
        // webhook marks the payment paid, or failed (App\Services\PaymentNotices).
        if ($methodType === 'us_bank_account' && $invoice['status'] !== 'paid') {
            try {
                $status = $this->stripe->payInvoice($invoice['invoice_id'], $data['payment_method_id']);
            } catch (\Throwable $e) {
                Log::warning('A bank payment could not be started', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
                $this->release($booking->fresh());

                throw ValidationException::withMessages(['payment' => ['Your bank account could not be charged. Nothing was taken. Please try another way to pay.']])->status(402);
            }

            $this->firstPaid($booking->fresh(), $first->fresh(), null, $status === 'paid' ? Payment::STATUS_PAID : Payment::STATUS_PROCESSING);

            return ['booking' => $booking->fresh(), 'client_secret' => null];
        }

        return ['booking' => $booking->fresh(), 'client_secret' => $invoice['client_secret']];
    }

    /**
     * Brings the booking in line with its first invoice on Stripe. Safe to
     * call any number of times (browser return and webhook both call it).
     */
    public function confirm(Booking $booking): Booking
    {
        $first = $booking->payments()->where('sequence', 1)->first();

        if (! $first || ! $first->stripe_invoice_id || $first->status === Payment::STATUS_PAID) {
            return $booking;
        }

        $invoice = $this->stripe->invoiceStatus($first->stripe_invoice_id);

        // A bank debit that has now cleared: the booking already went ahead.
        if ($first->status === Payment::STATUS_PROCESSING) {
            if ($invoice['status'] === 'paid') {
                $first->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'stripe_payment_intent_id' => $invoice['payment_intent']]);
            }

            return $booking;
        }

        if ($invoice['status'] !== 'paid') {
            if ($invoice['failure']) {
                $first->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $invoice['failure']]);
            }

            return $booking;
        }

        return $this->firstPaid($booking, $first, $invoice['payment_intent']);
    }

    /**
     * The first payment is in. A short stay is reserved (or waits for review)
     * and goes to Hospitable. A long stay becomes an application: nothing is
     * held, and the dates stay open until an approved candidate pays the
     * move-in payment (App\Services\CandidatePayment).
     */
    private function firstPaid(Booking $booking, Payment $first, ?string $paymentIntent, string $paymentStatus = Payment::STATUS_PAID): Booking
    {
        $isApplication = $first->kind === 'application';

        DB::transaction(function () use ($booking, $first, $paymentIntent, $isApplication, $paymentStatus) {
            $first->update([
                'status' => $paymentStatus,
                'paid_at' => $paymentStatus === Payment::STATUS_PAID ? now() : null,
                'stripe_payment_intent_id' => $paymentIntent,
                'failure_message' => null,
            ]);

            if ($isApplication) {
                $booking->update(['status' => Booking::STATUS_APPLIED, 'expires_at' => null]);

                return;
            }

            // Short stays the host accepts automatically are reserved straight
            // away; everything else waits for review. Either way the guest has
            // the verification window to send their ID (Stage 7).
            $status = $booking->acceptance === 'auto' ? Booking::STATUS_RESERVED : Booking::STATUS_PENDING_REVIEW;

            $booking->update([
                'status' => $status,
                'accepted_at' => $status === Booking::STATUS_RESERVED ? now() : null,
                'expires_at' => now()->addHours((int) Setting::get('verification_hours')),
                'hospitable_sync_status' => 'pending',
            ]);
        });

        if ($isApplication) {
            $this->verification->sendApplicationReceived($booking->fresh());
            $this->notifyStaff($booking, StaffBookingAlert::NEW_APPLICANT, $first);
        } else {
            CreateHospitableReservation::dispatch($booking->id);
            $this->verification->sendRequest($booking->fresh());
        }

        // A card the guest didn't ask to keep is removed once nothing more
        // will be charged to it. A card another of their bookings used was
        // saved earlier, so it stays even if this checkout didn't say so.
        $laterPayments = $booking->payments()->where('status', Payment::STATUS_SCHEDULED)->exists();
        $usedElsewhere = Booking::where('user_id', $booking->user_id)
            ->whereKeyNot($booking->id)
            ->where('stripe_payment_method_id', $booking->stripe_payment_method_id)
            ->exists();
        if (! $booking->save_card && ! $laterPayments && ! $usedElsewhere) {
            try {
                $this->stripe->removeCard($booking->stripe_payment_method_id);
            } catch (\Throwable $e) {
                Log::warning('Could not remove an unsaved card', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
            }
        }

        return $booking->fresh();
    }

    private function notifyStaff(Booking $booking, string $kind, Payment $payment): void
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

    /**
     * Frees the dates of checkouts that were never paid. Runs every few
     * minutes from the scheduler.
     */
    public function expireAbandoned(): int
    {
        $abandoned = Booking::where('status', Booking::STATUS_AWAITING_PAYMENT)
            ->where('expires_at', '<=', now())
            ->get();

        foreach ($abandoned as $booking) {
            $this->release($booking);
        }

        return $abandoned->count();
    }

    /**
     * Gives up on an unpaid checkout: voids its invoice so it can't be paid
     * later, and frees the dates. Checks with Stripe first, in case the
     * payment went through at the last second.
     */
    private function release(Booking $booking): void
    {
        $booking = $this->confirm($booking);
        if ($booking->status !== Booking::STATUS_AWAITING_PAYMENT) {
            return;
        }

        $first = $booking->payments()->where('sequence', 1)->first();
        if ($first?->stripe_invoice_id) {
            try {
                $this->stripe->voidInvoice($first->stripe_invoice_id);
            } catch (\Throwable $e) {
                Log::warning('Could not void an unpaid invoice', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
            }
        }

        $booking->payments()->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_SCHEDULED])->update(['status' => Payment::STATUS_CANCELLED]);
        $booking->update(['status' => Booking::STATUS_EXPIRED, 'expires_at' => now()]);
    }
}
