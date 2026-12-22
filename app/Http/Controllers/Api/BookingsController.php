<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\CancelHospitableReservation;
use App\Jobs\CreateHospitableReservation;
use App\Models\BlockedDate;
use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Payment;
use App\Models\Property;
use App\Services\Availability;
use App\Services\BookingApplication;
use App\Services\BookingLifecycle;
use App\Services\BookingVerification;
use App\Services\CancellationRefund;
use App\Services\CandidatePayment;
use App\Services\ConditionStatements;
use App\Services\HospitableCalendar;
use App\Services\HospitableWriter;
use App\Support\QueueNow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * The admin bookings screen: every stay from Sobi, admin entry and the
 * channels Hospitable manages. Owners and staff only.
 */
class BookingsController extends Controller
{
    private const CALENDAR_MAX_DAYS = 400;

    /**
     * Paginated list for the DataTable, filterable by listing and status.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorizeStaff();

        $query = Booking::with('property:id,name')
            ->withExists(['payments as awaiting_zelle' => fn ($payments) => $payments->where('status', Payment::STATUS_AWAITING_ZELLE)])
            ->withExists('rentalApplications');

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference', 'LIKE', "%{$search}%")
                    ->orWhere('platform_code', 'LIKE', "%{$search}%")
                    ->orWhere('guest_name', 'LIKE', "%{$search}%")
                    ->orWhere('guest_email', 'LIKE', "%{$search}%");
            });
        }

        // Multi-select filters arrive comma separated, e.g. "booked,pending_review".
        if ($request->filled('property_id')) {
            $query->whereIn('property_id', array_filter(explode(',', $request->property_id)));
        }
        if ($request->filled('status')) {
            $query->whereIn('status', array_filter(explode(',', $request->status)));
        }
        if ($request->filled('source')) {
            $query->whereIn('source', array_filter(explode(',', $request->source)));
        }

        if ($request->filled('attention')) {
            $kinds = array_filter(explode(',', $request->attention));
            $query->where(function ($attention) use ($kinds) {
                if (in_array('application_to_review', $kinds, true)) {
                    $attention->orWhere(fn ($q) => $q->where('status', Booking::STATUS_APPLIED)->whereHas('rentalApplications'));
                }
                if (in_array('id_to_review', $kinds, true)) {
                    $attention->orWhere(fn ($q) => $q->whereNotNull('verification_submitted_at')->whereNull('verified_at')->whereIn('status', [...Booking::HOLDING_STATUSES, ...Booking::CANDIDATE_STATUSES]));
                }
                if (in_array('refund_due', $kinds, true)) {
                    $attention->orWhere(fn ($q) => $q->where('refund_due', '>', 0)->whereNull('refunded_at'));
                }
                if (in_array('deposit_to_return', $kinds, true)) {
                    $attention->orWhere(fn ($q) => $q->where('status', Booking::STATUS_BOOKED)
                        ->where('check_out', '<=', today()->toDateString())
                        ->whereNull('deposit_refunded_at')
                        ->where('price_breakdown->refundable_deposit', '>', 0));
                }
                if (in_array('zelle_to_confirm', $kinds, true)) {
                    $attention->orWhereHas('payments', fn ($payments) => $payments->where('status', Payment::STATUS_AWAITING_ZELLE));
                }
                if (in_array('payment_failed', $kinds, true)) {
                    $attention->orWhereHas('payments', fn ($payments) => $payments->where('status', 'failed'));
                }
            });
        }

        $sortBy = $request->get('sort_by');
        $sortOrder = strtolower((string) $request->get('sort_order')) === 'asc' ? 'asc' : 'desc';

        if (in_array($sortBy, ['reference', 'guest_name', 'check_in', 'check_out', 'status', 'created_at'], true)) {
            $query->orderBy($sortBy, $sortOrder);
        } else {
            $query->orderBy('check_in', 'desc');
        }

        $perPage = min((int) $request->get('per_page', env('PAGINATION_LIMIT', 15)), 100);
        $bookings = $query->paginate($perPage);

        $bookings->getCollection()->transform(fn (Booking $booking) => $this->row($booking));

        return response()->json($bookings);
    }

    /**
     * Pulls one listing's prices, minimum stays and availability from
     * Hospitable now, the same as the half-hourly sync. The calendar page
     * calls it once per listing, so each request stays short.
     */
    public function syncCalendar(string $propertyId, HospitableCalendar $calendar): JsonResponse
    {
        $this->authorizeStaff();

        $property = Property::findOrFail($propertyId);
        $saved = $calendar->sync($property, now()->startOfDay(), now()->startOfDay()->addDays(365));

        if ($saved === null) {
            return response()->json(['message' => "Hospitable did not answer for {$property->name}. Try again in a minute."], 502);
        }

        return response()->json(['days' => $saved]);
    }

