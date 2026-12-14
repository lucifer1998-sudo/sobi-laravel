<?php

namespace App\Mail\Bookings;

use App\Models\Booking;

/**
 * How was the stay? The request an hour after check-out, a reminder at 24
 * hours and a last one at 72 hours ($key: review_request, review_reminder,
 * review_final; see App\Services\Reviews::EMAILS). The button opens the
 * review in My Bookings. Each is editable in Settings, Emails.
 */
class ReviewRequest extends BookingMail
{
    public function __construct(Booking $booking, public string $key = 'review_request')
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording($this->key);

        return [
            'subject' => $wording['subject'],
            'badge' => __("emails.bookings.{$this->key}.badge"),
            'heading' => __("emails.bookings.{$this->key}.heading"),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->siteUrl("/bookings?booking={$this->booking->reference}&review=1"), 'label' => __("emails.bookings.{$this->key}.cta")],
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
