<?php

namespace App\Mail\Bookings;

/**
 * The guest didn't send their ID within the window, so the booking was
 * cancelled. Staff refund it (less the non-refundable part and Stripe's
 * fees) in Stripe. The wording is editable in Settings, Emails.
 */
class BookingLapsed extends BookingMail
{
    protected function message(): array
    {
        $wording = $this->editableWording('lapsed', ['{amount}' => $this->money((int) $this->booking->refund_due)]);

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.lapsed.badge'),
            'heading' => __('emails.bookings.lapsed.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => null,
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