    /**
     * The month view: one row per listing, with the stays and admin blocks
     * that touch the month. Cancelled and expired stays are left out.
     */
    public function calendar(Request $request): JsonResponse
    {
        $this->authorizeStaff();

        $validated = $request->validate([
            'month' => 'nullable|date_format:Y-m',
            'start' => 'nullable|date_format:Y-m-d|required_with:end',
            'end' => 'nullable|date_format:Y-m-d|after:start',
            'property_id' => 'nullable|string',
        ]);

        // The calendar scrolls, loading a slice of days at a time. A month
        // still works for anything that asks for one.
        if (isset($validated['start'])) {
            $start = Carbon::parse($validated['start'])->startOfDay();
            $end = Carbon::parse($validated['end'])->startOfDay();
            if ($start->diffInDays($end) > self::CALENDAR_MAX_DAYS) {
                throw ValidationException::withMessages(['end' => ['Ask for at most '.self::CALENDAR_MAX_DAYS.' days at a time.']]);
            }
        } else {
            $start = isset($validated['month']) ? Carbon::createFromFormat('Y-m-d', $validated['month'].'-01') : today()->startOfMonth();
            $start = $start->copy()->startOfDay();
            $end = $start->copy()->addMonth();
        }
        $range = [$start->toDateString(), $end->toDateString()];

        $properties = Property::orderBy('name');
        if (! empty($validated['property_id'])) {
            $properties->whereIn('id', explode(',', $validated['property_id']));
        } else {
            // Live listings, plus any hidden one that has a stay this month.
            $properties->where(function ($q) use ($range) {
                $q->where('listed', true)
                    ->orWhereHas('bookings', fn ($b) => $b->holdingNightsBetween(...$range));
            });
        }
        $properties = $properties->get(['id', 'name', 'listed', 'hospitable_status', 'parent_id', 'currency', 'picture_url', 'checkin_time', 'checkout_time', 'calendar_restricted']);
        $properties->load('coverImage');
        $properties = $this->childrenUnderParents($properties);
        $writer = app(HospitableWriter::class);
        foreach ($properties as $property) {
            $property->setAttribute('picture_url', $property->coverPhotoUrl());
            $property->unsetRelation('coverImage');
            $property->setAttribute('linked_ids', $property->linkedPropertyIds());
            $property->setAttribute('can_edit_rates', $writer->canWriteCalendar($property));
        }
        $propertyIds = $properties->pluck('id');

        // Stays on a parent or child listing are drawn as hatched "blocked by"
        // bars, so those listings' stays are loaded even when they aren't shown.
        $linkedIds = $properties->pluck('linked_ids')->flatten()->unique()->diff($propertyIds);

        $bookings = Booking::whereIn('property_id', $propertyIds->merge($linkedIds))
            ->holdingNightsBetween(...$range)
            ->orderBy('check_in')
            ->get();

        $blocks = BlockedDate::whereIn('property_id', $propertyIds)
            ->coveringNightsBetween(...$range)
            ->orderBy('start_date')
            ->get();

        $days = CalendarDay::whereIn('property_id', $propertyIds)
            ->where('date', '>=', $range[0])
            ->where('date', '<', $range[1])
            ->orderBy('date')
            ->get()
            ->groupBy('property_id')
            ->map(fn ($propertyDays) => $propertyDays->map(fn (CalendarDay $day) => [
                'date' => $day->date->toDateString(),
                'available' => $day->available,
                'reason' => $day->status_reason,
                'source' => $day->status_source,
                'price' => $day->price,
                'min_stay' => $day->min_stay,
                'closed_for_checkin' => $day->closed_for_checkin,
                'closed_for_checkout' => $day->closed_for_checkout,
            ])->values());

        return response()->json([
            'month' => $start->format('Y-m'),
            'start' => $range[0],
            'end' => $range[1],
            'properties' => $properties,
            'bookings' => $bookings->map(fn (Booking $booking) => $this->row($booking)),
            'days' => $days,
            'blocks' => $blocks->map(fn (BlockedDate $block) => [
                'id' => $block->id,
                'property_id' => $block->property_id,
                'start_date' => $block->start_date->toDateString(),
                'end_date' => $block->end_date->toDateString(),
                'reason' => $block->reason,
                'note' => $block->note,
            ]),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $this->authorizeStaff();

        $booking = Booking::with(['property:id,name,address_city,address_state,currency,picture_url,checkin_time,checkout_time', 'user:id,name,email', 'createdBy:id,name'])->findOrFail($id);

        return response()->json($this->detail($booking));
    }

    /**
     * A booking entered by an admin (phone, email, repeat guest). It is held
     * on Sobi straight away and sent to Hospitable as a manual reservation.
     *
     * Overlapping stays and blocks are always refused. Hospitable's rules
     * (minimum stay, closed check-in days) can be overridden on purpose,
     * because an admin may agree a shorter stay with a guest.
     */
    public function store(Request $request, Availability $availability): JsonResponse
    {
        $this->authorizeStaff();

        $validated = $request->validate([
            'property_id' => 'required|string|exists:properties,id',
            'check_in' => 'required|date_format:Y-m-d',
            'check_out' => 'required|date_format:Y-m-d|after:check_in',
            'adults' => 'required|integer|min:1|max:50',
            'children' => 'nullable|integer|min:0|max:50',
            'infants' => 'nullable|integer|min:0|max:20',
            'pets' => 'nullable|integer|min:0|max:10',
            'guest_first_name' => 'required|string|max:100',
            'guest_last_name' => 'required|string|max:100',
            'guest_email' => 'required|email|max:255',
            'guest_phone' => 'nullable|string|max:50',
            'guest_locale' => 'nullable|in:en,es,fr',
            'notify_emails' => 'nullable|array|max:10',
            'notify_emails.*' => 'email|max:255',
            'admin_notes' => 'nullable|string|max:2000',
            'override_rules' => 'nullable|boolean',
        ]);

        $property = Property::findOrFail($validated['property_id']);
        $verdict = $availability->check($property, Carbon::parse($validated['check_in']), Carbon::parse($validated['check_out']));

        $overridable = ['min_stay', 'closed_for_checkin', 'closed_for_checkout', 'no_calendar'];
        $overriding = ! empty($validated['override_rules']) && in_array($verdict['reason'], $overridable, true);

        if (! $verdict['available'] && ! $overriding) {
            throw ValidationException::withMessages([
                'check_in' => [$this->reasonText($verdict)],
            ])->status(422);
        }

        $booking = Booking::create([
            'property_id' => $property->id,
            'created_by' => Auth::id(),
            'source' => Booking::SOURCE_MANUAL,
            'platform' => 'sobi_admin',
            'check_in' => $validated['check_in'],
            'check_out' => $validated['check_out'],
            'adults' => $validated['adults'],
            'children' => $validated['children'] ?? 0,
            'infants' => $validated['infants'] ?? 0,
            'pets' => $validated['pets'] ?? 0,
            'guest_name' => trim($validated['guest_first_name'].' '.$validated['guest_last_name']),
            'guest_email' => $validated['guest_email'],
            'guest_phone' => $validated['guest_phone'] ?? null,
            'guest_locale' => $validated['guest_locale'] ?? 'en',
            'notify_emails' => array_values(array_unique($validated['notify_emails'] ?? [])),
            'admin_notes' => $validated['admin_notes'] ?? null,
            'status' => Booking::STATUS_BOOKED,
            'acceptance' => 'manual',
            'accepted_at' => now(),
            'currency' => $property->currency ?: 'USD',
            'hospitable_sync_status' => 'pending',
        ]);

        QueueNow::dispatch(new CreateHospitableReservation($booking->id));

        return response()->json($this->detail($booking->fresh(['property'])), 201);
    }

    /**
     * Status changes from the booking page. Stays that came from Airbnb, Vrbo
     * and the other channels are managed in Hospitable and can't be changed
     * here.
     */
    /**
     * Staff record a payment that arrived outside Stripe, by Zelle. For a
     * long stay's move-in payment this books the stay.
     */
    public function markPaymentPaid(int $id, int $sequence, CandidatePayment $candidates): JsonResponse
    {
        $this->authorizeStaff();

        $booking = Booking::with('property')->findOrFail($id);
        $payment = $booking->payments()->where('sequence', $sequence)->firstOrFail();

        if (! in_array($payment->status, [Payment::STATUS_SCHEDULED, Payment::STATUS_FAILED, Payment::STATUS_AWAITING_ZELLE], true)) {
            abort(422, 'This payment is already paid or on its way through Stripe.');
        }

        $candidates->markPaid($booking, $payment);

        return response()->json($this->detail($booking->fresh(['property'])));
    }

    /**
     * What the cancellation policy suggests refunding if staff cancel today.
     */
    public function cancellationRefund(int $id, CancellationRefund $refunds): JsonResponse
    {
        $this->authorizeStaff();

        return response()->json($refunds->suggest(Booking::with('property')->findOrFail($id)));
    }

    public function action(Request $request, int $id, string $action): JsonResponse
    {
        $this->authorizeStaff();

        $booking = Booking::findOrFail($id);

        if ($booking->source === Booking::SOURCE_HOSPITABLE) {
            abort(422, 'This stay is managed in Hospitable. Change it there.');
        }

        $open = in_array($booking->status, Booking::HOLDING_STATUSES, true);

        // A long-stay candidate: approving charges the move-in payment (or
        // emails the guest a link), and only then are the dates taken.
        if ($action === 'accept' && $booking->isCandidate()) {
            if ($booking->needsRentalApplication() && ! $booking->rentalApplications()->exists()) {
                abort(422, 'The guest has not sent their rental application yet. Copy the link from this page and send it to them.');
            }
            app(CandidatePayment::class)->approve($booking);

            return response()->json($this->detail($booking->fresh(['property'])));
        }
        if ($action === 'resend-payment-link') {
            app(CandidatePayment::class)->resendPaymentLink($booking);

            return response()->json($this->detail($booking->fresh(['property'])));
        }

        if ($action === 'accept') {
            if ($booking->status !== Booking::STATUS_PENDING_REVIEW) {
                abort(422, 'Only bookings waiting for review can be accepted.');
            }
            if ($booking->needsRentalApplication() && ! $booking->rentalApplications()->exists()) {
                abort(422, 'The guest has not sent their rental application yet. Copy the link from this page and send it to them.');
            }
            $booking->accepted_at = now();
            // Booked once the guest's ID is verified too; until then it stays reserved.
            $booking->status = $booking->verified_at ? Booking::STATUS_BOOKED : Booking::STATUS_RESERVED;
        } elseif ($action === 'verify') {
            if (! $booking->isOpen()) {
                abort(422, 'Only open bookings can be marked verified.');
            }
            $booking->verified_at = now();
            if ($booking->status === Booking::STATUS_RESERVED) {
                $booking->status = Booking::STATUS_BOOKED;
            }
        } elseif ($action === 'mark-refunded') {
            // Staff refund in the Stripe dashboard; this only records that they did.
            if (! $booking->refund_due || $booking->refunded_at) {
                abort(422, 'There is no refund waiting on this booking.');
            }
            $booking->refunded_at = now();
        } elseif ($action === 'mark-deposit-returned') {
            if (empty($booking->price_breakdown['refundable_deposit']) || $booking->deposit_refunded_at) {
                abort(422, 'There is no deposit waiting to be returned on this booking.');
            }
            $booking->deposit_refunded_at = now();
        } elseif ($action === 'resend-verification') {
            // An applicant's ID goes in with the rental application, so they get the application link instead.
            if ($booking->source !== Booking::SOURCE_SOBI || ! $booking->isOpen() || $booking->isCandidate() || $booking->verified_at) {
                abort(422, 'This booking does not need verifying.');
            }
            app(BookingVerification::class)->sendRequest($booking);

            return response()->json($this->detail($booking->fresh(['property'])));
        } elseif ($action === 'reject' && $booking->isCandidate()) {
            // The application fee is kept, so there is nothing to refund.
            $booking->status = Booking::STATUS_CANCELLED;
            $booking->cancelled_at = now();
            $booking->payment_hold_until = null;
        } elseif ($action === 'reject' || $action === 'cancel') {
            if (! $open) {
                abort(422, 'This booking is already closed.');
            }
            if ($action === 'reject' && $booking->status !== Booking::STATUS_PENDING_REVIEW) {
                abort(422, 'Only bookings waiting for review can be rejected. Cancel it instead.');
            }
            $booking->status = Booking::STATUS_CANCELLED;
            $booking->cancelled_at = now();
            // Turned down, so the guest gets everything back but Stripe's fees.
            if ($action === 'reject') {
                $booking->refund_due = app(BookingLifecycle::class)->refundDue($booking, 0);
            }
            // Cancelling: staff confirm the amount, which the dialog starts at
            // the cancellation policy's suggestion. Nothing is refunded by Sobi.
            if ($action === 'cancel') {
                $validated = $request->validate([
                    'refund_due' => 'nullable|integer|min:0|max:'.$booking->amountPaid(),
                ]);
                $booking->refund_due = $validated['refund_due'] ?? null;
            }
        } else {
            abort(404);
        }

        $booking->save();

        if ($booking->status === Booking::STATUS_CANCELLED) {
            QueueNow::dispatch(new CancelHospitableReservation($booking->id));
        }

        return response()->json($this->detail($booking->fresh(['property'])));
    }

    /**
     * Listings for the admin filters and the manual booking form.
     */
    public function listings(): JsonResponse
    {
        $this->authorizeStaff();

        return response()->json(
            Property::orderBy('name')->get(['id', 'name', 'listed', 'capacity_max', 'currency'])
        );
    }

    /**
     * An uploaded ID document, streamed from the private disk.
     */
    public function document(int $id, int $documentId)
    {
        $this->authorizeStaff();

        $document = Booking::findOrFail($id)->verificationDocuments()->findOrFail($documentId);

        return Storage::disk(BookingVerification::DISK)->response($document->path, $document->original_name);
    }

    /**
     * Listings in name order, with each child moved to sit under its parent,
     * the way Hospitable's calendar lists them.
     */
    private function childrenUnderParents(Collection $properties): Collection
    {
        $shownIds = $properties->pluck('id')->all();
        $ordered = collect();

        foreach ($properties as $property) {
            if ($property->parent_id && in_array($property->parent_id, $shownIds, true)) {
                continue;
            }

            $property->setAttribute('is_child', false);
            $ordered->push($property);

            foreach ($properties->where('parent_id', $property->id) as $child) {
                $child->setAttribute('is_child', true);
                $ordered->push($child);
            }
        }

        return $ordered;
    }

    /**
     * The payment in the Stripe dashboard, where refunds are made.
     */
    private function stripeUrl(?string $paymentIntentId, ?string $invoiceId): ?string
    {
        $base = str_starts_with((string) config('services.stripe.secret'), 'sk_test_')
            ? 'https://dashboard.stripe.com/test/'
            : 'https://dashboard.stripe.com/';

        if ($paymentIntentId) {
            return $base.'payments/'.$paymentIntentId;
        }

        return $invoiceId ? $base.'invoices/'.$invoiceId : null;
    }

    private function row(Booking $booking): array
    {
        return [
            'id' => $booking->id,
            'reference' => $booking->reference,
            'property' => $booking->property ? ['id' => $booking->property->id, 'name' => $booking->property->name] : null,
            'property_id' => $booking->property_id,
            'guest_name' => $booking->guest_name,
            'check_in' => $booking->check_in->toDateString(),
            'check_out' => $booking->check_out->toDateString(),
            'nights' => (int) $booking->check_in->diffInDays($booking->check_out),
            'guests' => $booking->adults + $booking->children,
            'status' => $booking->status,
            'source' => $booking->source,
            'platform' => $booking->platform,
            'platform_code' => $booking->platform_code,
            'currency' => $booking->currency,
            'total' => $booking->total,
            'attention' => $this->attention($booking),
        ];
    }

    /**
     * Short labels for what staff need to do on this booking, for the list.
     *
     * @return array<int, string>
     */
    private function attention(Booking $booking): array
    {
        $labels = [];

        // Until the rental application is in there is nothing to review.
        if ($booking->status === Booking::STATUS_APPLIED && $booking->rental_applications_exists) {
            $labels[] = 'application_to_review';
        }
        if ($booking->verification_submitted_at && ! $booking->verified_at && $booking->isOpen()) {
            $labels[] = 'id_to_review';
        }
        if ($booking->awaiting_zelle) {
            $labels[] = 'zelle_to_confirm';
        }
        if ($booking->refund_due && ! $booking->refunded_at) {
            $labels[] = 'refund_due';
        }
        if ($booking->status === Booking::STATUS_BOOKED
            && $booking->check_out->lte(today())
            && ! $booking->deposit_refunded_at
            && ! empty($booking->price_breakdown['refundable_deposit'])) {
            $labels[] = 'deposit_to_return';
        }

        return $labels;
    }

    /**
     * Other long-stay applications for overlapping dates on this listing or
     * a linked one, so staff can compare candidates.
     */
    private function otherCandidates(Booking $booking): array
    {
        return Booking::whereIn('property_id', array_merge([$booking->property_id], $booking->property?->linkedPropertyIds() ?? []))
            ->whereKeyNot($booking->id)
            ->whereIn('status', [...Booking::CANDIDATE_STATUSES, Booking::STATUS_BOOKED])
            ->where('check_in', '<', $booking->check_out->toDateString())
            ->where('check_out', '>', $booking->check_in->toDateString())
            ->orderBy('created_at')
            ->get()
            ->map(fn (Booking $other) => [
                'id' => $other->id,
                'reference' => $other->reference,
                'guest_name' => $other->guest_name,
                'status' => $other->status,
                'check_in' => $other->check_in->toDateString(),
                'check_out' => $other->check_out->toDateString(),
                'verified' => $other->verified_at !== null,
                'has_application' => $other->rentalApplications()->exists(),
            ])
            ->all();
    }

    private function detail(Booking $booking): array
    {
        return array_merge($this->row($booking), [
            // The side panel on the bookings screen shows the listing photo and
            // the house check-in and checkout times, like Hospitable does.
            'property' => $booking->property ? [
                'id' => $booking->property->id,
                'name' => $booking->property->name,
                'picture_url' => $booking->property->coverPhotoUrl(),
                'checkin_time' => $booking->property->checkin_time,
                'checkout_time' => $booking->property->checkout_time,
            ] : null,
            'adults' => $booking->adults,
            'children' => $booking->children,
            'infants' => $booking->infants,
            'pets' => $booking->pets,
            'guest_email' => $booking->guest_email,
            'guest_phone' => $booking->guest_phone,
            'guest_locale' => $booking->guest_locale,
            'trip_reason' => $booking->trip_reason,
            'admin_notes' => $booking->admin_notes,
            'notify_emails' => $booking->notify_emails ?? [],
            'acceptance' => $booking->acceptance,
            'accepted_at' => $booking->accepted_at,
            'verified_at' => $booking->verified_at,
            'expires_at' => $booking->expires_at,
            'cancelled_at' => $booking->cancelled_at,
            'created_at' => $booking->created_at,
            'created_by' => $booking->createdBy?->name,
            'hospitable_reservation_id' => $booking->hospitable_reservation_id,
            'hospitable_sync_status' => $booking->hospitable_sync_status,
            'hospitable_sync_error' => $booking->hospitable_sync_error,
            'subtotal' => $booking->subtotal,
            'fees_total' => $booking->fees_total,
            'discount_total' => $booking->discount_total,
            'price_breakdown' => $booking->price_breakdown,
            // What Stripe kept from the payments made so far. Each fee is read
            // from Stripe once, then kept on the payment.
            'stripe_fees' => app(BookingLifecycle::class)->stripeFees($booking),
            'can_change' => $booking->source !== Booking::SOURCE_HOSPITABLE,
            'verification_requested_at' => $booking->verification_requested_at,
            'verification_submitted_at' => $booking->verification_submitted_at,
            'documents' => $booking->verificationDocuments()->get()->map(fn ($document) => [
                'id' => $document->id,
                'name' => $document->original_name,
                'mime_type' => $document->mime_type,
                'size' => $document->size,
                'uploaded_at' => $document->created_at,
            ]),
            'needs_application' => $booking->needsRentalApplication(),
            'rental_application' => $this->rentalApplication($booking),
            'application_url' => $booking->needsRentalApplication() && $booking->isOpen()
                ? app(BookingApplication::class)->applyUrl($booking)
                : null,
            'is_candidate' => $booking->isCandidate(),
            'payment_method_type' => $booking->payment_method_type,
            'condition_statement' => $booking->conditionStatement ? [
                'id' => $booking->conditionStatement->id,
                'emailed_at' => $booking->conditionStatement->emailed_at,
                'form_url' => app(ConditionStatements::class)->formUrl($booking->conditionStatement),
                'submitted_at' => $booking->conditionStatement->submitted_at,
                'signed_at' => $booking->conditionStatement->signed_at,
                'flagged' => count($booking->conditionStatement->flagged()),
            ] : null,
            'approval_expires_at' => $booking->approval_expires_at,
            'payment_hold_until' => $booking->payment_hold_until,
            // What the guest opens to pay once approved (they sign in first).
            'payment_url' => $booking->status === Booking::STATUS_APPROVED
                ? rtrim((string) config('services.frontend.url'), '/')."/bookings/{$booking->reference}/pay"
                : null,
            'other_candidates' => $booking->isCandidate() || $booking->status === Booking::STATUS_DATES_TAKEN ? $this->otherCandidates($booking) : [],
            'amount_paid' => $booking->amountPaid(),
            'refund_due' => $booking->refund_due,
            'refunded_at' => $booking->refunded_at,
            'refundable_deposit' => (int) ($booking->price_breakdown['refundable_deposit'] ?? 0),
            'deposit_refunded_at' => $booking->deposit_refunded_at,
            'payments' => $booking->payments()->get()->map(fn ($payment) => [
                'sequence' => $payment->sequence,
                'kind' => $payment->kind,
                'status' => $payment->status,
                'due_date' => $payment->due_date?->toDateString(),
                'amount' => $payment->amount,
                'discount' => $payment->discount,
                'paid_at' => $payment->paid_at,
                'zelle_sent_at' => $payment->zelle_sent_at,
                'failure_message' => $payment->failure_message,
                'stripe_url' => $this->stripeUrl($payment->stripe_payment_intent_id, $payment->stripe_invoice_id),
            ]),
        ]);
    }

    private function rentalApplication(Booking $booking): ?array
    {
        $application = $booking->latestRentalApplication();

        if (! $application) {
            return null;
        }

        return [
            'application_id' => $application->application_id,
            'name' => $application->full_name,
            'submitted_at' => $application->created_at,
            'documents' => $application->documents()->count(),
            'count' => $booking->rentalApplications()->count(),
        ];
    }

    private function reasonText(array $verdict): string
    {
        return match ($verdict['reason']) {
            'min_stay' => "This listing has a minimum stay of {$verdict['min_stay']} nights. Tick \"override\" to book it anyway.",
            'closed_for_checkin' => 'Check-in is closed on that day in Hospitable. Tick "override" to book it anyway.',
            'closed_for_checkout' => 'Checkout is closed on that day in Hospitable. Tick "override" to book it anyway.',
            'no_calendar' => 'There are no prices from Hospitable for those dates. Tick "override" to book it anyway.',
            'in_the_past' => 'The check-in date has already passed.',
            'invalid_dates' => 'Checkout has to be after check-in.',
            default => 'Those dates are already booked or blocked.',
        };
    }

    private function authorizeStaff(): void
    {
        $user = Auth::user();

        if (! $user || ! $user->hasAnyRole(['owner', 'staff'])) {
            abort(403, 'You do not have access to bookings.');
        }
    }
}
