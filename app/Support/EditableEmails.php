<?php

namespace App\Support;

/**
 * The emails staff can reword from Settings. Each keeps its wording per
 * language in one setting; a blank subject or body falls back to the default
 * in lang/{locale}/emails.php. Adding an email here (and making its Mailable
 * read the same setting) is all the settings screens need.
 */
class EditableEmails
{
    public const LOCALES = ['en', 'es', 'fr'];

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
                'default_subject' => 'emails.bookings.verification.subject',
                'default_body' => 'emails.bookings.verification.body',
                'placeholders' => [
                    '{name}' => 'Guest name',
                    '{reference}' => 'Booking reference',
                    '{listing}' => 'Listing name',
                    '{dates}' => 'Stay dates',
                    '{deadline}' => 'Deadline to upload',
                    '{hours}' => 'Hours to verify',
                ],
            ],
        ];
    }

    public static function find(string $key): ?array
    {
        return self::all()[$key] ?? null;
    }
}
