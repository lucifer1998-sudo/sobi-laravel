<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Checks a reCAPTCHA v3 token with Google. The browser asks for the token the
 * moment the form is sent, so it is never older than a second or two and the
 * two-minute expiry can't catch someone who sat on the page.
 *
 * Use it as the rule for "recaptcha_token" on a public form.
 */
class Recaptcha implements ValidationRule
{
    /**
     * @param  string  $action  The name the form gave the token, e.g. "contact".
     *                          A token made for one form can't be replayed on another.
     */
    public function __construct(private string $action) {}

    public static function isEnabled(): bool
    {
        return filled(config('services.recaptcha.secret_key'));
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::isEnabled()) {
            return;
        }

        if (! is_string($value) || $value === '') {
            $fail(__('messages.recaptcha_failed'));

            return;
        }

        try {
            $response = Http::asForm()->timeout(10)->post('https://www.google.com/recaptcha/api/siteverify', [
                'secret' => config('services.recaptcha.secret_key'),
                'response' => $value,
            ]);
        } catch (\Throwable $error) {
            // Google being unreachable shouldn't stop real people sending a form.
            Log::warning('reCAPTCHA check could not reach Google, letting the request through', ['error' => $error->getMessage()]);

            return;
        }

        $passed = $response->json('success') === true
            && $response->json('action') === $this->action
            && (float) $response->json('score', 0) >= config('services.recaptcha.min_score');

        if (! $passed) {
            Log::info('reCAPTCHA rejected a form', [
                'action' => $this->action,
                'score' => $response->json('score'),
                'errors' => $response->json('error-codes'),
            ]);
            $fail(__('messages.recaptcha_failed'));
        }
    }
}
