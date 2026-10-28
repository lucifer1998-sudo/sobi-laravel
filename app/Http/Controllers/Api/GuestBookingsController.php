<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Property;
use App\Services\BookingApplication;
use App\Services\BookingCheckout;
use App\Services\BookingVerification;
use App\Services\StripeBilling;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Booking on the website as a signed-in guest: saved cards, checkout and
 * "My bookings". A guest only ever sees their own bookings and cards.
 */
class GuestBookingsController extends Controller
{
    public function cards(StripeBilling $stripe): JsonResponse
    {
        try {
            $user = Auth::user();
            // A card that later payments are due on can't be removed, so the
            // profile says so instead of offering the button.
            $cardsInUse = Booking::where('user_id', $user->id)
                ->whereHas('payments', fn ($payments) => $payments->where('status', 'scheduled'))
                ->pluck('stripe_payment_method_id')
                ->filter()
                ->all();

            $cards = array_map(
                fn (array $card) => $card + ['in_use' => in_array($card['id'], $cardsInUse, true)],
                $stripe->cards($user)
            );

            return response()->json($cards);
        } catch (\Throwable $e) {
            report($e);

            return response()->json([]);
        }
    }

    /**
     * Saves a new card the browser created with Stripe's card form. When the
     * bank asks for 3D Secure, the browser finishes it with the secret returned.
     */
    public function saveCard(Request $request, StripeBilling $stripe): JsonResponse
    {
        $validated = $request->validate(['payment_method_id' => 'required|string|max:64']);

        try {
            $result = $stripe->saveCard(Auth::user(), $validated['payment_method_id']);
        } catch (\Stripe\Exception\CardException $e) {
            throw ValidationException::withMessages(['payment_method_id' => [$e->getMessage()]]);
        }

        if (! in_array($result['status'], ['succeeded', 'requires_action', 'processing'], true)) {
            throw ValidationException::withMessages(['payment_method_id' => ['That card could not be saved. Please try another card.']]);
        }

        return response()->json([
            'requires_action' => $result['status'] === 'requires_action',
            'client_secret' => $result['client_secret'],
        ]);
    }

    public function removeCard(string $paymentMethodId, StripeBilling $stripe): JsonResponse
    {
        $user = Auth::user();

        if (! $stripe->ownsCard($user, $paymentMethodId)) {
            abort(404);
        }

        // A card still needed for a booking's later payments stays.
        $inUse = Booking::where('user_id', $user->id)
            ->where('stripe_payment_method_id', $paymentMethodId)
            ->whereHas('payments', fn ($payments) => $payments->where('status', 'scheduled'))
            ->exists();

        if ($inUse) {
            abort(422, 'This card is needed for upcoming payments on a booking.');
        }

        $stripe->removeCard($paymentMethodId);

        return response()->json(['removed' => true]);
    }

    /**
     * "Confirm and pay": holds the dates and returns the Stripe client secret
     * for the browser to confirm the first payment.
     */
    public function store(Request $request, BookingCheckout $checkout): JsonResponse
    {
        $validated = $request->validate([
            'property_id' => 'required|string|exists:properties,id',
            'check_in' => 'required|date_format:Y-m-d|after_or_equal:today',
            'check_out' => 'required|date_format:Y-m-d|after:check_in',
            'adults' => 'required|integer|min:1|max:50',
            'children' => 'nullable|integer|min:0|max:50',
            'infants' => 'nullable|integer|min:0|max:20',
            'pets' => 'nullable|integer|min:0|max:10',
            'trip_reason' => 'required|string|min:4|max:2000',
            'pledge' => 'accepted',
            'terms_accepted' => 'accepted',
            'discount_code' => 'nullable|string|max:64',
            'payment_method_id' => 'required|string|max:64',
            'save_card' => 'nullable|boolean',
            'locale' => 'nullable|in:en,es,fr',
        ]);

        $property = Property::findOrFail($validated['property_id']);

        if (! $property->listed) {
            throw ValidationException::withMessages(['property_id' => ['This place is not taking bookings.']]);
        }

        $result = $checkout->start(Auth::user(), $property, $validated);

        return response()->json([
            'booking' => $this->format($result['booking']),
            'client_secret' => $result['client_secret'],
        ], 201);
    }

