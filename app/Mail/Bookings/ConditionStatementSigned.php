<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Services\ConditionStatements;
use Illuminate\Mail\Mailables\Attachment;

/**
 * The countersigned condition statement, as a PDF. The guest's copy is
 * editable in Settings, Emails; staff get theirs in plain English.
 */
class ConditionStatementSigned extends BookingMail
{
    public function __construct(Booking $booking, public string $pdfPath, public bool $forStaff = false)
    {
        parent::__construct($booking);
    }

    protected function message(): array
    {
        if ($this->forStaff) {
            return [
                'subject' => "Condition statement signed: {$this->booking->reference}",
                'badge' => 'Signed',
                'heading' => 'Condition statement signed',
                'paragraphs' => ['The condition statement is countersigned and the guest has been sent their copy. It is attached for your records.'],
                'details' => $this->stayDetails(),
                'button' => ['url' => $this->adminUrl(), 'label' => 'Open the booking'],
                'footnote' => null,
            ];
        }

        $wording = $this->editableWording('condition_statement_signed');

        return [
            'subject' => $wording['subject'],
            'badge' => __('emails.bookings.condition_statement_signed.badge'),
            'heading' => __('emails.bookings.condition_statement_signed.heading'),
            'paragraphs' => $wording['paragraphs'],
            'details' => $this->stayDetails(),
            'button' => null,
            'footnote' => __('emails.bookings.reply_for_help'),
        ];
    }

    public function attachments(): array
    {
        return [
            Attachment::fromStorageDisk(ConditionStatements::DISK, $this->pdfPath)
                ->as("condition-statement-{$this->booking->reference}.pdf")
                ->withMime('application/pdf'),
        ];
    }
}
