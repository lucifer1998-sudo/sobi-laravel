<?php

namespace App\Services;

use App\Jobs\CreateHospitableReservation;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 *  3. confirm(): ask Stripe whether the invoice is paid. If it is, the
 *     booking is reserved (or waits for review) and goes to Hospitable.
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

        // A guest trying again after a declined card would otherwise collide
        // with their own unpaid attempt, which still holds the dates.
        $earlierAttempts = Booking::where('user_id', $user->id)
            ->where('property_id', $property->id)
            ->where('status', Booking::STATUS_AWAITING_PAYMENT)
            ->get();
        foreach ($earlierAttempts as $attempt) {
            $this->release($attempt);
        }

        $booking = DB::transaction(function () use ($user, $property, $checkIn, $checkOut, $guests, $data) {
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
                'stripe_promotion_code_id' => $quote['discount']['promotion_code_id'] ?? null,
                'stripe_coupon_id' => $quote['discount']['coupon_id'] ?? null,
                'save_card' => (bool) ($data['save_card'] ?? false),
                'terms_accepted_at' => now(),
            ]);

            foreach ($quote['payments'] as $index => $planned) {
                $booking->payments()->create([
                    'sequence' => $index + 1,
                    'kind' => $index === 0 ? 'first' : ($quote['stay_type'] === 'monthly' ? 'rent' : 'installment'),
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

        try {
            $invoice = $this->stripe->invoiceFor($booking->load('user', 'property'), $first, true);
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

        if ($invoice['status'] !== 'paid') {
            if ($invoice['failure']) {
                $first->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $invoice['failure']]);
            }

            return $booking;
        }

        DB::transaction(function () use ($booking, $first, $invoice) {
            $first->update([
                'status' => Payment::STATUS_PAID,
                'paid_at' => now(),
                'stripe_payment_intent_id' => $invoice['payment_intent'],
                'failure_message' => null,
            ]);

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

        CreateHospitableReservation::dispatch($booking->id);
        $this->verification->sendRequest($booking->fresh());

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
