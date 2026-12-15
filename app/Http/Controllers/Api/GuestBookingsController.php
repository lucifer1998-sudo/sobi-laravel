<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Property;
use App\Services\BookingApplication;
use App\Services\BookingCheckout;
use App\Services\BookingVerification;
use App\Services\CandidatePayment;
use App\Services\ConditionStatements;
use App\Services\OutstandingPayment;
use App\Services\Quote;
use App\Services\Reviews;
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
            // A long stay is an application: nothing is charged, so no card.
            'payment_method_id' => 'nullable|string|max:64',
            'save_card' => 'nullable|boolean',
            'locale' => 'nullable|in:en,es,fr',
        ]);

        $property = Property::findOrFail($validated['property_id']);

        if (! $property->listed) {
            throw ValidationException::withMessages(['property_id' => ['This place is not taking bookings.']]);
        }

        $result = $checkout->start(Auth::user(), $property, $validated);
        $booking = $result['booking'];

        return response()->json([
            'booking' => $this->format($booking),
            'client_secret' => $result['client_secret'],
            // A long stay goes straight on to the rental application.
            'application_url' => $booking->status === Booking::STATUS_APPLIED ? app(BookingApplication::class)->applyUrl($booking) : null,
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
        $bookings = Booking::with('property:id,name,address_city,address_state', 'payments')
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

        if ($booking->verified_at || ! $booking->isOpen()) {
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

        if (! $booking->needsRentalApplication() || ! $booking->isOpen()) {
            abort(422, __('messages.application_link_closed'));
        }

        return response()->json(['url' => $application->applyUrl($booking)]);
    }

    /**
     * The approved candidate's payment page: what is due and whether it can
     * be paid now (and if not, why).
     */
    public function moveIn(string $reference, CandidatePayment $candidates): JsonResponse
    {
        $booking = $this->ownBooking($reference);

        $options = $candidates->options($booking);

        return response()->json([
            'booking' => $this->format($booking),
            'payment' => $candidates->moveInPayment($booking)?->only(['sequence', 'status', 'amount', 'discount', 'items']),
            'blocker' => $candidates->payBlocker($booking),
            'options' => $options,
            'zelle' => $options['zelle'] ? $candidates->zelleAccount($booking) : null,
        ]);
    }

    /**
     * The guest's review of their stay, or whether they can write one.
     */
    public function review(string $reference, Reviews $reviews): JsonResponse
    {
        $booking = $this->ownBooking($reference);

        return response()->json([
            'can_review' => $reviews->canReview($booking),
            'review' => $booking->review ? ReviewsController::format($booking->review) : null,
        ]);
    }

    public function storeReview(Request $request, string $reference, Reviews $reviews): JsonResponse
    {
        $validated = $request->validate(Reviews::rules());
        $review = $reviews->create($this->ownBooking($reference), Auth::user(), $validated);

        return response()->json(ReviewsController::format($review), 201);
    }

    /**
     * The approved guest will send the move-in payment by Zelle.
     */
    public function zelleMoveIn(string $reference, CandidatePayment $candidates): JsonResponse
    {
        return response()->json($this->format($candidates->chooseZelle($this->ownBooking($reference))));
    }

    /**
     * The guest says they've sent the Zelle payment.
     */
    public function zelleSent(string $reference, CandidatePayment $candidates): JsonResponse
    {
        return response()->json($this->format($candidates->zelleSent($this->ownBooking($reference))));
    }

    /**
     * Starts linking a US bank account (ACH) for the browser's bank sign-in.
     */
    public function bankSetup(StripeBilling $stripe): JsonResponse
    {
        return response()->json($stripe->bankSetup(Auth::user()));
    }

    /**
     * A declined or returned payment, or an overdue Zelle rent, that the
     * guest pays from the link in the email.
     */
    public function outstanding(string $reference, int $sequence, OutstandingPayment $outstanding, CandidatePayment $candidates): JsonResponse
    {
        $booking = $this->ownBooking($reference);
        $payment = $booking->payments->firstWhere('sequence', $sequence) ?? abort(404);

        return response()->json([
            'booking' => $this->format($booking),
            'payment' => $payment->only(['sequence', 'kind', 'status', 'due_date', 'amount', 'discount', 'items']),
            'blocker' => $outstanding->blocker($booking, $payment),
            'options' => $candidates->options($booking),
        ]);
    }

    public function payOutstanding(Request $request, string $reference, int $sequence, OutstandingPayment $outstanding): JsonResponse
    {
        $validated = $request->validate(['payment_method_id' => 'required|string|max:255']);
        $booking = $this->ownBooking($reference);
        $payment = $booking->payments->firstWhere('sequence', $sequence) ?? abort(404);

        $result = $outstanding->start($booking, $payment, $validated['payment_method_id']);

        return response()->json(['booking' => $this->format($booking->fresh()), 'client_secret' => $result['client_secret']]);
    }

    public function confirmOutstanding(string $reference, int $sequence, OutstandingPayment $outstanding): JsonResponse
    {
        $booking = $this->ownBooking($reference);
        $payment = $booking->payments->firstWhere('sequence', $sequence) ?? abort(404);
        $outstanding->confirm($payment);

        return response()->json($this->format($booking->fresh()));
    }

    /**
     * Which saved card or bank account pays the booking's upcoming payments.
     */
    public function changePaymentMethod(Request $request, string $reference, StripeBilling $stripe, CandidatePayment $candidates): JsonResponse
    {
        $validated = $request->validate(['payment_method_id' => 'required|string|max:255']);
        $booking = $this->ownBooking($reference);

        if (! $booking->isOpen()) {
            abort(422, __('messages.outstanding.not_open'));
        }
        if (! $stripe->ownsCard($booking->user, $validated['payment_method_id'])) {
            throw ValidationException::withMessages(['payment_method_id' => ['That card could not be used. Please add it again.']]);
        }
        $type = $stripe->paymentMethodType($validated['payment_method_id']);
        if ($type === 'us_bank_account' && ! $candidates->options($booking)['ach']) {
            throw ValidationException::withMessages(['payment_method_id' => ['Please pay with a card.']]);
        }

        $booking->update(['stripe_payment_method_id' => $validated['payment_method_id'], 'payment_method_type' => $type]);

        return response()->json($this->format($booking->fresh()));
    }

    public function startMoveIn(Request $request, string $reference, CandidatePayment $candidates): JsonResponse
    {
        $validated = $request->validate(['payment_method_id' => 'required|string|max:255']);

        $result = $candidates->startPayment($this->ownBooking($reference), $validated['payment_method_id']);

        return response()->json([
            'booking' => $this->format($result['booking']),
            'client_secret' => $result['client_secret'],
        ]);
    }

    public function confirmMoveIn(string $reference, CandidatePayment $candidates): JsonResponse
    {
        return response()->json($this->format($candidates->confirmPayment($this->ownBooking($reference))));
    }

    private function ownBooking(string $reference): Booking
    {
        return Booking::with(['property:id,name,address_city,address_state', 'payments'])
            ->where('reference', $reference)
            ->where('user_id', Auth::id())
            ->firstOrFail();
    }

    /**
     * A move-in payment the guest is paying by Zelle: whether they've said
     * it's sent, and the details to send it to, for My bookings and the
     * payment page.
     */
    private function zelleDetails(Booking $booking, CandidatePayment $candidates): ?array
    {
        $state = $candidates->zelleState($booking);
        if ($state === null) {
            return null;
        }

        $payment = $candidates->moveInPayment($booking);
        $account = $candidates->zelleAccount($booking) ?? [];

        return [
            'state' => $state,
            'amount' => $payment->amount,
            'sent_at' => $payment->zelle_sent_at,
            'recipient' => $account['recipient'] ?? '',
            'handle' => $account['handle'] ?? '',
            'note' => $account['note'] ?? '',
        ];
    }

    /**
     * A long stay applied for without paying anything, the way it works since
     * December 2026. Older applications paid an application fee first and
     * still upload their ID separately.
     */
    private function isNewApplication(Booking $booking): bool
    {
        return $booking->isCandidate() && ! $booking->payments->contains('kind', 'application');
    }

    private function format(Booking $booking): array
    {
        $candidates = app(CandidatePayment::class);

        $booking->loadMissing(['property:id,name,address_city,address_state', 'property.images' => fn ($images) => $images->orderByDesc('is_primary')->orderBy('order'), 'payments']);

        return [
            'reference' => $booking->reference,
            'status' => $booking->status,
            'property' => [
                'id' => $booking->property->id,
                'name' => $booking->property->name,
                'city' => $booking->property->address_city,
                'state' => $booking->property->address_state,
                'image' => $booking->property->images->first()?->url,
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
            'quote' => Quote::forGuest($booking->price_breakdown),
            'expires_at' => $booking->expires_at,
            // A long-stay applicant's photo ID goes in with the rental application.
            'needs_verification' => $booking->verified_at === null && $booking->isOpen() && ! $this->isNewApplication($booking),
            'verification_submitted' => $booking->verification_submitted_at !== null,
            'needs_application' => $booking->needsRentalApplication() && $booking->isOpen(),
            'approval_expires_at' => $booking->approval_expires_at,
            'payment_method_id' => $booking->stripe_payment_method_id,
            'can_review' => app(Reviews::class)->canReview($booking),
            'reviewed' => $booking->review !== null,
            'condition_statement' => $booking->conditionStatement ? [
                'url' => app(ConditionStatements::class)->formUrl($booking->conditionStatement),
                'submitted' => $booking->conditionStatement->submitted_at !== null,
                'signed' => $booking->conditionStatement->signed_at !== null,
            ] : null,
            'payment_method_type' => $booking->payment_method_type,
            'can_pay' => $booking->status === Booking::STATUS_APPROVED && $candidates->payBlocker($booking) === null,
            'zelle' => $this->zelleDetails($booking, $candidates),
            'application_sent' => $booking->rentalApplications()->exists(),
            'payments' => $booking->payments->map(fn ($payment) => [
                'sequence' => $payment->sequence,
                'kind' => $payment->kind,
                'status' => $payment->status,
                'due_date' => $payment->due_date?->toDateString(),
                'amount' => $payment->amount,
                'paid_at' => $payment->paid_at,
            ]),
        ];
    }
}
