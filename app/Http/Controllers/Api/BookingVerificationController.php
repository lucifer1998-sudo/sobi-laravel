<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Services\BookingVerification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The guest's ID upload page. Reached only through the signed link in the
 * verification email (or the "Verify my ID" button in My bookings), so it
 * needs no login, but the link stops working when the window closes.
 */
class BookingVerificationController extends Controller
{
    private const MAX_FILES = 4;

    private const MAX_KILOBYTES = 10240;

    public function show(string $reference): JsonResponse
    {
        $booking = $this->booking($reference);

        return response()->json([
            'reference' => $booking->reference,
            'listing' => $booking->property->name,
            'check_in' => $booking->check_in->toDateString(),
            'check_out' => $booking->check_out->toDateString(),
            'deadline' => $booking->expires_at,
            'status' => $booking->status,
            'verified' => $booking->verified_at !== null,
            'documents_received' => $booking->verificationDocuments()->count(),
        ]);
    }

    public function store(Request $request, string $reference, BookingVerification $verification): JsonResponse
    {
        $booking = $this->booking($reference);

        if (! in_array($booking->status, Booking::HOLDING_STATUSES, true) || $booking->verified_at) {
            abort(422, __('messages.verification_closed'));
        }

        $request->validate([
            'documents' => ['required', 'array', 'max:'.self::MAX_FILES],
            'documents.*' => ['required', 'file', 'mimes:jpeg,jpg,png,heic,pdf', 'max:'.self::MAX_KILOBYTES],
        ]);

        $count = $verification->storeDocuments($booking, $request->file('documents'));

        return response()->json(['received' => $count]);
    }

    private function booking(string $reference): Booking
    {
        return Booking::with('property:id,name')
            ->where('reference', $reference)
            ->where('source', Booking::SOURCE_SOBI)
            ->firstOrFail();
    }
}
