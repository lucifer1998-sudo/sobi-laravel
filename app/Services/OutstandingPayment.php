<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Support\StripeErrors;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * A payment that went wrong after the booking was made (a declined card, a
 * returned bank debit) or a Zelle rent that is overdue: the guest pays it
 * from the link in the email, with a card or bank account. The method they
 * use becomes the one later payments are charged to.
 *
 * A long stay's move-in payment has its own flow (App\Services\CandidatePayment).
 */
class OutstandingPayment
{
    public function __construct(
        private StripeBilling $stripe,
        private CandidatePayment $candidates,
    ) {}

    /**
     * Why this payment can't be paid now, or null when it can.
     */
    public function blocker(Booking $booking, Payment $payment): ?string
    {
        if ($payment->status === Payment::STATUS_PAID || $payment->status === Payment::STATUS_PROCESSING) {
            return 'already_paid';
        }
        if (! in_array($booking->status, Booking::HOLDING_STATUSES, true)) {
            return 'not_open';
        }

        // Pending is a try the guest started and didn't finish, or a card
        // declined a moment ago that Stripe hasn't told Sobi about yet.
        $due = in_array($payment->status, [Payment::STATUS_FAILED, Payment::STATUS_PENDING], true)
            || ($payment->status === Payment::STATUS_SCHEDULED && $payment->due_date?->lte(today()));

        return $due ? null : 'not_due';
    }

    /**
     * @return array{client_secret: ?string, payment: Payment}
     */
    public function start(Booking $booking, Payment $payment, string $paymentMethodId): array
    {
        // An earlier try may have gone through since the page was opened.
        $payment = $this->confirm($payment);

        $blocker = $this->blocker($booking, $payment);
        if ($blocker !== null) {
            throw ValidationException::withMessages(['payment' => [__("messages.outstanding.{$blocker}")]])->status(409);
        }

        if (! $this->stripe->ownsCard($booking->user, $paymentMethodId)) {
            throw StripeErrors::exception('card_unusable');
        }
        $methodType = $this->stripe->paymentMethodType($paymentMethodId);
        if ($methodType === 'us_bank_account' && ! $this->candidates->options($booking)['ach']) {
            throw StripeErrors::exception('card_only');
        }

        // The declined invoice is replaced by one for the method chosen now.
        if ($payment->stripe_invoice_id) {
            try {
                $this->stripe->voidInvoice($payment->stripe_invoice_id);
            } catch (\Throwable $e) {
                Log::warning('Could not void a failed invoice', ['payment' => $payment->id, 'error' => $e->getMessage()]);

                // Stripe won't void a paid invoice, so it may have just been
                // paid. Never raise a second one for the same money.
                if ($this->confirm($payment)->status === Payment::STATUS_PAID) {
                    throw ValidationException::withMessages(['payment' => [__('messages.outstanding.already_paid')]])->status(409);
                }
            }
        }

        $booking->update(['stripe_payment_method_id' => $paymentMethodId, 'payment_method_type' => $methodType]);
        $percentDiscount = ! empty($booking->price_breakdown['discount']['percent_off'] ?? null);

        try {
            $invoice = $this->stripe->invoiceFor($booking->load('user', 'property'), $payment, $percentDiscount || $payment->discount > 0);
        } catch (\Throwable $e) {
            throw $this->failed($payment, $e, 'setup_failed');
        }
        $payment->update(['stripe_invoice_id' => $invoice['invoice_id'], 'status' => Payment::STATUS_PENDING, 'failure_message' => null]);

        if ($methodType === 'us_bank_account') {
            try {
                $status = $this->stripe->payInvoice($invoice['invoice_id'], $paymentMethodId);
            } catch (\Throwable $e) {
                throw $this->failed($payment, $e, 'bank_failed');
            }
            $payment->update($status === 'paid'
                ? ['status' => Payment::STATUS_PAID, 'paid_at' => now()]
                : ['status' => Payment::STATUS_PROCESSING]);

            return ['client_secret' => null, 'payment' => $payment->fresh()];
        }

        return ['client_secret' => $invoice['client_secret'], 'payment' => $payment->fresh()];
    }

    /**
     * Leaves the payment open for another try and says what went wrong.
     */
    private function failed(Payment $payment, \Throwable $error, string $fallback): ValidationException
    {
        Log::warning('An outstanding payment could not be taken', ['payment' => $payment->id, 'error' => $error->getMessage()]);
        $payment->update(['status' => Payment::STATUS_FAILED, 'failure_message' => $error->getMessage()]);

        return StripeErrors::exception(StripeErrors::paymentCode($error, $fallback), 402);
    }

    public function confirm(Payment $payment): Payment
    {
        if (! $payment->stripe_invoice_id || $payment->status === Payment::STATUS_PAID) {
            return $payment;
        }

        $invoice = $this->stripe->invoiceStatus($payment->stripe_invoice_id);
        if ($invoice['status'] === 'paid') {
            $payment->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'stripe_payment_intent_id' => $invoice['payment_intent'], 'failure_message' => null]);
        }

        return $payment->fresh();
    }
}
