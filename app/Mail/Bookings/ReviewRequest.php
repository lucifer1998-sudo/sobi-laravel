<?php

namespace App\Mail\Bookings;

/**
 * 24 hours after check-out: how was the stay? The button opens the review in
 * My Bookings. Editable in Settings, Emails.
 */
class ReviewRequest extends BookingMail
{
    protected function message(): array
    {
        $wording = $this->editableWording('review_request');

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.review_request.badge'),
            'heading' => __('emails.bookings.review_request.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => ['url' => $this->siteUrl("/bookings?booking={$this->booking->reference}&review=1"), 'label' => __('emails.bookings.review_request.cta')],
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
