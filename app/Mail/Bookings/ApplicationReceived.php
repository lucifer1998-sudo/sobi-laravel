<?php

namespace App\Mail\Bookings;

use App\Models\Booking;

/**
 * A long-stay guest applied (nothing charged): what happens next, and a
 * button to the rental application. Editable in Settings, Emails.
 */
class ApplicationReceived extends BookingMail
{
    public function __construct(Booking $booking, public string $applicationUrl)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording('application_received');

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.application_received.badge'),
            'heading' => __('emails.bookings.application_received.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->applicationUrl, 'label' => __('emails.bookings.application_received.cta')],
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
