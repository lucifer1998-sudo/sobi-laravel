<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Throwable;

/**
 * Turns what Stripe says into a short code. The website has the words for
 * each one in every language (messages/*.json, "paymentErrors" and
 * "booking.discountErrors").
 */
class StripeErrors
{
    /**
     * Why Stripe turned a discount code down, or null when the error is about
     * something else. Stripe gives these no error code, only a sentence.
     */
    public static function discountProblem(Throwable $error): ?string
    {
        if (! $error instanceof InvalidRequestException) {
            return null;
        }

        $message = strtolower($error->getMessage());
        if (! str_contains($message, 'promotion code') && ! str_contains($message, 'coupon')) {
            return null;
        }

        return match (true) {
            str_contains($message, 'prior transactions') => 'first_booking_only',
            str_contains($message, 'use with this customer') => 'not_for_you',
            str_contains($message, 'used up') => 'used_up',
            str_contains($message, 'expired') => 'expired',
            str_contains($message, 'inactive') => 'inactive',
            default => 'not_applicable',
        };
    }

    /**
     * Stripe's own reason ("insufficient_funds", "expired_card"), or
     * $fallback when it isn't one a guest can do something about.
     */
    public static function paymentCode(Throwable $error, string $fallback): string
    {
        if ($error instanceof ApiConnectionException || $error instanceof RateLimitException) {
            return 'stripe_unreachable';
        }

        if ($error instanceof ApiErrorException) {
            return $error->getError()?->decline_code ?: $error->getStripeCode() ?: $fallback;
        }

        return $fallback;
    }

    public static function exception(string $code, int $status = 422): ValidationException
    {
        return ValidationException::withMessages(['payment_code' => [$code]])->status($status);
    }
}
