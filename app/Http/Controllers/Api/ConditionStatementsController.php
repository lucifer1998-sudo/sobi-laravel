<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\ConditionStatement;
use App\Models\ConditionStatementTemplate;
use App\Models\Property;
use App\Services\ConditionStatements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Staff side of the condition statement: each listing's checklist, the
 * statements guests send, countersigning them, and the signed PDFs.
 */
class ConditionStatementsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = ConditionStatement::with('booking.property:id,name')
            ->whereHas('booking', function ($bookings) use ($request) {
                if ($request->filled('property_id')) {
                    $bookings->where('property_id', $request->property_id);
                }
                if ($request->filled('search')) {
                    $bookings->where(fn ($match) => $match->where('guest_name', 'like', "%{$request->search}%")->orWhere('reference', 'like', "%{$request->search}%"));
                }
            })
            ->latest();

        return response()->json($query->paginate(min((int) $request->input('per_page', 20), 100))->through(fn (ConditionStatement $statement) => [
            'id' => $statement->id,
            'reference' => $statement->booking->reference,
            'booking_id' => $statement->booking_id,
            'guest_name' => $statement->booking->guest_name,
            'listing' => $statement->booking->property->name,
            'check_in' => $statement->booking->check_in->toDateString(),
            'emailed_at' => $statement->emailed_at,
            'submitted_at' => $statement->submitted_at,
            'signed_at' => $statement->signed_at,
            'flagged' => count($statement->flagged()),
        ]));
    }

    public function show(int $id): JsonResponse
    {
        $statement = ConditionStatement::with('booking.property', 'signer')->findOrFail($id);
        $booking = $statement->booking;

        return response()->json([
            'id' => $statement->id,
            'booking' => ['id' => $booking->id, 'reference' => $booking->reference, 'guest_name' => $booking->guest_name, 'guest_email' => $booking->guest_email, 'check_in' => $booking->check_in->toDateString(), 'check_out' => $booking->check_out->toDateString()],
            'listing' => $booking->property->name,
            'rooms' => $this->withNames($statement->rooms),
            'answers' => (object) ($statement->answers ?? []),
            'flagged' => array_map(fn ($flag) => [
                'room' => ConditionStatementTemplate::roomName($flag['room']),
                'item' => ConditionStatementTemplate::itemName($flag['item']),
                'status' => $flag['answer']['status'],
                'note' => $flag['answer']['note'] ?? '',
                'photos' => $flag['answer']['photos'] ?? [],
            ], $statement->flagged()),
            'comments' => $statement->comments,
            'inspection_date' => $statement->inspection_date?->toDateString(),
            'has_guest_signature' => (bool) $statement->guest_signature_path,
            'form_url' => app(ConditionStatements::class)->formUrl($statement),
            'emailed_at' => $statement->emailed_at,
            'submitted_at' => $statement->submitted_at,
            'signed_at' => $statement->signed_at,
            'signed_by' => $statement->signer?->name,
        ]);
    }

    /**
     * A photo or signature from the statement, for staff to see.
     */
    public function file(Request $request, int $id)
    {
        $statement = ConditionStatement::findOrFail($id);
        $path = $request->query('kind') === 'signature' ? $statement->guest_signature_path : (string) $request->query('path');

        abort_unless($path && Str::startsWith($path, "bookings/{$statement->booking->reference}/condition/") && Storage::disk(ConditionStatements::DISK)->exists($path), 404);

        return Storage::disk(ConditionStatements::DISK)->response($path);
    }

    public function pdf(int $id, ConditionStatements $statements)
    {
        $statement = ConditionStatement::with('booking.property', 'signer')->findOrFail($id);

        if ($statement->pdf_path && Storage::disk(ConditionStatements::DISK)->exists($statement->pdf_path)) {
            return Storage::disk(ConditionStatements::DISK)->download($statement->pdf_path, "condition-statement-{$statement->booking->reference}.pdf");
        }

        // Not signed yet: a preview of what will be signed.
        return response($statements->pdf($statement), 200, ['Content-Type' => 'application/pdf']);
    }

    public function countersign(Request $request, int $id, ConditionStatements $statements): JsonResponse
    {
        $validated = $request->validate(['signature' => 'required|string']);
        $statements->countersign(ConditionStatement::with('booking.property')->findOrFail($id), Auth::user(), $validated['signature']);

        return $this->show($id);
    }

    public function destroy(int $id, ConditionStatements $statements): JsonResponse
    {
        $statements->delete(ConditionStatement::with('booking')->findOrFail($id));

        return response()->json(['deleted' => true]);
    }

    /**
     * Makes the statement now and emails it, instead of waiting for the day
     * before check-in (e.g. a stay booked late, or the email was lost).
     */
    public function send(int $bookingId, ConditionStatements $statements): JsonResponse
    {
        $booking = Booking::with('property')->findOrFail($bookingId);

        if (! $booking->needsRentalApplication() || $booking->status !== Booking::STATUS_BOOKED) {
            abort(422, 'Only booked stays of 30 nights or more have a condition statement.');
        }

        $statement = $booking->conditionStatement ?? $statements->createFor($booking);
        if ($statement->submitted_at) {
            abort(422, 'The guest has already sent this statement.');
        }
        $statements->email($statement->fresh('booking.property'));

        // The booking page sends this and expects the booking back, like its other actions.
        return app(BookingsController::class)->show($booking->id);
    }

    /**
     * A listing's checklist, for the listing editor.
     */
    public function template(string $propertyId): JsonResponse
    {
        $property = Property::findOrFail($propertyId);

        return response()->json($this->formatTemplate(ConditionStatementTemplate::for($property)));
    }

    public function saveTemplate(Request $request, string $propertyId): JsonResponse
    {
        $property = Property::findOrFail($propertyId);

        $validated = $request->validate([
            'rooms' => 'required|array|min:1|max:40',
            'rooms.*.id' => 'required|string|max:64',
            'rooms.*.type' => 'required|string|in:custom,'.implode(',', array_keys(config('condition_statement.room_types'))),
            'rooms.*.number' => 'nullable|integer|min:1|max:20',
            'rooms.*.name' => 'nullable|required_if:rooms.*.type,custom|string|max:80',
            'rooms.*.enabled' => 'required|boolean',
            'rooms.*.items' => 'present|array|max:40',
            'rooms.*.items.*.id' => 'required|string|max:64',
            'rooms.*.items.*.name' => 'nullable|string|max:80',
            'rooms.*.items.*.enabled' => 'required|boolean',
            'instructions' => 'nullable|string|max:3000',
            'acknowledgment' => 'nullable|string|max:3000',
            'reset' => 'nullable|boolean',
        ], [], ['rooms.*.name' => 'room name']);

        $template = ConditionStatementTemplate::firstOrNew(['property_id' => $property->id]);

        if (! empty($validated['reset'])) {
            $template->fill(['rooms' => ConditionStatementTemplate::defaultRooms($property), 'instructions' => null, 'acknowledgment' => null])->save();

            return response()->json($this->formatTemplate($template));
        }

        foreach ($validated['rooms'] as $room) {
            foreach ($room['items'] as $item) {
                // An item staff added has no built-in name, so it needs its own.
                if (! config("condition_statement.items.{$item['id']}") && trim((string) ($item['name'] ?? '')) === '') {
                    abort(422, 'Give every item you added a name.');
                }
            }
        }

        $template->fill([
            'rooms' => $validated['rooms'],
            'instructions' => trim((string) ($validated['instructions'] ?? '')) ?: null,
            'acknowledgment' => trim((string) ($validated['acknowledgment'] ?? '')) ?: null,
        ])->save();

        return response()->json($this->formatTemplate($template));
    }

    /**
     * Rooms and items with the English names staff see.
     */
    private function withNames(array $rooms): array
    {
        return array_map(fn (array $room) => array_merge($room, [
            'display_name' => ConditionStatementTemplate::roomName($room),
            'items' => array_map(fn (array $item) => array_merge($item, ['display_name' => ConditionStatementTemplate::itemName($item)]), $room['items']),
        ]), $rooms);
    }

    private function formatTemplate(ConditionStatementTemplate $template): array
    {
        return [
            'rooms' => $this->withNames($template->rooms),
            'instructions' => $template->instructions,
            'acknowledgment' => $template->acknowledgment,
            'default_instructions' => __('emails.condition.instructions', [], 'en'),
            'default_acknowledgment' => __('emails.condition.acknowledgment', [], 'en'),
            'room_types' => collect(config('condition_statement.room_types'))->map(fn ($type) => [
                'name' => $type['name'],
                'items' => array_map(fn ($item) => ['id' => $item, 'name' => config("condition_statement.items.{$item}")], $type['items']),
            ]),
            // Every standard item, which staff can add to any room. Guests see
            // these in their own language.
            'item_library' => collect(config('condition_statement.items'))
                ->map(fn ($name, $id) => ['id' => $id, 'name' => $name])
                ->values(),
            'max_photos' => config('condition_statement.max_photos_per_item'),
            'saved' => $template->exists,
        ];
    }
}
