<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;

/**
 * A scheduled installment or month's rent was declined on its due date, or a
 * bank debit (ACH) was returned. The button opens a page where the guest pays
 * it another way. The wording is editable in Settings, Emails.
 */
class ScheduledPaymentFailed extends BookingMail
{
    public function __construct(Booking $booking, public Payment $payment)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording('payment_failed', [
            '{amount}' => $this->money($this->payment->amount),
            // A first payment has no due date: it was due when the stay was booked.
            '{due_date}' => $this->day($this->payment->due_date ?? $this->payment->created_at),
        ]);

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.payment_failed.badge'),
            'heading' => __('emails.bookings.payment_failed.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->payUrl($this->payment), 'label' => __('emails.bookings.pay_now')],
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
