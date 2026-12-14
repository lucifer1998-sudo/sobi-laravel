<?php

namespace App\Support;

/**
 * The emails staff can reword from Settings. Each keeps its wording per
 * language in one setting; a blank subject or body falls back to the default
 * in lang/{locale}/emails.php. Adding an email here (and having its Mailable
 * call BookingMail::editableWording with the same key) is all the settings
 * screens need.
 */
class EditableEmails
{
    public const LOCALES = ['en', 'es', 'fr'];

    private const STAY = [
        '{name}' => 'Guest name',
        '{reference}' => 'Booking reference',
        '{listing}' => 'Listing name',
        '{dates}' => 'Stay dates',
    ];

    private const ZELLE = [
        '{zelle_recipient}' => 'Zelle recipient name',
        '{zelle_handle}' => 'Zelle email or phone',
        '{zelle_note}' => 'Zelle note (Settings, Payments)',
    ];

    private const PAYMENT = [
        '{amount}' => 'Amount due',
        '{due_date}' => 'Due date',
    ];

    /**
     * Shown in the editor's preview, so the wording reads with real-looking values.
     */
    public const SAMPLE = [
        '{name}' => 'Ana Silva',
        '{reference}' => 'SOBI-7K2QXM',
        '{listing}' => '437 Chelsea St',
        '{dates}' => '1 Dec 2026 - 31 Mar 2027',
        '{deadline}' => '13 Nov 2026, 14:00',
        '{amount}' => '$2,450',
        '{due_date}' => '1 Jan 2027',
        '{check_in}' => '1 Dec 2026',
        '{zelle_recipient}' => 'Sobi Rentals LLC',
        '{zelle_handle}' => 'pay@sobirentals.com',
        '{zelle_note}' => 'Payments sent after 5 pm arrive the next business day.',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            'verification' => [
                'name' => 'ID verification',
                'description' => 'Asks the guest to upload a photo of their ID, with a button that opens the upload page.',
                'recipient' => 'Guest',
                'sent_when' => 'Right after the first payment of a website booking, and again if staff resend it.',
                'setting' => 'verification_email',
                'lang' => 'emails.bookings.verification',
                'placeholders' => self::STAY + [
                    '{deadline}' => 'Deadline to upload',
                    '{hours}' => 'Hours to verify',
                ],
            ],
            'application_received' => [
                'name' => 'Long stay: application received',
                'description' => 'Thanks the guest for applying, says nothing is charged until they are approved, and asks for the rental application with their ID (button to the application).',
                'recipient' => 'Guest',
                'sent_when' => 'Right after the guest presses Reserve on a stay of 30 nights or more.',
                'setting' => 'application_received_email',
                'lang' => 'emails.bookings.application_received',
                'placeholders' => self::STAY,
            ],
            'application_approved' => [
                'name' => 'Long stay: approved, complete your booking',
                'description' => 'Tells the guest their application is approved, with a button to pay the move-in payment before the approval runs out.',
                'recipient' => 'Guest',
                'sent_when' => 'When staff approve an application.',
                'setting' => 'application_approved_email',
                'lang' => 'emails.bookings.application_approved',
                'placeholders' => self::STAY + ['{amount}' => 'Move-in payment', '{deadline}' => 'Pay by'],
            ],
            'booking_confirmed' => [
                'name' => 'Long stay: booked',
                'description' => 'Tells the guest the move-in payment went through and the stay is booked.',
                'recipient' => 'Guest',
                'sent_when' => 'When an approved guest\'s move-in payment is paid, automatically or by them.',
                'setting' => 'booking_confirmed_email',
                'lang' => 'emails.bookings.booking_confirmed',
                'placeholders' => self::STAY + ['{amount}' => 'Amount paid'],
            ],
            'zelle_instructions' => [
                'name' => 'Long stay: pay by Zelle',
                'description' => 'How to send the move-in payment by Zelle, with the business\'s Zelle details (Settings, Payments) and the booking reference for the memo.',
                'recipient' => 'Guest',
                'sent_when' => 'When an approved guest chooses to pay by Zelle (stays of 60 nights or more).',
                'setting' => 'zelle_instructions_email',
                'lang' => 'emails.bookings.zelle_instructions',
                'placeholders' => self::STAY + ['{amount}' => 'Amount to send'] + self::ZELLE,
            ],
            'zelle_rent_due' => [
                'name' => 'Rent reminder, paying by Zelle',
                'description' => 'For guests paying their rent by Zelle: the amount, the due date and where to send it. Sent instead of the two card reminders.',
                'recipient' => 'Guest',
                'sent_when' => '7 days and 3 days before each month\'s rent is due.',
                'setting' => 'zelle_rent_due_email',
                'lang' => 'emails.bookings.zelle_rent_due',
                'placeholders' => self::STAY + self::PAYMENT + self::ZELLE,
            ],
            'condition_statement' => [
                'name' => 'Long stay: condition statement',
                'description' => 'Asks the guest to go through the apartment\'s condition statement, with a button to the form.',
                'recipient' => 'Guest',
                'sent_when' => 'The day before check-in of a booked stay of 30 nights or more.',
                'setting' => 'condition_statement_email',
                'lang' => 'emails.bookings.condition_statement',
                'placeholders' => self::STAY + ['{check_in}' => 'Check-in date'],
            ],
            'condition_statement_signed' => [
                'name' => 'Long stay: signed condition statement',
                'description' => 'Sends the guest the condition statement staff countersigned, as a PDF.',
                'recipient' => 'Guest',
                'sent_when' => 'When staff countersign the statement.',
                'setting' => 'condition_statement_signed_email',
                'lang' => 'emails.bookings.condition_statement_signed',
                'placeholders' => self::STAY,
            ],
            'review_request' => [
                'name' => 'Review request',
                'description' => 'Asks the guest how their stay was, with a button to leave a review in My Bookings.',
                'recipient' => 'Guest',
                'sent_when' => '1 hour after the check-out time of a stay booked through Sobi.',
                'setting' => 'review_request_email',
                'lang' => 'emails.bookings.review_request',
                'placeholders' => self::STAY,
            ],
            'review_reminder' => [
                'name' => 'Review reminder',
                'description' => 'Reminds the guest they can still review their stay, with a button to leave a review in My Bookings.',
                'recipient' => 'Guest',
                'sent_when' => '24 hours after the check-out time, if the guest hasn\'t reviewed yet.',
                'setting' => 'review_reminder_email',
                'lang' => 'emails.bookings.review_reminder',
                'placeholders' => self::STAY,
            ],
            'review_final' => [
                'name' => 'Review, last reminder',
                'description' => 'The last reminder to review the stay. No more review emails go out after it.',
                'recipient' => 'Guest',
                'sent_when' => '72 hours after the check-out time, if the guest hasn\'t reviewed yet.',
                'setting' => 'review_final_email',
                'lang' => 'emails.bookings.review_final',
                'placeholders' => self::STAY,
            ],
            'lapsed' => [
                'name' => 'Booking cancelled, ID not verified',
                'description' => 'Tells the guest their booking was cancelled because the ID wasn\'t verified in time, and how much will be refunded.',
                'recipient' => 'Guest',
                'sent_when' => 'When the verification window closes without a verified ID.',
                'setting' => 'lapsed_email',
                'lang' => 'emails.bookings.lapsed',
                'placeholders' => self::STAY + ['{amount}' => 'Refund amount'],
            ],
            'payment_failed' => [
                'name' => 'Scheduled payment failed',
                'description' => 'Tells the guest a later payment (instalment or month\'s rent) was declined on its due date.',
                'recipient' => 'Guest',
                'sent_when' => 'On the due date, when charging the saved card or account fails.',
                'setting' => 'payment_failed_email',
                'lang' => 'emails.bookings.payment_failed',
                'placeholders' => self::STAY + self::PAYMENT,
            ],
            'rent_week' => [
                'name' => 'Rent reminder, a week before',
                'description' => 'Reminds a long-stay guest that a month\'s rent is coming up and will be charged automatically.',
                'recipient' => 'Guest',
                'sent_when' => '7 days before each month\'s rent is due.',
                'setting' => 'rent_week_email',
                'lang' => 'emails.bookings.rent_week',
                'placeholders' => self::STAY + self::PAYMENT,
            ],
            'rent_days' => [
                'name' => 'Rent reminder, 3 days before',
                'description' => 'A second reminder that a month\'s rent is about to be charged.',
                'recipient' => 'Guest',
                'sent_when' => '3 days before each month\'s rent is due.',
                'setting' => 'rent_days_email',
                'lang' => 'emails.bookings.rent_days',
                'placeholders' => self::STAY + self::PAYMENT,
            ],
            'rent_overdue' => [
                'name' => 'Rent overdue',
                'description' => 'Tells the guest the rent is still unpaid after a second attempt and the reservation may be cancelled. Staff are told too.',
                'recipient' => 'Guest',
                'sent_when' => 'On day 3 (the due date being day 1, so Jan 3 for rent due Jan 1), when the retried charge fails.',
                'setting' => 'rent_overdue_email',
                'lang' => 'emails.bookings.rent_overdue',
                'placeholders' => self::STAY + self::PAYMENT,
            ],
            'rent_final' => [
                'name' => 'Rent final notice',
                'description' => 'Asks the guest to get in touch or pay, otherwise the reservation will be cancelled. Staff are told too and decide what happens next.',
                'recipient' => 'Guest',
                'sent_when' => 'On day 5 (Jan 5 for rent due Jan 1), when the third charge fails.',
                'setting' => 'rent_final_email',
                'lang' => 'emails.bookings.rent_final',
                'placeholders' => self::STAY + self::PAYMENT,
            ],
        ];
    }

    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
