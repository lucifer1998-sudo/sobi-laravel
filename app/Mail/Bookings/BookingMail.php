<?php

namespace App\Mail\Bookings;

use App\Models\Booking;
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

    public function __construct(public Booking $booking) {}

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

    protected function money(int $cents): string
    {
        $symbol = strtoupper($this->booking->currency ?: 'USD') === 'USD' ? '$' : strtoupper($this->booking->currency).' ';

        return $symbol.number_format($cents / 100, $cents % 100 === 0 ? 0 : 2);
    }

    protected function day($date): string
    {
        return $date->copy()->locale(app()->getLocale())->isoFormat('LL');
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
