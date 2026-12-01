<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;

/**
 * Staff approved a long-stay application and the saved card couldn't be
 * charged, so the guest pays the move-in payment themselves before the
 * approval runs out. Editable in Settings, Emails.
 */
class ApplicationApproved extends BookingMail
{
    public function __construct(Booking $booking, public Payment $payment)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording('application_approved', [
            '{amount}' => $this->money($this->payment->amount),
            '{deadline}' => $this->booking->approval_expires_at->copy()->locale(app()->getLocale())->isoFormat('LLL'),
        ]);

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.application_approved.badge'),
            'heading' => __('emails.bookings.application_approved.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->siteUrl("/bookings/{$this->booking->reference}/pay"), 'label' => __('emails.bookings.application_approved.cta')],
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
