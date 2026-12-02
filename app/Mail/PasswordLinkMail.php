<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * A link to the website's set-password page:
 *
 *  - welcome: staff created the account; the link lasts a week.
 *  - reset: the person asked from the forgot-password page; it lasts an hour.
 */
class PasswordLinkMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public const WELCOME = 'welcome';

    public const RESET = 'reset_password';

    public function __construct(public User $user, public string $token, public string $kind)
    {
        // Sent straight away, like the booking emails (see BookingMail).
        $this->onConnection('sync');
    }

    public function envelope(): Envelope
    {
        $adminEmail = config('mail.admin_address');

        return new Envelope(
            subject: __("emails.{$this->kind}.subject"),
            replyTo: $adminEmail ? [new Address($adminEmail, config('app.name'))] : [],
        );
    }

    public function content(): Content
    {
        $query = ['token' => $this->token, 'email' => $this->user->email];
        if ($this->kind === self::RESET) {
            $query['reset'] = 1;
        }

        $locale = app()->getLocale();
        $prefix = $locale === config('app.fallback_locale') ? '' : "/{$locale}";
        $url = rtrim((string) config('services.frontend.url'), '/').$prefix.'/set-password?'.http_build_query($query);

        return new Content(
            view: 'emails.bookings.message',
            with: [
                'badge' => null,
                'heading' => __("emails.{$this->kind}.heading", ['name' => $this->user->name]),
                'paragraphs' => [__("emails.{$this->kind}.body"), __("emails.{$this->kind}.expires")],
                'details' => [__('emails.welcome.email') => $this->user->email],
                'button' => ['url' => $url, 'label' => __("emails.{$this->kind}.button")],
                'footnote' => __("emails.{$this->kind}.footnote"),
            ],
        );
    }
}
