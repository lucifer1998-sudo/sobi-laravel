<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;

/**
 * A scheduled installment or month's rent was declined. There is no
 * self-service card update yet, so the guest is asked to get in touch.
 */
class ScheduledPaymentFailed extends BookingMail
{
    public function __construct(Booking $booking, public Payment $payment)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        return [
            'subject' => __('emails.bookings.payment_failed.subject', ['reference' => $this->booking->reference]),
            'badge' => __('emails.bookings.payment_failed.badge'),
            'heading' => __('emails.bookings.payment_failed.heading'),
            'paragraphs' => [
                __('emails.bookings.payment_failed.body', ['amount' => $this->money($this->payment->amount)]),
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
