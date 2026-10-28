<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;

/**
 * Tells staff a booking needs them: ID documents to review, a refund to make
 * in Stripe, or a scheduled payment that failed. English, like the other
 * staff notifications.
 */
class StaffBookingAlert extends BookingMail
{
    public const VERIFICATION_SUBMITTED = 'verification_submitted';

    public const REFUND_DUE = 'refund_due';

    public const PAYMENT_FAILED = 'payment_failed';

    public function __construct(Booking $booking, public string $kind, public ?Payment $payment = null)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $booking = $this->booking;
        $details = [
            'Booking' => $booking->reference,
            'Guest' => trim(($booking->guest_name ?? '').' '.($booking->guest_email ? "({$booking->guest_email})" : '')),
            'Listing' => $booking->property->name,
            'Dates' => $this->stayDates(),
        ];

        [$subject, $heading, $paragraph] = match ($this->kind) {
            self::VERIFICATION_SUBMITTED => [
                "ID documents to review: {$booking->reference}",
                'ID documents received',
                'The guest has uploaded their ID. Review it and mark the booking verified.',
            ],
            self::REFUND_DUE => [
                "Refund due: {$booking->reference}",
                'Refund due',
                'The guest did not verify their ID in time, so the booking was cancelled and the dates freed. '
                    ."Refund {$this->money((int) $booking->refund_due)} in the Stripe dashboard (paid {$this->money($booking->amountPaid())}, less the non-refundable part and Stripe's fees), then mark it refunded in Sobi.",
            ],
            self::PAYMENT_FAILED => [
                "Payment failed: {$booking->reference}",
                'A scheduled payment failed',
                "The {$this->money((int) $this->payment?->amount)} payment due ".($this->payment?->due_date ? $this->day($this->payment->due_date) : 'today')
                    .' was declined: '.($this->payment?->failure_message ?: 'no reason given').'. The guest has been told.',
            ],
        };

        return [
            'subject' => $subject,
            'badge' => 'Action needed',
            'heading' => $heading,
            'paragraphs' => [$paragraph],
            'details' => $details,
            'button' => ['url' => $this->adminUrl(), 'label' => 'Open the booking'],
            'footnote' => null,
        ];
    }
}
