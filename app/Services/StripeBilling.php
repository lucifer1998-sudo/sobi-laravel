<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\CurlClient;
use Stripe\StripeClient;

/**
 * Every call Sobi makes to Stripe for bookings: customers, saved cards and
 * the invoices that carry each payment. Card details never touch Sobi; the
 * browser hands them to Stripe and Sobi only sees payment method ids.
 */
class StripeBilling
{
    private ?StripeClient $client = null;

    protected function stripe(): StripeClient
    {
        if ($this->client) {
            return $this->client;
        }

        $secret = config('services.stripe.secret');
        if (! $secret) {
            throw new RuntimeException('Stripe is not configured.');
        }

        // A guest is waiting on these calls; the library would wait 80 seconds.
        $httpClient = new CurlClient;
        $httpClient->setConnectTimeout(5);
        $httpClient->setTimeout(20);
        ApiRequestor::setHttpClient($httpClient);

        return $this->client = new StripeClient($secret);
    }

    /**
     * The guest's Stripe customer, created on their first payment.
     */
    public function customerId(User $user): string
    {
        if ($user->stripe_customer_id) {
            return $user->stripe_customer_id;
        }

        $customer = $this->stripe()->customers->create([
            'email' => $user->email,
            'name' => $user->name,
            'phone' => $user->phone,
            'metadata' => ['sobi_user_id' => (string) $user->id],
        ]);

        $user->forceFill(['stripe_customer_id' => $customer->id])->save();

        return $customer->id;
    }

    /**
     * Saved cards, newest first.
     *
     * @return array<int, array{id: string, brand: string, last4: string, exp_month: int, exp_year: int}>
     */
    public function cards(User $user): array
    {
        if (! $user->stripe_customer_id) {
            return [];
        }

        $methods = $this->stripe()->customers->allPaymentMethods($user->stripe_customer_id, ['type' => 'card', 'limit' => 20]);

        $cards = [];
        foreach ($methods->data as $method) {
            $cards[] = [
                'id' => $method->id,
                'brand' => $method->card->brand,
                'last4' => $method->card->last4,
                'exp_month' => $method->card->exp_month,
                'exp_year' => $method->card->exp_year,
            ];
        }

        return $cards;
    }

    /**
     * Saves a card the browser turned into a payment method with Stripe's
     * card form, by confirming a SetupIntent with it on the server.
     * "off_session" lets later installments and monthly rent be charged
     * without the guest present.
     *
     * Stripe's card form is limited to cards in the browser, and a form set
     * up that way can't confirm an intent itself, hence this server step.
     * A "requires_action" status means the bank wants 3D Secure; the browser
     * finishes it with the client secret.
     *
     * @return array{status: string, client_secret: ?string}
     */
    public function saveCard(User $user, string $paymentMethodId): array
    {
        $intent = $this->stripe()->setupIntents->create([
            'customer' => $this->customerId($user),
            'payment_method' => $paymentMethodId,
            'usage' => 'off_session',
            'confirm' => true,
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
            'metadata' => ['sobi_user_id' => (string) $user->id],
        ]);

        return [
            'status' => $intent->status,
            'client_secret' => $intent->status === 'requires_action' ? $intent->client_secret : null,
        ];
    }

    public function ownsCard(User $user, string $paymentMethodId): bool
    {
        if (! $user->stripe_customer_id) {
            return false;
        }

        try {
            $method = $this->stripe()->paymentMethods->retrieve($paymentMethodId);
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            return false;
        }

        return $method->customer === $user->stripe_customer_id;
    }

    public function removeCard(string $paymentMethodId): void
    {
        $this->stripe()->paymentMethods->detach($paymentMethodId);
    }

    /**
     * Builds, finalizes and returns the invoice for one payment of a booking.
     * The promotion code goes on the first invoice, and on every later one when
     * it is a percentage, matching how the quote priced it. The deposit is
     * marked not discountable, so Stripe never takes money off it.
     *
     * Returns the invoice id and the client secret the browser confirms the
     * payment with (3D Secure happens there).
     *
     * @return array{invoice_id: string, client_secret: ?string, status: string}
     */
    public function invoiceFor(Booking $booking, Payment $payment, bool $applyDiscount): array
    {
        $stripe = $this->stripe();
        $customerId = $booking->user->stripe_customer_id;

        $params = [
            'customer' => $customerId,
            'collection_method' => 'charge_automatically',
            'auto_advance' => false,
            'currency' => strtolower($booking->currency ?: 'USD'),
            'default_payment_method' => $booking->stripe_payment_method_id,
            'description' => "Sobi booking {$booking->reference}",
            'metadata' => [
                'sobi_booking_id' => (string) $booking->id,
                'sobi_booking_reference' => $booking->reference,
                'sobi_payment_id' => (string) $payment->id,
            ],
        ];

        if ($applyDiscount && $booking->stripe_promotion_code_id) {
            $params['discounts'] = [['promotion_code' => $booking->stripe_promotion_code_id]];
        }

        $invoice = $stripe->invoices->create($params);

        foreach ($this->invoiceLines($payment->items ?? [], isset($params['discounts'])) as $item) {
            $stripe->invoiceItems->create([
                'customer' => $customerId,
                'invoice' => $invoice->id,
                'amount' => $item['amount'],
                'currency' => strtolower($booking->currency ?: 'USD'),
                'description' => $this->describe($item, $booking),
                'discountable' => $item['discountable'],
            ]);
        }

        $finalized = $stripe->invoices->finalizeInvoice($invoice->id, ['expand' => ['confirmation_secret']]);

        return [
            'invoice_id' => $finalized->id,
            'client_secret' => $finalized->confirmation_secret->client_secret ?? null,
            'status' => $finalized->status,
        ];
    }

