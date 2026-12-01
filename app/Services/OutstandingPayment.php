<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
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

        $due = $payment->status === Payment::STATUS_FAILED
            || ($payment->status === Payment::STATUS_SCHEDULED && $payment->due_date?->lte(today()));

        return $due ? null : 'not_due';
    }

    /**
     * @return array{client_secret: ?string, payment: Payment}
     */
    public function start(Booking $booking, Payment $payment, string $paymentMethodId): array
    {
        $blocker = $this->blocker($booking, $payment);
        if ($blocker !== null) {
            throw ValidationException::withMessages(['payment' => [__("messages.outstanding.{$blocker}")]])->status(409);
        }

        if (! $this->stripe->ownsCard($booking->user, $paymentMethodId)) {
            throw ValidationException::withMessages(['payment_method_id' => ['That card could not be used. Please add it again.']]);
        }
        $methodType = $this->stripe->paymentMethodType($paymentMethodId);
        if ($methodType === 'us_bank_account' && ! $this->candidates->options($booking)['ach']) {
            throw ValidationException::withMessages(['payment_method_id' => ['Please pay with a card.']]);
        }

        // The declined invoice is replaced by one for the method chosen now.
        if ($payment->stripe_invoice_id) {
            try {
                $this->stripe->voidInvoice($payment->stripe_invoice_id);
            } catch (\Throwable $e) {
                Log::warning('Could not void a failed invoice', ['payment' => $payment->id, 'error' => $e->getMessage()]);
            }
        }

        $booking->update(['stripe_payment_method_id' => $paymentMethodId, 'payment_method_type' => $methodType]);
        $percentDiscount = ! empty($booking->price_breakdown['discount']['percent_off'] ?? null);
        $invoice = $this->stripe->invoiceFor($booking->load('user', 'property'), $payment, $percentDiscount || $payment->discount > 0);
        $payment->update(['stripe_invoice_id' => $invoice['invoice_id'], 'status' => Payment::STATUS_PENDING, 'failure_message' => null]);

        if ($methodType === 'us_bank_account') {
            $status = $this->stripe->payInvoice($invoice['invoice_id'], $paymentMethodId);
            $payment->update($status === 'paid'
                ? ['status' => Payment::STATUS_PAID, 'paid_at' => now()]
                : ['status' => Payment::STATUS_PROCESSING]);

            return ['client_secret' => null, 'payment' => $payment->fresh()];
        }

        return ['client_secret' => $invoice['client_secret'], 'payment' => $payment->fresh()];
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
