<?php

namespace App\Http\Controllers\Api\Webhooks;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Services\BookingCheckout;
use App\Services\BookingLifecycle;
use App\Services\CandidatePayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

class StripeWebhookController extends Controller
{
    /**
     * Stripe's word on invoices. The browser normally confirms a checkout
     * itself; this covers a guest who closes the tab right after paying, and
     * later the off-session charges.
     */
    public function store(Request $request, BookingCheckout $checkout): JsonResponse
    {
        $secret = (string) config('services.stripe.webhook_secret');

        if ($secret === '') {
            Log::error('STRIPE_WEBHOOK_SECRET is not set; Stripe webhook refused');

            return response()->json(['message' => 'Webhook secret not configured.'], 503);
        }

        try {
            $event = Webhook::constructEvent($request->getContent(), (string) $request->header('Stripe-Signature'), $secret);
        } catch (SignatureVerificationException|\UnexpectedValueException $e) {
            Log::warning('Stripe webhook with a bad signature was refused');

            return response()->json(['message' => 'Invalid signature.'], 400);
        }

        $stored = WebhookEvent::firstOrCreate(
            ['source' => 'stripe', 'event_id' => $event->id],
            ['action' => $event->type, 'payload' => $event->toArray(), 'signature_checked' => true]
        );

        if (! $stored->wasRecentlyCreated) {
            return response()->json(['received' => true]);
        }

        $invoiceId = $event->data->object->id ?? null;
        $payment = $invoiceId ? Payment::with('booking')->where('stripe_invoice_id', $invoiceId)->first() : null;

        if ($payment && in_array($event->type, ['invoice.paid', 'invoice.payment_succeeded'], true)) {
            // The move-in payment is checked first: on a long stay it is also payment 1.
            if ($payment->kind === 'move_in') {
                app(CandidatePayment::class)->confirmPayment($payment->booking);
            } elseif ($payment->sequence === 1) {
                $checkout->confirm($payment->booking);
            } elseif ($payment->status !== Payment::STATUS_PAID) {
                $payment->update(['status' => Payment::STATUS_PAID, 'paid_at' => now(), 'failure_message' => null]);
            }
        } elseif ($payment && $event->type === 'invoice.payment_failed' && $payment->status === Payment::STATUS_PROCESSING) {
            // A bank debit (ACH) the bank returned days later: the guest and
            // staff are told, and the guest gets a link to pay another way.
            app(BookingLifecycle::class)->paymentFailed($payment, 'The bank returned the payment.');
        } elseif ($payment && $event->type === 'invoice.payment_failed' && $payment->status !== Payment::STATUS_PAID) {
            $payment->update([
                'status' => Payment::STATUS_FAILED,
                'failure_message' => $event->data->object->last_finalization_error->message ?? 'The card was declined.',
            ]);
        }

        $stored->update(['processed_at' => now()]);

        return response()->json(['received' => true]);
    }
}
