<?php

namespace App\Services;

use App\Models\Booking;
use Illuminate\Support\Facades\URL;

/**
 * The rental application link for a long stay. It opens the usual application
 * wizard with the guest's details and dates filled in, and the application it
 * sends is joined to the booking.
 */
class BookingApplication
{
    /**
     * The signature covers the API route the wizard talks to, the same way the
     * ID upload link works. It lasts until the stay ends, so the guest can still
     * send it if staff chase them late.
     */
    public function applyUrl(Booking $booking): string
    {
        $signedApiUrl = URL::temporarySignedRoute(
            'bookings.application',
            $booking->check_out->copy()->endOfDay(),
            ['reference' => $booking->reference]
        );

        $query = parse_url($signedApiUrl, PHP_URL_QUERY);
        $locale = $booking->guest_locale ?: 'en';
        $prefix = $locale === config('app.fallback_locale') ? '' : "/{$locale}";

        return rtrim((string) config('services.frontend.url'), '/').$prefix
            ."/rental-application/apply?booking={$booking->reference}&{$query}";
    }
}