    /**
     * Charges a finalized invoice off-session with the saved card (later
     * installments and monthly rent).
     */
    public function payInvoice(string $invoiceId, string $paymentMethodId): string
    {
        $invoice = $this->stripe()->invoices->pay($invoiceId, [
            'payment_method' => $paymentMethodId,
            'off_session' => true,
        ]);

        return $invoice->status;
    }

    /**
     * @return array{status: string, amount_paid: int, payment_intent: ?string, failure: ?string}
     */
    public function invoiceStatus(string $invoiceId): array
    {
        $invoice = $this->stripe()->invoices->retrieve($invoiceId, ['expand' => ['payments']]);

        $paymentIntentId = null;
        foreach ($invoice->payments->data ?? [] as $invoicePayment) {
            $paymentIntentId = $invoicePayment->payment->payment_intent ?? $paymentIntentId;
        }

        return [
            'status' => $invoice->status,
            'amount_paid' => (int) $invoice->amount_paid,
            'payment_intent' => is_string($paymentIntentId) ? $paymentIntentId : null,
            'failure' => $invoice->last_finalization_error->message ?? null,
        ];
    }

    /**
     * What Stripe kept for processing a payment, in cents. Stripe doesn't
     * give it back when the payment is refunded.
     */
    public function processingFee(string $paymentIntentId): int
    {
        $intent = $this->stripe()->paymentIntents->retrieve($paymentIntentId, ['expand' => ['latest_charge.balance_transaction']]);

        return (int) ($intent->latest_charge->balance_transaction->fee ?? 0);
    }

    /**
     * Stops an unpaid invoice from being paid, e.g. an abandoned checkout.
     */
    public function voidInvoice(string $invoiceId): void
    {
        $this->stripe()->invoices->voidInvoice($invoiceId);
    }

    /**
     * The payment's items as invoice lines. Each item says whether a discount
     * may come off it; payments planned before that was recorded discounted
     * everything but the deposit.
     *
     * Moving costs are part of the first month's rent for the guest, so with
     * no discount they go on the rent line. With one, they stay a line of
     * their own, because Stripe can't discount only part of a line and moving
     * costs are never discounted.
     */
    private function invoiceLines(array $items, bool $discounted): array
    {
        $lines = [];
        foreach ($items as $item) {
            $lines[] = [
                'key' => $item['key'],
                'name' => $item['name'] ?? null,
                'percent' => $item['percent'] ?? null,
                'amount' => $item['amount'],
                'discountable' => $item['discountable'] ?? $item['key'] !== 'security_deposit',
            ];
        }

        $hasRent = in_array('rent', array_column($lines, 'key'), true);
        if ($discounted || ! $hasRent) {
            return $lines;
        }

        $movingCosts = 0;
        $withoutMovingCosts = [];
        foreach ($lines as $line) {
            if ($line['key'] === 'moving_costs') {
                $movingCosts += $line['amount'];
            } else {
                $withoutMovingCosts[] = $line;
            }
        }

        foreach ($withoutMovingCosts as $index => $line) {
            if ($line['key'] === 'rent') {
                $withoutMovingCosts[$index]['amount'] += $movingCosts;
                break;
            }
        }

        return $withoutMovingCosts;
    }

    /**
     * What the guest sees on the Stripe invoice and receipt. Other fees use
     * the English name staff gave them.
     */
    private function describe(array $item, Booking $booking): string
    {
        $stay = $booking->check_in->format('j M Y').' to '.$booking->check_out->format('j M Y');

        return match ($item['key']) {
            'other_fee' => $item['name']['en'] ?? 'Fee',
            'tax' => "{$item['name']} {$item['percent']}%",
            'accommodation', 'rent' => "Stay at {$booking->property->name}, {$stay}",
            'cleaning_fee' => 'Cleaning fee',
            'pet_fee' => 'Pet fee',
            'extra_guest_fee' => 'Extra guest fee',
            'application_fee' => 'Application fee (non-refundable)',
            // Only on its own line when a discount applies (see invoiceLines).
            'moving_costs' => "Stay at {$booking->property->name}, move-in costs",
            'security_deposit' => 'Security deposit (refundable)',
            default => ucfirst(str_replace('_', ' ', $item['key'])),
        };
    }
}
