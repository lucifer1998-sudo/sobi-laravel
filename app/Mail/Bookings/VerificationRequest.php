<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Setting;

/**
 * Asks the guest for their ID after the first payment. The wording is
 * editable by staff per language (admin, Bookings, Email and rules) and kept
 * general on purpose; the defaults live in lang/{locale}/emails.php.
 */
class VerificationRequest extends BookingMail
{
    public function __construct(Booking $booking, public string $uploadUrl)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $locale = app()->getLocale();
        $custom = Setting::get('verification_email')[$locale] ?? [];

        $subject = trim((string) ($custom['subject'] ?? '')) ?: __('emails.bookings.verification.subject');
        $body = trim((string) ($custom['body'] ?? '')) ?: __('emails.bookings.verification.body');

        $placeholders = [
            '{name}' => $this->booking->guest_name ?: '',
            '{reference}' => $this->booking->reference,
            '{listing}' => $this->booking->property->name,
            '{dates}' => $this->stayDates(),
            '{deadline}' => $this->booking->expires_at->copy()->locale($locale)->isoFormat('LLL'),
            '{hours}' => (string) Setting::get('verification_hours'),
        ];

        return [
            'subject' => strtr($subject, $placeholders),
            'badge' => __('emails.bookings.verification.badge'),
            'heading' => __('emails.bookings.verification.heading'),
            'paragraphs' => array_values(array_filter(array_map('trim', preg_split("/\n\s*\n/", strtr($body, $placeholders))))),
            'details' => [
                __('emails.bookings.reference') => $this->booking->reference,
                __('emails.bookings.listing') => $this->booking->property->name,
                __('emails.bookings.dates') => $this->stayDates(),
            ],
            'button' => ['url' => $this->uploadUrl, 'label' => __('emails.bookings.verification.cta')],
            'footnote' => __('emails.bookings.verification.footnote', ['deadline' => $placeholders['{deadline}']]),
        ];
    }
}
