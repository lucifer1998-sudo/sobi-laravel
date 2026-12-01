<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Models\User;
use App\Services\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CancellationPolicyTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        Role::create(['name' => 'staff']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->property = Property::factory()->create();

        $this->app->instance(StripeBilling::class, new class extends StripeBilling
        {
            public function __construct() {}

            public function processingFee(string $paymentIntentId): int
            {
                return 300;
            }
        });
    }

    private function save(array $fields)
    {
        return $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/booking-settings", $fields);
    }

    public function test_a_listing_starts_on_moderate_for_short_stays_and_firm_for_long_ones(): void
    {
        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/booking-settings")
            ->assertJsonPath('cancellation_policy.preset', 'moderate')
            ->assertJsonPath('cancellation_policy.rules.0', ['days_before' => 30, 'refund_percent' => 100])
            ->assertJsonPath('long_cancellation_policy.preset', 'firm')
            ->assertJsonPath('cancellation_presets.strict', [['days_before' => 60, 'refund_percent' => 100]]);
    }

    public function test_presets_are_saved_by_name_and_custom_rules_are_sorted_and_checked(): void
    {
        $this->save(['cancellation_policy' => ['preset' => 'strict', 'rules' => [['days_before' => 1, 'refund_percent' => 100]]]])
            ->assertOk()
            ->assertJsonPath('cancellation_policy.rules', [['days_before' => 60, 'refund_percent' => 100]]);
        $this->assertSame(['preset' => 'strict'], PropertyBookingSettings::for($this->property)->cancellation_policy);

        $this->save(['long_cancellation_policy' => ['preset' => 'custom', 'rules' => [
            ['days_before' => 7, 'refund_percent' => 25],
            ['days_before' => 45, 'refund_percent' => 100],
        ]]])->assertOk()
            ->assertJsonPath('long_cancellation_policy.rules.0.days_before', 45)
            ->assertJsonPath('long_cancellation_policy.rules.1.refund_percent', 25);

        // A rule nearer check-in can't refund more than an earlier one.
        $this->save(['long_cancellation_policy' => ['preset' => 'custom', 'rules' => [
            ['days_before' => 45, 'refund_percent' => 50],
            ['days_before' => 7, 'refund_percent' => 80],
        ]]])->assertJsonValidationErrors('long_cancellation_policy.rules');

        $this->save(['cancellation_policy' => ['preset' => 'generous']])->assertJsonValidationErrors('cancellation_policy.preset');
    }

    public function test_the_listing_page_gets_both_policies(): void
    {
        $this->property->update(['listed' => true]);
        $this->save(['cancellation_policy' => ['preset' => 'relaxed']]);

        $this->getJson("/api/properties/{$this->property->id}")
            ->assertOk()
            ->assertJsonPath('cancellation_policies.long_stay_nights', 30)
            ->assertJsonPath('cancellation_policies.short.preset', 'relaxed')
            ->assertJsonPath('cancellation_policies.long.preset', 'firm');
    }

    /**
     * A long stay booked under Firm (100% from 60 days, 50% from 30): $5,000
     * of stay paid, a $1,000 deposit and a $100 application fee.
     */
    private function paidLongStay(): Booking
    {
        $booking = Booking::create([
            'property_id' => $this->property->id,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => '2026-12-15',
            'check_out' => '2027-02-15',
            'stay_type' => 'monthly',
            'status' => Booking::STATUS_BOOKED,
            'total' => 610000,
            'price_breakdown' => ['cancellation_policy' => PropertyBookingSettings::for($this->property)->cancellationPolicy('long')],
        ]);
        $booking->payments()->create([
            'sequence' => 1, 'kind' => 'first', 'status' => 'paid', 'amount' => 610000, 'stripe_payment_intent_id' => 'pi_first',
            'items' => [
                ['key' => 'rent', 'amount' => 450000, 'discountable' => true],
                ['key' => 'tax', 'amount' => 50000, 'discountable' => false],
                ['key' => 'application_fee', 'amount' => 10000, 'discountable' => false],
                ['key' => 'security_deposit', 'amount' => 100000, 'discountable' => false],
            ],
        ]);

        return $booking;
    }

    public function test_the_refund_follows_the_policy_the_booking_was_made_under(): void
    {
        $booking = $this->paidLongStay();
        // Changing the listing afterwards doesn't change this booking.
        $this->save(['long_cancellation_policy' => ['preset' => 'no_refund']]);

        // 75 days before check-in: everything but the application fee and Stripe's fee.
        $this->actingAs($this->staff)->getJson("/api/a/bookings/{$booking->id}/cancellation-refund")
            ->assertOk()
            ->assertJsonPath('days_before', 75)
            ->assertJsonPath('refund_percent', 100)
            ->assertJsonPath('stay_paid', 500000)
            ->assertJsonPath('application_fee', 10000)
            ->assertJsonPath('suggested', 500000 + 100000 - 300);

        $refunds = app(\App\Services\CancellationRefund::class);
        // 40 days before: half the stay, the deposit in full.
        $this->assertSame(250000 + 100000 - 300, $refunds->suggest($booking, Carbon::parse('2026-11-05'))['suggested']);
        // 10 days before: only the deposit.
        $this->assertSame(100000 - 300, $refunds->suggest($booking, Carbon::parse('2026-12-05'))['suggested']);
    }

    public function test_staff_cancel_with_the_amount_they_will_refund(): void
    {
        $booking = $this->paidLongStay();

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/cancel", ['refund_due' => 999999999])
            ->assertJsonValidationErrors('refund_due');

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/cancel", ['refund_due' => 250000])
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_CANCELLED)
            ->assertJsonPath('refund_due', 250000);
    }
}
