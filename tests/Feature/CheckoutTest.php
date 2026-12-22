<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Payment;
use App\Models\Property;
use App\Models\User;
use App\Services\Availability;
use App\Services\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckoutTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $guest;

    /** What the fake Stripe says about the first invoice. */
    public string $invoiceStatus = 'open';

    /** @var array<int, string> Calls the fake Stripe received. */
    public array $stripeCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));

        config([
            'services.hospitable.api_url' => 'https://hospitable.test/v2',
            'services.hospitable.api_key' => 'token',
            'services.hospitable.writes_enabled' => false,
            'services.stripe.webhook_secret' => 'whsec_test',
        ]);

        // The checkout re-reads Hospitable's calendar; an empty answer keeps what we have.
        Http::fake(['*' => Http::response(['data' => ['days' => []]])]);

        $this->property = Property::factory()->create();
        $this->guest = User::factory()->create(['stripe_customer_id' => 'cus_guest']);

        $date = Carbon::parse('2026-10-01');
        for ($i = 0; $i < 200; $i++) {
            CalendarDay::create([
                'property_id' => $this->property->id,
                'date' => $date->toDateString(),
                'available' => true,
                'price' => 10000,
                'currency' => 'USD',
                'min_stay' => 1,
                'synced_at' => now(),
            ]);
            $date->addDay();
        }

        $test = $this;
        $this->app->instance(StripeBilling::class, new class($test) extends StripeBilling
        {
            public function __construct(private CheckoutTest $test) {}

            public function ownsCard(User $user, string $paymentMethodId): bool
            {
                return $paymentMethodId === 'pm_guest_card';
            }

            public function paymentMethodType(string $paymentMethodId): string
            {
                return str_starts_with($paymentMethodId, 'pm_bank') ? 'us_bank_account' : 'card';
            }

            public function invoiceFor(Booking $booking, Payment $payment, bool $applyDiscount): array
            {
                $this->test->stripeCalls[] = "invoice:{$payment->sequence}:{$payment->amount}";

                return ['invoice_id' => 'in_'.$booking->reference, 'client_secret' => 'pi_secret_123', 'status' => 'open'];
            }

            public function invoiceStatus(string $invoiceId): array
            {
                return ['status' => $this->test->invoiceStatus, 'amount_paid' => 0, 'payment_intent' => 'pi_123', 'failure' => null];
            }

            public function removeCard(string $paymentMethodId): void
            {
                $this->test->stripeCalls[] = "remove:{$paymentMethodId}";
            }

            public function voidInvoice(string $invoiceId): void
            {
                $this->test->stripeCalls[] = "void:{$invoiceId}";
            }

            public function saveCard(User $user, string $paymentMethodId): array
            {
                if ($paymentMethodId === 'pm_card_declined') {
                    throw \Stripe\Exception\CardException::factory('Your card has insufficient funds.', 402, null, null, null, 'card_declined', 'insufficient_funds');
                }

                $status = $paymentMethodId === 'pm_card_3ds' ? 'requires_action' : 'succeeded';

                return ['status' => $status, 'client_secret' => $status === 'requires_action' ? 'seti_secret_3ds' : null];
            }
        });
    }

    private function checkout(array $changes = [])
    {
        return $this->actingAs($this->guest)->postJson('/api/bookings', array_merge([
            'property_id' => $this->property->id,
            'check_in' => '2026-10-10',
            'check_out' => '2026-10-13',
            'adults' => 2,
            'trip_reason' => 'Visiting family for the weekend.',
            'pledge' => true,
            'terms_accepted' => true,
            'payment_method_id' => 'pm_guest_card',
            'save_card' => false,
            'locale' => 'es',
        ], $changes));
    }

    private function datesAreFree(string $checkIn, string $checkOut): bool
    {
        return app(Availability::class)->check($this->property, Carbon::parse($checkIn), Carbon::parse($checkOut))['available'];
    }

    public function test_a_new_card_is_saved_or_asks_for_3d_secure_or_is_refused(): void
    {
        $this->actingAs($this->guest)->postJson('/api/me/payment-methods', ['payment_method_id' => 'pm_card_ok'])
            ->assertOk()
            ->assertJson(['requires_action' => false, 'client_secret' => null]);

        $this->actingAs($this->guest)->postJson('/api/me/payment-methods', ['payment_method_id' => 'pm_card_3ds'])
            ->assertOk()
            ->assertJson(['requires_action' => true, 'client_secret' => 'seti_secret_3ds']);

        $this->actingAs($this->guest)->postJson('/api/me/payment-methods', ['payment_method_id' => 'pm_card_declined'])
            ->assertStatus(422)
            ->assertJsonPath('errors.payment_code.0', 'card_declined');
    }

    public function test_only_signed_in_guests_can_book(): void
    {
        $this->postJson('/api/bookings', [])->assertUnauthorized();
        $this->postJson('/api/me/payment-methods', ['payment_method_id' => 'pm_card_ok'])->assertUnauthorized();
        $this->getJson('/api/me/bookings')->assertUnauthorized();
    }

    public function test_starting_checkout_holds_the_dates_and_raises_the_first_invoice(): void
    {
        $response = $this->checkout()->assertCreated()
            ->assertJsonPath('booking.status', Booking::STATUS_AWAITING_PAYMENT)
            ->assertJsonPath('client_secret', 'pi_secret_123');

        $booking = Booking::firstOrFail();
        $this->assertSame($this->guest->id, $booking->user_id);
        $this->assertSame('es', $booking->guest_locale);
        $this->assertSame(30000, $booking->total);
        $this->assertSame(['invoice:1:30000'], $this->stripeCalls);
        $this->assertSame('in_'.$booking->reference, $booking->payments->first()->stripe_invoice_id);
        $this->assertFalse($this->datesAreFree('2026-10-11', '2026-10-12'));
        $this->assertSame($booking->reference, $response->json('booking.reference'));
    }

    public function test_a_paid_short_stay_is_reserved_sent_to_hospitable_and_an_unsaved_card_removed(): void
    {
        $this->checkout()->assertCreated();
        $booking = Booking::firstOrFail();

        $this->invoiceStatus = 'paid';
        $this->actingAs($this->guest)->postJson("/api/bookings/{$booking->reference}/confirm")
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_RESERVED);

        $booking->refresh();
        $this->assertSame(Payment::STATUS_PAID, $booking->payments->first()->status);
        $this->assertTrue($booking->expires_at->equalTo(now()->addHours(24)));
        $this->assertSame('not_sent', $booking->hospitable_sync_status); // writes are off
        $this->assertContains('remove:pm_guest_card', $this->stripeCalls);
        $this->assertFalse($this->datesAreFree('2026-10-11', '2026-10-12'));

        // Confirming again changes nothing.
        $this->actingAs($this->guest)->postJson("/api/bookings/{$booking->reference}/confirm")->assertOk();
        $this->assertSame(1, Payment::where('status', 'paid')->count());
    }

    public function test_paying_again_with_a_card_an_earlier_booking_used_keeps_it(): void
    {
        Booking::create([
            'property_id' => $this->property->id,
            'user_id' => $this->guest->id,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => '2026-10-02',
            'check_out' => '2026-10-03',
            'status' => Booking::STATUS_BOOKED,
            'stripe_payment_method_id' => 'pm_guest_card',
            'save_card' => true,
        ]);

        $this->checkout()->assertCreated();
        $booking = Booking::where('check_in', '2026-10-10')->firstOrFail();
        $this->invoiceStatus = 'paid';
        $this->actingAs($this->guest)->postJson("/api/bookings/{$booking->reference}/confirm")->assertOk();

        $this->assertNotContains('remove:pm_guest_card', $this->stripeCalls);
    }

    public function test_a_long_stay_is_an_application_that_takes_no_card_and_leaves_the_dates_open(): void
    {
        // 1 Feb to 8 Mar 2027 is rented by the month: Reserve charges nothing.
        $this->checkout(['check_in' => '2027-02-01', 'check_out' => '2027-03-08'])
            ->assertCreated()
            ->assertJsonPath('booking.status', Booking::STATUS_APPLIED)
            ->assertJsonPath('client_secret', null);
        $booking = Booking::firstOrFail();

        $this->assertSame(['move_in', 'rent'], $booking->payments()->orderBy('sequence')->pluck('kind')->all());
        $this->assertNull($booking->stripe_payment_method_id);
        $this->assertSame('2027-03-01', $booking->payments()->where('kind', 'rent')->first()->due_date->toDateString());
        $this->assertSame([], array_filter($this->stripeCalls, fn ($call) => str_starts_with($call, 'invoice:')));
        $this->assertNotContains('remove:pm_guest_card', $this->stripeCalls);
        // Candidates don't hold the dates.
        $this->assertTrue($this->datesAreFree('2027-02-01', '2027-03-08'));
    }

    public function test_an_unpaid_invoice_leaves_the_booking_waiting(): void
    {
        $this->checkout()->assertCreated();
        $booking = Booking::firstOrFail();

        $this->actingAs($this->guest)->postJson("/api/bookings/{$booking->reference}/confirm")
            ->assertJsonPath('status', Booking::STATUS_AWAITING_PAYMENT);
    }

    public function test_an_abandoned_checkout_frees_the_dates_after_30_minutes(): void
    {
        $this->checkout()->assertCreated();
        $booking = Booking::firstOrFail();

        $this->travel(31)->minutes();
        $this->assertTrue($this->datesAreFree('2026-10-11', '2026-10-12'));

        $this->artisan('bookings:expire-abandoned')->assertSuccessful();

        $this->assertSame(Booking::STATUS_EXPIRED, $booking->fresh()->status);
        $this->assertContains('void:in_'.$booking->reference, $this->stripeCalls);
    }

    public function test_trying_again_after_a_declined_card_replaces_the_first_attempt(): void
    {
        $this->checkout()->assertCreated();
        $first = Booking::firstOrFail();

        $this->checkout()->assertCreated();

        $this->assertSame(Booking::STATUS_EXPIRED, $first->fresh()->status);
        $this->assertContains('void:in_'.$first->reference, $this->stripeCalls);
        $this->assertSame(1, Booking::where('status', Booking::STATUS_AWAITING_PAYMENT)->count());
    }

    public function test_dates_taken_in_the_meantime_are_refused(): void
    {
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-10-11', 'check_out' => '2026-10-14', 'status' => 'booked']);

        $this->checkout()->assertStatus(409);
        $this->assertSame([], $this->stripeCalls);
    }

    public function test_a_card_that_is_not_the_guests_is_refused(): void
    {
        $this->checkout(['payment_method_id' => 'pm_someone_else'])->assertStatus(422)->assertJsonPath('errors.payment_code.0', 'card_unusable');
    }

    public function test_the_verification_terms_must_be_accepted(): void
    {
        $this->checkout(['terms_accepted' => false])->assertStatus(422)->assertJsonValidationErrors('terms_accepted');
    }

    public function test_guests_only_see_their_own_bookings(): void
    {
        $this->checkout()->assertCreated();
        $booking = Booking::firstOrFail();
        $someoneElse = User::factory()->create();

        $this->actingAs($someoneElse)->getJson("/api/me/bookings/{$booking->reference}")->assertNotFound();
        $this->actingAs($someoneElse)->postJson("/api/bookings/{$booking->reference}/confirm")->assertNotFound();
        $this->actingAs($this->guest)->getJson("/api/me/bookings/{$booking->reference}")->assertOk();
    }

    public function test_a_signed_stripe_webhook_confirms_the_booking_and_a_bad_one_is_refused(): void
    {
        $this->checkout()->assertCreated();
        $booking = Booking::firstOrFail();
        $this->invoiceStatus = 'paid';

        $payload = json_encode([
            'id' => 'evt_1',
            'object' => 'event',
            'type' => 'invoice.paid',
            'data' => ['object' => ['id' => 'in_'.$booking->reference, 'object' => 'invoice']],
        ]);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1=bad"], $payload)
            ->assertStatus(400);

        $this->call('POST', '/api/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}"], $payload)
            ->assertOk();

        $this->assertSame(Booking::STATUS_RESERVED, $booking->fresh()->status);
    }
}