    /**
     * Called by the browser once Stripe has confirmed the payment.
     */
    public function confirm(string $reference, BookingCheckout $checkout): JsonResponse
    {
        $booking = $this->ownBooking($reference);

        return response()->json($this->format($checkout->confirm($booking)));
    }

    public function index(): JsonResponse
    {
        $bookings = Booking::with('property:id,name,address_city,address_state')
            ->where('user_id', Auth::id())
            ->where('status', '!=', Booking::STATUS_AWAITING_PAYMENT)
            ->orderByDesc('check_in')
            ->get();

        return response()->json($bookings->map(fn (Booking $booking) => $this->format($booking)));
    }

    public function show(string $reference): JsonResponse
    {
        return response()->json($this->format($this->ownBooking($reference)));
    }

    /**
     * A fresh signed link to the ID upload page, for the "Verify my ID"
     * button in My bookings, in case the email went missing.
     */
    public function verificationLink(string $reference, BookingVerification $verification): JsonResponse
    {
        $booking = $this->ownBooking($reference);

        if ($booking->verified_at || ! in_array($booking->status, Booking::HOLDING_STATUSES, true)) {
            abort(422, 'This booking does not need verifying.');
        }

        return response()->json(['url' => $verification->uploadUrl($booking)]);
    }

    /**
     * The rental application link for a long stay, for the confirmation page
     * and My bookings.
     */
    public function applicationLink(string $reference, BookingApplication $application): JsonResponse
    {
        $booking = $this->ownBooking($reference);

        if (! $booking->needsRentalApplication() || ! in_array($booking->status, Booking::HOLDING_STATUSES, true)) {
            abort(422, __('messages.application_link_closed'));
        }

        return response()->json(['url' => $application->applyUrl($booking)]);
    }

    private function ownBooking(string $reference): Booking
    {
        return Booking::with(['property:id,name,address_city,address_state', 'payments'])
            ->where('reference', $reference)
            ->where('user_id', Auth::id())
            ->firstOrFail();
    }

    private function format(Booking $booking): array
    {
        $booking->loadMissing(['property:id,name,address_city,address_state', 'payments']);

        return [
            'reference' => $booking->reference,
            'status' => $booking->status,
            'property' => [
                'id' => $booking->property->id,
                'name' => $booking->property->name,
                'city' => $booking->property->address_city,
                'state' => $booking->property->address_state,
            ],
            'check_in' => $booking->check_in->toDateString(),
            'check_out' => $booking->check_out->toDateString(),
            'adults' => $booking->adults,
            'children' => $booking->children,
            'infants' => $booking->infants,
            'pets' => $booking->pets,
            'trip_reason' => $booking->trip_reason,
            'stay_type' => $booking->stay_type,
            'currency' => $booking->currency,
            'total' => $booking->total,
            'quote' => $booking->price_breakdown,
            'expires_at' => $booking->expires_at,
            'needs_verification' => $booking->verified_at === null && in_array($booking->status, Booking::HOLDING_STATUSES, true),
            'verification_submitted' => $booking->verification_submitted_at !== null,
            'needs_application' => $booking->needsRentalApplication() && in_array($booking->status, Booking::HOLDING_STATUSES, true),
            'application_sent' => $booking->rentalApplications()->exists(),
            'payments' => $booking->payments->map(fn ($payment) => [
                'sequence' => $payment->sequence,
                'status' => $payment->status,
                'due_date' => $payment->due_date?->toDateString(),
                'amount' => $payment->amount,
                'paid_at' => $payment->paid_at,
            ]),
        ];
    }
}
