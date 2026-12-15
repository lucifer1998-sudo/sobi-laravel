<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\Setting;
use App\Support\EditableEmails;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Shared shape of the booking emails. Each one fills in the same template
 * (resources/views/emails/bookings/message.blade.php) through message().
 * Guest emails are sent with ->locale() so they render in the guest's
 * language; staff emails are English.
 */
abstract class BookingMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Booking $booking)
    {
        // Sent straight away rather than left for the queue worker, which
        // only runs once a minute from cron on the shared host and has been
        // unreliable there. Callers still use ->queue(), so this is the one
        // place to change it back.
        $this->onConnection('sync');
    }

    /**
     * @return array{subject: string, badge: ?string, heading: string, paragraphs: array<int, string>, details: array<string, string>, button: ?array{url: string, label: string}, footnote: ?string}
     */
    abstract protected function message(): array;

    public function envelope(): Envelope
    {
        $adminEmail = config('mail.admin_address');

        return new Envelope(
            subject: $this->message()['subject'],
            replyTo: $adminEmail ? [new Address($adminEmail, config('app.name'))] : [],
        );
    }

    public function content(): Content
    {
        $message = $this->message();

        return new Content(
            view: 'emails.bookings.message',
            with: [
                'badge' => $message['badge'] ?? null,
                'heading' => $message['heading'],
                'paragraphs' => $message['paragraphs'] ?? [],
                'details' => $message['details'] ?? [],
                'button' => $message['button'] ?? null,
                'footnote' => $message['footnote'] ?? null,
            ],
        );
    }

    /**
     * The subject and paragraphs of an email staff can reword (see
     * App\Support\EditableEmails): their wording for this language if they
     * saved any, otherwise the default in lang/{locale}/emails.php, with the
     * {placeholders} filled in. Paragraphs are split on blank lines.
     *
     * @param  array<string, string>  $placeholders  added to the stay's own ({name}, {reference}, {listing}, {dates})
     * @return array{subject: string, paragraphs: array<int, string>}
     */
    protected function editableWording(string $key, array $placeholders = []): array
    {
        $email = EditableEmails::find($key);
        $locale = app()->getLocale();
        $custom = Setting::get($email['setting'])[$locale] ?? [];

        $subject = trim((string) ($custom['subject'] ?? '')) ?: __($email['lang'].'.subject');
        $body = trim((string) ($custom['body'] ?? '')) ?: __($email['lang'].'.body');

        $placeholders = [
            '{name}' => $this->booking->guest_name ?: '',
            '{reference}' => $this->booking->reference,
            '{listing}' => $this->booking->property->name,
            '{dates}' => $this->stayDates(),
        ] + $placeholders;

        return [
            'subject' => strtr($subject, $placeholders),
            'paragraphs' => array_values(array_filter(array_map('trim', preg_split("/\n\s*\n/", strtr($body, $placeholders))))),
        ];
    }

    /**
     * The listing's Zelle details, for Zelle emails.
     *
     * @return array<string, string>
     */
    protected function zellePlaceholders(): array
    {
        $zelle = $this->booking->property?->bookingSettings?->zelleAccount() ?? [];

        return [
            '{zelle_recipient}' => $zelle['recipient'] ?? '',
            '{zelle_handle}' => $zelle['handle'] ?? '',
            '{zelle_note}' => $zelle['note'] ?? '',
        ];
    }

    /**
     * The page where the guest pays one of their booking's payments.
     */
    protected function payUrl(Payment $payment): string
    {
        return $this->siteUrl("/bookings/{$this->booking->reference}/pay?payment={$payment->sequence}");
    }

    /**
     * The booking, place and dates, shown under most guest emails.
     */
    protected function stayDetails(): array
    {
        return [
            __('emails.bookings.reference') => $this->booking->reference,
            __('emails.bookings.listing') => $this->booking->property->name,
            __('emails.bookings.dates') => $this->stayDates(),
        ];
    }

    protected function money(int $cents): string
    {
        $symbol = strtoupper($this->booking->currency ?: 'USD') === 'USD' ? '$' : strtoupper($this->booking->currency).' ';

        return $symbol.number_format($cents / 100, $cents % 100 === 0 ? 0 : 2);
    }

    /**
     * Month first in every language, the US way: "March 4, 2027", "marzo 4, 2027".
     */
    protected function day($date): string
    {
        return $date->copy()->locale(app()->getLocale())->isoFormat('MMMM D, YYYY');
    }

    /** The same, with the time as the language writes it (8:30 PM, 20:30). */
    protected function dayAndTime($date): string
    {
        return $date->copy()->locale(app()->getLocale())->isoFormat('MMMM D, YYYY LT');
    }

    protected function stayDates(): string
    {
        return $this->day($this->booking->check_in).' - '.$this->day($this->booking->check_out);
    }

    /**
     * A page on the website, in the language this email is written in.
     */
    protected function siteUrl(string $path): string
    {
        $locale = app()->getLocale();
        $prefix = $locale === config('app.fallback_locale') ? '' : "/{$locale}";

        return rtrim((string) config('services.frontend.url'), '/').$prefix.$path;
    }

    protected function adminUrl(): string
    {
        return rtrim((string) config('services.frontend.url'), '/')."/a/bookings/{$this->booking->id}";
    }
}
