<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\PropertyReview;

/**
 * Tells staff a booking needs them: ID documents to review, a refund to make
 * in Stripe, or a scheduled payment that failed. A new guest review is sent
 * here too, as news rather than a task. English, like the other staff
 * notifications.
 */
class StaffBookingAlert extends BookingMail
{
    public const VERIFICATION_SUBMITTED = 'verification_submitted';

    public const REFUND_DUE = 'refund_due';

    public const PAYMENT_FAILED = 'payment_failed';

    public const NEW_APPLICANT = 'new_applicant';

    public const MOVE_IN_PAID = 'move_in_paid';

    public const DATES_TAKEN = 'dates_taken';

    public const ZELLE_PENDING = 'zelle_pending';

    public const ZELLE_SENT = 'zelle_sent';

    public const STATEMENT_SUBMITTED = 'statement_submitted';

    public const REVIEW_POSTED = 'review_posted';

    public function __construct(Booking $booking, public string $kind, public ?Payment $payment = null, public ?PropertyReview $review = null)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        $booking = $this->booking;
        if ($this->kind === self::REVIEW_POSTED) {
            return $this->reviewMessage();
        }

        $details = [
            'Booking' => $booking->reference,
            'Guest' => trim(($booking->guest_name ?? '').' '.($booking->guest_email ? "({$booking->guest_email})" : '')),
            'Listing' => $booking->property->name,
            'Dates' => $this->stayDates(),
        ];

        [$subject, $heading, $paragraph] = match ($this->kind) {
            self::NEW_APPLICANT => [
                "New applicant: {$booking->reference}",
                'New long-stay applicant',
                "The guest paid the {$this->money((int) $this->payment?->amount)} application fee. Review their rental application and ID, then approve or reject them. The dates stay open until an approved candidate pays.",
            ],
            self::STATEMENT_SUBMITTED => [
                "Condition statement to countersign: {$booking->reference}",
                'The guest sent the condition statement',
                'Review the rooms the guest flagged and their photos, then countersign it. The signed PDF goes to the guest.',
            ],
            self::ZELLE_PENDING => [
                "Zelle payment to check: {$booking->reference}",
                'An approved guest is paying by Zelle',
                "The guest chose to send the {$this->money((int) $this->payment?->amount)} move-in payment by Zelle, with {$booking->reference} in the memo. When it arrives, mark it paid on the booking. The stay is booked then, if the dates are still free.",
            ],
            self::ZELLE_SENT => [
                "Guest says Zelle is sent: {$booking->reference}",
                'The guest says they sent the Zelle payment',
                "Check the bank for {$this->money((int) $this->payment?->amount)} with {$booking->reference} in the memo. When it's there, mark the move-in payment paid on the booking. The stay is booked then, if the dates are still free.",
            ],
            self::MOVE_IN_PAID => [
                "Booked: {$booking->reference}",
                'An approved candidate paid',
                "The {$this->money((int) $this->payment?->amount)} move-in payment went through, so the stay is booked and sent to Hospitable. Any other candidates for these dates are closed."
                    .($this->switchedFromZelle() ? ' The guest had chosen Zelle but paid another way instead, so no Zelle transfer is coming.' : ''),
            ],
            self::DATES_TAKEN => [
                "Refund due: {$booking->reference}",
                'Paid for dates someone else got first',
                "The guest paid the {$this->money((int) $this->payment?->amount)} move-in payment, but the dates were booked by someone else at the same moment. Refund {$this->money((int) $booking->refund_due)} in the Stripe dashboard, then mark it refunded in Sobi.",
            ],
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
                    .' was declined: '.($this->payment?->failure_message ?: 'no reason given').'. The guest has been told.'
                    .$this->retryNote(),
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

    /**
     * The review in full, private note included, with a link to the listing's
     * Testimonials where staff can reply or remove it.
     */
    private function reviewMessage(): array
    {
        $booking = $this->booking;
        $review = $this->review;
        $details = [
            'Booking' => $booking->reference,
            'Guest' => trim(($booking->guest_name ?? '').' '.($booking->guest_email ? "({$booking->guest_email})" : '')),
            'Listing' => $booking->property->name,
            'Dates' => $this->stayDates(),
            'Rating' => "{$review->rating} out of 5",
            'Review' => (string) $review->comment,
        ];
        if (trim((string) $review->private_feedback) !== '') {
            $details['Private note'] = $review->private_feedback;
        }

        return [
            'subject' => "New review ({$review->rating}/5): {$booking->property->name}",
            'badge' => 'New review',
            'heading' => 'A guest reviewed their stay',
            'paragraphs' => ['It is already live on the listing. You can reply to it publicly, or remove it, from the listing\'s Testimonials.'],
            'details' => $details,
            'button' => [
                'url' => rtrim((string) config('services.frontend.url'), '/')."/a/listings/{$booking->property_id}/edit/testimonials",
                'label' => 'Open Testimonials',
            ],
            'footnote' => null,
        ];
    }

    /**
     * Monthly rent is tried three times; staff hear what happens next.
     */
    private function switchedFromZelle(): bool
    {
        return $this->payment?->zelle_chosen_at !== null && $this->booking->payment_method_type !== 'zelle';
    }

    private function retryNote(): string
    {
        if ($this->payment?->kind !== Payment::KIND_RENT) {
            return '';
        }

        $retries = count(Payment::RENT_RETRY_DAYS);
        if ($this->payment->attempts > $retries) {
            return ' That was the last automatic attempt. Decide whether to cancel the reservation.';
        }

        $nextTry = $this->payment->due_date->copy()->addDays(Payment::RENT_RETRY_DAYS[$this->payment->attempts - 1]);

        return " Sobi will try again on {$this->day($nextTry)} (attempt {$this->payment->attempts} of ".($retries + 1).' failed).';
    }
}
