<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Payment;
use App\Models\Property;
use App\Models\User;
use App\Services\OutstandingPayment;
use App\Services\StripeBilling;
use App\Services\StripePromotions;
use App\Support\StripeErrors;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Mockery;
use Mockery\MockInterface;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Tests\TestCase;

/**
 * What a guest is told when a discount code or a payment doesn't work.
 */
class PaymentErrorsTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $guest;

    private MockInterface $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        config(['services.hospitable.writes_enabled' => false, 'services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
        Http::fake(['*' => Http::response(['data' => ['days' => []]])]);

        $this->property = Property::factory()->create();
        $this->guest = User::factory()->create(['stripe_customer_id' => 'cus_guest']);
        for ($day = 0; $day < 40; $day++) {
            CalendarDay::create([
                'property_id' => $this->property->id, 'date' => today()->addDays($day)->toDateString(), 'available' => true,
                'price' => 10000, 'currency' => 'USD', 'min_stay' => 1, 'synced_at' => now(),
            ]);
        }

        $this->stripe = Mockery::mock(StripeBilling::class);
        $this->stripe->shouldReceive('ownsCard')->andReturn(true)->byDefault();
        $this->stripe->shouldReceive('paymentMethodType')->andReturn('card')->byDefault();
        $this->app->instance(StripeBilling::class, $this->stripe);
    }

    private function promotion(array $changes = [], array $coupon = []): void
    {
        $promotions = Mockery::mock(StripePromotions::class);
        $promotions->shouldReceive('find')->andReturn(array_merge([
            'id' => 'promo_1', 'code' => 'SAVE', 'active' => true, 'customer' => null,
            'coupon' => array_merge(['id' => 'coupon_1', 'valid' => true, 'percent_off' => 10], $coupon),
            'expires_at' => null, 'max_redemptions' => null, 'times_redeemed' => 0, 'restrictions' => [],
        ], $changes));
        $this->app->instance(StripePromotions::class, $promotions);
    }

    private function quote()
    {
        return $this->postJson("/api/properties/{$this->property->id}/quote", [
            'check_in' => '2026-10-10', 'check_out' => '2026-10-12', 'adults' => 2, 'discount_code' => 'SAVE',
        ])->assertOk();
    }

    private function checkout()
    {
        return $this->actingAs($this->guest)->postJson('/api/bookings', [
            'property_id' => $this->property->id, 'check_in' => '2026-10-10', 'check_out' => '2026-10-12', 'adults' => 2,
            'trip_reason' => 'Visiting family.', 'pledge' => true, 'terms_accepted' => true,
            'payment_method_id' => 'pm_1', 'discount_code' => 'SAVE',
        ]);
    }

    private function earlierBooking(string $paymentStatus): Booking
    {
        $booking = Booking::create([
            'property_id' => $this->property->id, 'user_id' => $this->guest->id, 'source' => 'sobi',
            'check_in' => '2026-10-20', 'check_out' => '2026-10-22', 'status' => Booking::STATUS_EXPIRED,
            'stripe_promotion_code_id' => 'promo_1',
        ]);
        $booking->payments()->create(['sequence' => 1, 'kind' => 'installment', 'status' => $paymentStatus, 'due_date' => today(), 'amount' => 100, 'items' => [], 'stripe_invoice_id' => 'in_old']);

        return $booking;
    }

    public function test_a_switched_off_code_says_why_it_does_not_work(): void
    {
        $this->promotion(['active' => false]);
        $this->quote()->assertJsonPath('discount_error', 'inactive');

        $this->promotion(['active' => false, 'expires_at' => now()->subDay()->timestamp]);
        $this->quote()->assertJsonPath('discount_error', 'expired');

        $this->promotion(['active' => false], ['valid' => false, 'max_redemptions' => 1, 'times_redeemed' => 1]);
        $this->quote()->assertJsonPath('discount_error', 'used_up');
    }

    public function test_a_stay_below_the_minimum_hears_what_the_minimum_is(): void
    {
        $this->promotion(['restrictions' => ['minimum_amount' => 50000, 'minimum_amount_currency' => 'usd']]);

        $this->quote()->assertJsonPath('discount_error', 'minimum_amount')->assertJsonPath('discount_minimum', 50000);
    }

    public function test_codes_for_someone_else_or_a_first_booking_are_caught_before_paying(): void
    {
        $this->promotion(['customer' => 'cus_other']);
        $this->quote()->assertJsonPath('discount_error', null);
        $this->actingAs($this->guest);
        $this->quote()->assertJsonPath('discount_error', 'not_for_you');

        $this->promotion(['restrictions' => ['first_time_transaction' => true]]);
        $this->quote()->assertJsonPath('discount_error', null);
        $this->earlierBooking(Payment::STATUS_PAID);
        $this->quote()->assertJsonPath('discount_error', 'first_booking_only');
    }

    public function test_a_code_leaving_a_few_cents_to_pay_is_refused_and_a_free_stay_is_not(): void
    {
        $this->promotion([], ['percent_off' => null, 'amount_off' => 19970, 'currency' => 'usd']);
        $this->quote()->assertJsonPath('discount_error', 'amount_too_small')->assertJsonPath('discount', null)->assertJsonPath('total', 20000);

        $this->promotion([], ['percent_off' => 100]);
        $this->quote()->assertJsonPath('discount_error', null)->assertJsonPath('total', 0);
    }

    public function test_a_declined_card_does_not_cost_the_guest_their_single_use_code(): void
    {
        $this->promotion(['active' => false, 'max_redemptions' => 1, 'times_redeemed' => 1]);
        $this->actingAs($this->guest);
        $this->quote()->assertJsonPath('discount_error', 'used_up');

        $attempt = $this->earlierBooking(Payment::STATUS_CANCELLED);
        $this->quote()->assertJsonPath('discount_error', null)->assertJsonPath('discount.own_coupon', true);

        $attempt->payments()->update(['status' => Payment::STATUS_PAID]);
        $this->quote()->assertJsonPath('discount_error', 'used_up');
    }

    public function test_uses_of_a_code_with_a_minimum_are_counted_by_sobi(): void
    {
        $this->promotion(['max_redemptions' => 1, 'restrictions' => ['minimum_amount' => 5000, 'minimum_amount_currency' => 'usd']]);
        $this->quote()->assertJsonPath('discount_error', null)->assertJsonPath('discount.own_coupon', true);

        $this->earlierBooking(Payment::STATUS_PAID);
        $this->quote()->assertJsonPath('discount_error', 'used_up');
    }

    public function test_checkout_passes_on_why_stripe_refused_the_code(): void
    {
        $this->promotion();
        $this->stripe->shouldReceive('invoiceFor')->once()->andThrow(InvalidRequestException::factory('This promotion code cannot be redeemed because the associated customer has prior transactions.', 400));

        $this->checkout()->assertStatus(422)->assertJsonPath('errors.discount_code.0', 'first_booking_only');
        $this->assertSame(Booking::STATUS_EXPIRED, Booking::firstOrFail()->status);
    }

    public function test_checkout_passes_on_why_the_payment_could_not_start(): void
    {
        $this->promotion();
        $this->stripe->shouldReceive('invoiceFor')->andThrow(InvalidRequestException::factory('Too small.', 400, null, null, null, 'amount_too_small'));

        $this->checkout()->assertStatus(422)->assertJsonPath('errors.payment_code.0', 'amount_too_small');
    }

    public function test_payment_codes_prefer_the_banks_own_reason(): void
    {
        $body = ['error' => ['code' => 'card_declined', 'decline_code' => 'insufficient_funds']];
        $this->assertSame('insufficient_funds', StripeErrors::paymentCode(CardException::factory('Declined.', 402, null, $body, null, 'card_declined', 'insufficient_funds'), 'setup_failed'));
        $this->assertSame('stripe_unreachable', StripeErrors::paymentCode(new ApiConnectionException('timeout'), 'setup_failed'));
        $this->assertSame('setup_failed', StripeErrors::paymentCode(new \RuntimeException('anything'), 'setup_failed'));
    }

    public function test_a_failed_outstanding_payment_can_be_tried_again(): void
    {
        $booking = $this->earlierBooking(Payment::STATUS_PENDING);
        $booking->update(['status' => Booking::STATUS_BOOKED]);
        $payment = $booking->payments()->first();
        $service = app(OutstandingPayment::class);
        $this->assertNull($service->blocker($booking, $payment));

        $this->stripe->shouldReceive('invoiceStatus')->once()->andReturn(['status' => 'open', 'amount_paid' => 0, 'payment_intent' => null, 'failure' => null]);
        $this->stripe->shouldReceive('voidInvoice')->once();
        $this->stripe->shouldReceive('invoiceFor')->once()->andThrow(new \RuntimeException('Stripe is down'));

        try {
            $service->start($booking, $payment, 'pm_1');
            $this->fail('The payment should have been refused.');
        } catch (ValidationException $e) {
            $this->assertSame(['setup_failed'], $e->errors()['payment_code']);
        }
        $this->assertSame(Payment::STATUS_FAILED, $payment->fresh()->status);
    }

    public function test_an_outstanding_payment_that_just_went_through_is_not_charged_twice(): void
    {
        $booking = $this->earlierBooking(Payment::STATUS_PENDING);
        $booking->update(['status' => Booking::STATUS_BOOKED]);
        $this->stripe->shouldReceive('invoiceStatus')->andReturn(['status' => 'paid', 'amount_paid' => 100, 'payment_intent' => 'pi_1', 'failure' => null]);
        $this->stripe->shouldNotReceive('invoiceFor');

        $this->expectException(ValidationException::class);
        app(OutstandingPayment::class)->start($booking, $booking->payments()->first(), 'pm_1');
    }
}
