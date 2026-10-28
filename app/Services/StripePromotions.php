<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

/**
 * Looks up discount codes the client creates as Promotion Codes in the
 * Stripe dashboard. Read only. Kept separate so tests can swap it out.
 */
class StripePromotions
{
    /**
     * The active promotion code with this exact customer-facing code, with its
     * coupon, or null when there is none.
     *
     *
     * @return array{id: string, code: string, coupon: array, expires_at: ?int, max_redemptions: ?int, times_redeemed: int, restrictions: array}|null
     *
     * @throws RuntimeException when Stripe can't be reached, so the guest is
     *                          told to try again rather than that the code is wrong.
     */
    public function find(string $code): ?array
    {
        $secret = config('services.stripe.secret');

        if (! $secret) {
            return null;
        }

        // The library waits up to 80 seconds by default. A guest is waiting on
        // this, and a stalled call once ran past PHP's 30 second limit.
        $httpClient = new CurlClient;
        $httpClient->setConnectTimeout(3);
        $httpClient->setTimeout(8);
        ApiRequestor::setHttpClient($httpClient);

        try {
            $result = (new StripeClient($secret))->promotionCodes->all([
                'code' => $code,
                'active' => true,
                'limit' => 1,
                'expand' => ['data.promotion.coupon'],
            ]);
        } catch (\Throwable $e) {
            Log::warning('Stripe promotion code lookup failed', ['error' => $e->getMessage()]);

            throw new RuntimeException('Stripe could not be reached.', 0, $e);
        }

        $promotion = $result->data[0] ?? null;

        if (! $promotion) {
            return null;
        }

        $promotion = $promotion->toArray();
        // Since Stripe's 2025 API versions the coupon sits under "promotion";
        // older versions had it at the top level.
        $coupon = $promotion['promotion']['coupon'] ?? $promotion['coupon'] ?? [];

        return [
            'id' => $promotion['id'],
            'code' => $promotion['code'],
            'coupon' => is_array($coupon) ? $coupon : [],
            'expires_at' => $promotion['expires_at'] ?? null,
            'max_redemptions' => $promotion['max_redemptions'] ?? null,
            'times_redeemed' => (int) ($promotion['times_redeemed'] ?? 0),
            'restrictions' => $promotion['restrictions'] ?? [],
        ];
    }
}
