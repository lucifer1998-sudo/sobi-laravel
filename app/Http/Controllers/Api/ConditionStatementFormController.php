<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ConditionStatement;
use App\Services\ConditionStatements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The guest's condition statement form, reached with the token in the email
 * or from My Bookings. The token is the only key, as with the ID upload link.
 */
class ConditionStatementFormController extends Controller
{
    public function show(string $token): JsonResponse
    {
        $statement = $this->statement($token);
        $booking = $statement->booking;

        return response()->json([
            'reference' => $booking->reference,
            'listing' => $booking->property->name,
            'guest_name' => $booking->guest_name,
            'check_in' => $booking->check_in->toDateString(),
            'check_out' => $booking->check_out->toDateString(),
            'rooms' => $statement->rooms,
            // Staff's own wording, or the default in the guest's language.
            'instructions' => $statement->instructions ?: __('emails.condition.instructions'),
            'acknowledgment' => $statement->acknowledgment ?: __('emails.condition.acknowledgment'),
            'answers' => (object) ($statement->answers ?? []),
            'comments' => $statement->comments,
            'inspection_date' => ($statement->inspection_date ?? $booking->check_in)->toDateString(),
            'submitted_at' => $statement->submitted_at,
            'signed_at' => $statement->signed_at,
            'max_photos' => config('condition_statement.max_photos_per_item'),
        ]);
    }

    public function saveDraft(Request $request, string $token, ConditionStatements $statements): JsonResponse
    {
        $validated = $request->validate([
            'answers' => 'nullable|array',
            'comments' => 'nullable|string|max:5000',
            'inspection_date' => 'nullable|date',
        ]);

        $statements->saveDraft($this->statement($token), $validated['answers'] ?? [], $validated['comments'] ?? null, $validated['inspection_date'] ?? null);

        return response()->json(['saved' => true]);
    }

    public function storePhoto(Request $request, string $token, ConditionStatements $statements): JsonResponse
    {
        $validated = $request->validate([
            'room' => 'required|string|max:64',
            'item' => 'required|string|max:64',
            'photo' => 'required|file|mimes:jpeg,jpg,png,heic,webp|max:'.config('condition_statement.max_photo_kilobytes'),
        ]);

        $path = $statements->storePhoto($this->statement($token), $validated['room'], $validated['item'], $request->file('photo'));

        return response()->json(['path' => $path]);
    }

    /**
     * One of the guest's own photos, for the form to show.
     */
    public function photo(Request $request, string $token)
    {
        $statement = $this->statement($token);
        $path = (string) $request->query('path');

        $own = collect($statement->answers ?? [])->flatten()->filter(fn ($value) => $value === $path)->isNotEmpty();
        abort_unless($own && Storage::disk(ConditionStatements::DISK)->exists($path), 404);

        return Storage::disk(ConditionStatements::DISK)->response($path);
    }

    public function submit(Request $request, string $token, ConditionStatements $statements): JsonResponse
    {
        $validated = $request->validate([
            'answers' => 'required|array',
            'comments' => 'nullable|string|max:5000',
            'inspection_date' => 'required|date',
            'signature' => 'required|string',
            'acknowledged' => 'accepted',
        ]);

        $statements->submit($this->statement($token), $validated['answers'], $validated['comments'] ?? null, $validated['inspection_date'], $validated['signature']);

        return response()->json(['submitted' => true]);
    }

    private function statement(string $token): ConditionStatement
    {
        return ConditionStatement::with('booking.property')->where('token', $token)->firstOrFail();
    }
}
