<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;

/**
 * An approved long-stay guest chose Zelle: how much to send, where, and the
 * reference to put in the memo. Editable in Settings, Emails.
 */
class ZelleInstructions extends BookingMail
{
    public function __construct(Booking $booking, public Payment $payment)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording('zelle_instructions', ['{amount}' => $this->money($this->payment->amount)] + $this->zellePlaceholders());

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.zelle_instructions.badge'),
            'heading' => __('emails.bookings.zelle_instructions.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails() + [__('emails.bookings.zelle_instructions.pay_reference') => $this->booking->reference],
            'button' => null,
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
