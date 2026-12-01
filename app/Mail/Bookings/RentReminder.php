<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;

/**
 * The emails around a long stay's month's rent: a week and three days before
 * it is due, then after the retried charges fail on day 3 and day 5. Each
 * stage is its own editable email (Settings, Emails).
 */
class RentReminder extends BookingMail
{
    public const WEEK = 'rent_week';

    public const DAYS = 'rent_days';

    public const OVERDUE = 'rent_overdue';

    public const FINAL = 'rent_final';

    // Instead of the two card reminders, for a guest paying rent by Zelle.
    public const ZELLE_DUE = 'zelle_rent_due';

    public function __construct(Booking $booking, public Payment $payment, public string $stage)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $wording = $this->editableWording($this->stage, [
            '{amount}' => $this->money($this->payment->amount),
            '{due_date}' => $this->day($this->payment->due_date),
        ] + $this->zellePlaceholders());
        $overdue = in_array($this->stage, [self::OVERDUE, self::FINAL], true);

        return [
            'subject' => $wording['subject'],
            'badge' => __("emails.bookings.{$this->stage}.badge"),
            'heading' => __("emails.bookings.{$this->stage}.heading"),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => $overdue ? ['url' => $this->payUrl($this->payment), 'label' => __('emails.bookings.pay_now')] : null,
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }
}
