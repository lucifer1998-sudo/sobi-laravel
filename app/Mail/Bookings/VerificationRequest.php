<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Setting;

/**
 * Asks the guest for their ID after the first payment. The wording is
 * editable by staff per language (Settings, Emails) and kept general on
 * purpose; the defaults live in lang/{locale}/emails.php.
 */
class VerificationRequest extends BookingMail
{
    public function __construct(Booking $booking, public string $uploadUrl)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $deadline = $this->booking->expires_at->copy()->locale(app()->getLocale())->isoFormat('LLL');
        $wording = $this->editableWording('verification', [
            '{deadline}' => $deadline,
            '{hours}' => (string) Setting::get('verification_hours'),
        ]);

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.verification.badge'),
            'heading' => __('emails.bookings.verification.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->uploadUrl, 'label' => __('emails.bookings.verification.cta')],
            'footnote' => __('emails.bookings.verification.footnote', ['deadline' => $deadline]),
        ];
    }
}
