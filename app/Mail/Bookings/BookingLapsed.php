<?php

namespace App\Mail\Bookings;

/**
 * The guest didn't send their ID within the window, so the booking was
 * cancelled. Staff refund it (less the non-refundable part) in Stripe.
 */
class BookingLapsed extends BookingMail
{
    protected function message(): array
    {
        return [
            'subject' => __('emails.bookings.lapsed.subject', ['reference' => $this->booking->reference]),
            'badge' => __('emails.bookings.lapsed.badge'),
            'heading' => __('emails.bookings.lapsed.heading'),
            'paragraphs' => [
                __('emails.bookings.lapsed.body'),
                __('emails.bookings.lapsed.refund', ['amount' => $this->money((int) $this->booking->refund_due)]),
            ],
            'details' => [
                __('emails.bookings.reference') => $this->booking->reference,
                __('emails.bookings.listing') => $this->booking->property->name,
                __('emails.bookings.dates') => $this->stayDates(),
            ],
            'button' => null,
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
