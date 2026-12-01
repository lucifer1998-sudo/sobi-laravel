<?php

namespace App\Mail\Bookings;

use App\Models\Booking;

/**
 * The day before a long stay's check-in: please go through the condition
 * statement. Editable in Settings, Emails.
 */
class ConditionStatementRequest extends BookingMail
{
    public function __construct(Booking $booking, public string $formUrl)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording('condition_statement', ['{check_in}' => $this->day($this->booking->check_in)]);

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.condition_statement.badge'),
            'heading' => __('emails.bookings.condition_statement.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->formUrl, 'label' => __('emails.bookings.condition_statement.cta')],
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
