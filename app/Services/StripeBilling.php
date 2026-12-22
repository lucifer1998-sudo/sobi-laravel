<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\User;
use App\Support\StripeErrors;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\Exception\InvalidRequestException;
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
     * Saved cards and US bank accounts (ACH), newest first within each.
     *
     * @return array<int, array{id: string, type: string, brand: ?string, bank_name: ?string, last4: string, exp_month: ?int, exp_year: ?int}>
     */
    public function cards(User $user): array
    {
        if (! $user->stripe_customer_id) {
            return [];
        }

        $saved = [];

        $cards = $this->stripe()->customers->allPaymentMethods($user->stripe_customer_id, ['type' => 'card', 'limit' => 20]);
        foreach ($cards->data as $method) {
            $saved[] = [
                'id' => $method->id,
                'type' => 'card',
                'brand' => $method->card->brand,
                'bank_name' => null,
                'last4' => $method->card->last4,
                'exp_month' => $method->card->exp_month,
                'exp_year' => $method->card->exp_year,
            ];
        }

        $banks = $this->stripe()->customers->allPaymentMethods($user->stripe_customer_id, ['type' => 'us_bank_account', 'limit' => 20]);
        foreach ($banks->data as $method) {
            $saved[] = [
                'id' => $method->id,
                'type' => 'us_bank_account',
                'brand' => null,
                'bank_name' => $method->us_bank_account->bank_name,
                'last4' => $method->us_bank_account->last4,
                'exp_month' => null,
                'exp_year' => null,
            ];
        }

        return $saved;
    }

    /**
     * Starts saving a US bank account for ACH. The browser opens Stripe's
     * bank sign-in with this (collectBankAccountForSetup), then confirms it
     * (confirmUsBankAccountSetup), which records the guest's debit
     * authorisation, the mandate later payments are charged under. A bank
     * that can't be signed into is verified by small deposits instead; Stripe
     * emails the guest how.
     *
     * @return array{client_secret: string}
     */
    public function bankSetup(User $user): array
    {
        $intent = $this->stripe()->setupIntents->create([
            'customer' => $this->customerId($user),
            'allowed_payment_method_types' => ['us_bank_account'],
            'usage' => 'off_session',
            'payment_method_options' => [
                'us_bank_account' => ['financial_connections' => ['permissions' => ['payment_method']]],
            ],
            'metadata' => ['sobi_user_id' => (string) $user->id],
        ]);

        return ['client_secret' => $intent->client_secret];
    }

    /**
     * 'card' or 'us_bank_account'.
     */
    public function paymentMethodType(string $paymentMethodId): string
    {
        return $this->stripe()->paymentMethods->retrieve($paymentMethodId)->type;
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
     * A discount goes on as the guest's promotion code where Stripe takes it,
     * so the use counts in the client's dashboard, and otherwise as a coupon
     * for the amount the guest was quoted. The deposit is marked not
     * discountable, so Stripe never takes money off it.
     *
     * Returns the invoice id and the client secret the browser confirms the
     * payment with (3D Secure happens there).
     *
     * @return array{invoice_id: string, client_secret: ?string, status: string}
     */
    public function invoiceFor(Booking $booking, Payment $payment, bool $applyDiscount): array
    {
        if (! $applyDiscount || ! $booking->stripe_promotion_code_id) {
            return $this->createInvoice($booking, $payment, null);
        }

        if ($booking->price_breakdown['discount']['own_coupon'] ?? false) {
            return $this->createInvoiceWithCoupon($booking, $payment);
        }

        try {
            return $this->createInvoice($booking, $payment, ['promotion_code' => $booking->stripe_promotion_code_id]);
        } catch (InvalidRequestException $e) {
            // At checkout the guest is told why the code can't be used. Once
            // booked or approved, the price is agreed: a code for one use or
            // for first bookings is refused on the second payment, and one may
            // have expired since, but the guest still gets their discount.
            if ($booking->status === Booking::STATUS_AWAITING_PAYMENT || StripeErrors::discountProblem($e) === null) {
                throw $e;
            }

            return $this->createInvoiceWithCoupon($booking, $payment);
        }
    }

    /**
     * Takes the quoted discount off with a coupon made for this one invoice.
     * It is deleted afterwards, which leaves the invoice as it is.
     */
    private function createInvoiceWithCoupon(Booking $booking, Payment $payment): array
    {
        if ($payment->discount <= 0) {
            return $this->createInvoice($booking, $payment, null);
        }

        $code = $booking->price_breakdown['discount']['code'] ?? '';
        $coupon = $this->stripe()->coupons->create([
            'amount_off' => $payment->discount,
            'currency' => strtolower($booking->currency ?: 'USD'),
            'duration' => 'once',
            'max_redemptions' => 1,
            // Stripe allows 40 characters.
            'name' => Str::limit(trim("Discount code {$code}"), 40, ''),
        ]);

        try {
            return $this->createInvoice($booking, $payment, ['coupon' => $coupon->id]);
        } finally {
            try {
                $this->stripe()->coupons->delete($coupon->id);
            } catch (\Throwable $e) {
                Log::warning('Could not delete a used coupon', ['coupon' => $coupon->id, 'error' => $e->getMessage()]);
            }
        }
    }

    /**
     * @param  array{promotion_code?: string, coupon?: string}|null  $discount
     */
    private function createInvoice(Booking $booking, Payment $payment, ?array $discount): array
    {
        $stripe = $this->stripe();
        $customerId = $booking->user->stripe_customer_id;

        $params = [
            'customer' => $customerId,
            'collection_method' => 'charge_automatically',
            'auto_advance' => false,
            'currency' => strtolower($booking->currency ?: 'USD'),
            'default_payment_method' => $booking->stripe_payment_method_id,
            // A saved bank account (ACH) pays invoices as well as a card.
            'payment_settings' => ['payment_method_types' => ['card', 'us_bank_account']],
            'description' => "Sobi booking {$booking->reference}",
            'metadata' => [
                'sobi_booking_id' => (string) $booking->id,
                'sobi_booking_reference' => $booking->reference,
                'sobi_payment_id' => (string) $payment->id,
            ],
        ];

        if ($discount) {
            $params['discounts'] = [$discount];
        }

        $invoice = $stripe->invoices->create($params);

        foreach ($this->invoiceLines($payment->items ?? [], $discount !== null) as $item) {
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
     * Charges a finalized invoice off-session with a saved card or bank
     * account. Returns 'paid', or 'processing' for a bank debit (ACH) that
     * has started but takes a few business days to clear; the webhook says
     * how it ends.
     */
    public function payInvoice(string $invoiceId, string $paymentMethodId): string
    {
        $invoice = $this->stripe()->invoices->pay($invoiceId, [
            'payment_method' => $paymentMethodId,
            'off_session' => true,
        ]);

        if ($invoice->status === 'paid') {
            return 'paid';
        }

        $invoice = $this->stripe()->invoices->retrieve($invoiceId, ['expand' => ['payments.data.payment.payment_intent']]);
        foreach ($invoice->payments->data ?? [] as $invoicePayment) {
            if (($invoicePayment->payment->payment_intent->status ?? null) === 'processing') {
                return 'processing';
            }
        }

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
        $stay = $booking->check_in->format('M j, Y').' to '.$booking->check_out->format('M j, Y');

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
