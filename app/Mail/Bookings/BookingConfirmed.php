<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;

/**
 * An approved long-stay guest's move-in payment went through: the stay is
 * booked. Editable in Settings, Emails.
 */
class BookingConfirmed extends BookingMail
{
    public function __construct(Booking $booking, public Payment $payment)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording('booking_confirmed', ['{amount}' => $this->money($this->payment->amount)]);

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.booking_confirmed.badge'),
            'heading' => __('emails.bookings.booking_confirmed.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->siteUrl("/bookings?booking={$this->booking->reference}"), 'label' => __('emails.bookings.booking_confirmed.cta')],
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
