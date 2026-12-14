<?php

namespace App\Services;

use App\Mail\Bookings\ApplicationReceived;
use App\Mail\Bookings\StaffBookingAlert;
use App\Mail\Bookings\VerificationRequest;
use App\Models\Booking;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * Getting a guest's ID before their stay is confirmed: the emailed link, the
 * upload, and telling staff there is something to review. Staff mark the
 * booking verified from the admin; that moves it from Reserved to Booked.
 */
class BookingVerification
{
    public const DISK = 'local';

    /**
     * The website page where the guest uploads their ID. The signature covers
     * the API route the page talks to (same pattern as the rental application
     * documents), and stops working when the verification window closes.
     */
    public function uploadUrl(Booking $booking): string
    {
        $signedApiUrl = URL::temporarySignedRoute(
            'bookings.verification',
            // A long-stay candidate has no deadline; the link lasts until check-in.
            $booking->expires_at ?? $booking->check_in->copy()->endOfDay(),
            ['reference' => $booking->reference]
        );

        $query = parse_url($signedApiUrl, PHP_URL_QUERY);
        $locale = $booking->guest_locale ?: 'en';
        $prefix = $locale === config('app.fallback_locale') ? '' : "/{$locale}";

        return rtrim((string) config('services.frontend.url'), '/').$prefix
            ."/verify?reference={$booking->reference}&{$query}";
    }

    /**
     * The long-stay version: thanks for applying, with a button to the rental
     * application. The photo ID is one of the application's documents, so
     * there is no separate ID request.
     */
    public function sendApplicationReceived(Booking $booking): void
    {
        if (! $booking->guest_email) {
            return;
        }

        try {
            Mail::to($booking->guest_email)
                ->locale($booking->guest_locale ?: 'en')
                ->queue(new ApplicationReceived($booking->loadMissing('property'), app(BookingApplication::class)->applyUrl($booking)));
        } catch (\Throwable $e) {
            Log::error('Could not send the application email', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }

    public function sendRequest(Booking $booking): void
    {
        if (! $booking->guest_email) {
            return;
        }

        try {
            Mail::to($booking->guest_email)
                ->locale($booking->guest_locale ?: 'en')
                ->queue(new VerificationRequest($booking->loadMissing('property'), $this->uploadUrl($booking)));

            $booking->update(['verification_requested_at' => now()]);
        } catch (\Throwable $e) {
            Log::error('Could not send the ID verification request', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    public function storeDocuments(Booking $booking, array $files): int
    {
        foreach ($files as $file) {
            $booking->verificationDocuments()->create([
                'original_name' => $file->getClientOriginalName(),
                'path' => $file->store("bookings/{$booking->reference}/verification", self::DISK),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
            ]);
        }

        $firstUpload = $booking->verification_submitted_at === null;
        $booking->update(['verification_submitted_at' => now()]);

        $adminEmail = config('mail.admin_address');
        if ($firstUpload && $adminEmail) {
            try {
                Mail::to($adminEmail)->queue(new StaffBookingAlert($booking->loadMissing('property'), StaffBookingAlert::VERIFICATION_SUBMITTED));
            } catch (\Throwable $e) {
                Log::error('Could not tell staff about an ID upload', ['booking' => $booking->reference, 'error' => $e->getMessage()]);
            }
        }

        return count($files);
    }
}
