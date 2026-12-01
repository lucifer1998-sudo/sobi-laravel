<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Payment;
use App\Models\PropertyBookingSettings;
use Illuminate\Support\Carbon;

/**
 * What staff should refund when they cancel a booking, by the cancellation
 * policy it was booked under. Staff still refund by hand in Stripe; this is
 * the suggestion the cancel dialog starts from.
 *
 * Of what was paid: the policy's percentage of the stay (nights or rent,
 * moving costs, cleaning, pet, extra guest and other fees, and the taxes on
 * them), plus the deposit in full, never the application fee, and less
 * Stripe's processing fees.
 */
class CancellationRefund
{
    public function __construct(private BookingLifecycle $lifecycle) {}

    /**
     * @return array{days_before: int, refund_percent: int, stay_paid: int, refunded_for_stay: int, deposit: int, application_fee: int, stripe_fees: int, suggested: int, policy: array}
     */
    public function suggest(Booking $booking, ?Carbon $cancelledOn = null): array
    {
        $policy = $booking->price_breakdown['cancellation_policy']
            ?? PropertyBookingSettings::for($booking->property)->cancellationPolicy($booking->stay_type === 'short' ? 'short' : 'long');

        $cancelledOn = ($cancelledOn ?? today())->copy()->startOfDay();
        $daysBefore = (int) $cancelledOn->diffInDays($booking->check_in->copy()->startOfDay(), false);
        $refundPercent = $this->refundPercent($policy['rules'], $daysBefore);

        $stayPaid = 0;
        $deposit = 0;
        $applicationFee = 0;
        foreach ($booking->payments()->where('status', Payment::STATUS_PAID)->get() as $payment) {
            $paymentDeposit = 0;
            $paymentApplicationFee = 0;
            foreach ($payment->items ?? [] as $item) {
                if ($item['key'] === 'security_deposit') {
                    $paymentDeposit += $item['amount'];
                } elseif ($item['key'] === 'application_fee') {
                    $paymentApplicationFee += $item['amount'];
                }
            }
            $deposit += $paymentDeposit;
            $applicationFee += $paymentApplicationFee;
            // What is left is the stay, already less any discount and with its taxes.
            $stayPaid += $payment->amount - $paymentDeposit - $paymentApplicationFee;
        }

        $refundedForStay = (int) round($stayPaid * $refundPercent / 100);
        $stripeFees = $this->lifecycle->stripeFees($booking);

        return [
            'days_before' => $daysBefore,
            'refund_percent' => $refundPercent,
            'stay_paid' => $stayPaid,
            'refunded_for_stay' => $refundedForStay,
            'deposit' => $deposit,
            'application_fee' => $applicationFee,
            'stripe_fees' => $stripeFees,
            'suggested' => max(0, $refundedForStay + $deposit - $stripeFees),
            'policy' => $policy,
        ];
    }

    /**
     * The first rule the cancellation is early enough for; rules are sorted
     * from the furthest before check-in.
     */
    private function refundPercent(array $rules, int $daysBefore): int
    {
        foreach ($rules as $rule) {
            if ($daysBefore >= $rule['days_before']) {
                return (int) $rule['refund_percent'];
            }
        }

        return 0;
    }
}
