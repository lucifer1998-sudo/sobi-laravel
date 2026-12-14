<?php

namespace Tests\Feature;

use App\Jobs\CreateHospitableReservation;
use App\Mail\Bookings\ApplicationApproved;
use App\Mail\Bookings\ApplicationReceived;
use App\Mail\Bookings\StaffBookingAlert;
use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Payment;
use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\Availability;
use App\Services\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CandidateFlowTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $staff;

    /** Whether charging a saved card off-session goes through. */
    public bool $offSessionPays = true;

    /** @var array<string, string> Invoice id => status, as the fake Stripe sees them. */
    public array $invoices = [];

    /** @var array<int, string> */
    public array $voided = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token', 'mail.admin_address' => 'staff@sobi.test']);
        Http::fake(['*' => Http::response(['data' => ['days' => []]])]);
        Mail::fake();
        Bus::fake([CreateHospitableReservation::class]);

        Role::create(['name' => 'staff']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');

        $this->property = Property::factory()->create();
        PropertyBookingSettings::create(['property_id' => $this->property->id, 'application_fee' => 5000, 'security_deposit' => 100000]);
        $date = Carbon::parse('2026-10-01');
        for ($i = 0; $i < 200; $i++) {
            CalendarDay::create([
                'property_id' => $this->property->id, 'date' => $date->toDateString(), 'available' => true,
                'price' => 10000, 'currency' => 'USD', 'min_stay' => 1, 'synced_at' => now(),
            ]);
            $date->addDay();
        }

        $test = $this;
        $this->app->instance(StripeBilling::class, new class($test) extends StripeBilling
        {
            public function __construct(private CandidateFlowTest $test) {}

            public function ownsCard(User $user, string $paymentMethodId): bool
            {
                return str_starts_with($paymentMethodId, 'pm_');
            }

            public function paymentMethodType(string $paymentMethodId): string
            {
                return str_starts_with($paymentMethodId, 'pm_bank') ? 'us_bank_account' : 'card';
            }

            public function invoiceFor(Booking $booking, Payment $payment, bool $applyDiscount): array
            {
                $id = 'in_'.Str::random(8);
                $this->test->invoices[$id] = 'open';

                return ['invoice_id' => $id, 'client_secret' => "secret_{$id}", 'status' => 'open'];
            }

            public function payInvoice(string $invoiceId, string $paymentMethodId): string
            {
                if (! $this->test->offSessionPays) {
                    throw new \RuntimeException('Your card requires authentication.');
                }
                $this->test->invoices[$invoiceId] = 'paid';

                return 'paid';
            }

            public function invoiceStatus(string $invoiceId): array
            {
                return ['status' => $this->test->invoices[$invoiceId] ?? 'open', 'amount_paid' => 0, 'payment_intent' => "pi_{$invoiceId}", 'failure' => null];
            }

            public function voidInvoice(string $invoiceId): void
            {
                $this->test->voided[] = $invoiceId;
                $this->test->invoices[$invoiceId] = 'void';
            }

            public function removeCard(string $paymentMethodId): void {}
        });
    }

    /**
     * A guest presses Reserve on 1 Feb to 8 Mar 2027. No card, nothing charged.
     */
    private function apply(string $email): Booking
    {
        $guest = User::factory()->create(['email' => $email, 'stripe_customer_id' => 'cus_'.Str::random(4)]);

        $this->actingAs($guest)->postJson('/api/bookings', $this->reserveDetails())
            ->assertCreated()
            ->assertJsonPath('client_secret', null)
            ->assertJsonPath('application_url', fn ($url) => str_contains($url, 'signature='));

        return Booking::where('user_id', $guest->id)->firstOrFail();
    }

    private function reserveDetails(): array
    {
        return [
            'property_id' => $this->property->id, 'check_in' => '2027-02-01', 'check_out' => '2027-03-08',
            'adults' => 2, 'trip_reason' => 'Work', 'pledge' => true, 'terms_accepted' => true,
        ];
    }

    private function withApplication(Booking $booking): Booking
    {
        RentalApplication::create([
            'application_id' => Str::random(32), 'booking_id' => $booking->id, 'property_id' => $booking->property_id,
            'first_name' => 'Ana', 'last_name' => 'Silva', 'email' => $booking->guest_email, 'phone' => '555', 'apartment' => 'A', 'agreed_at' => now(), 'signature_path' => 'signatures/test.png',
        ]);

        return $booking;
    }

    private function approve(Booking $booking)
    {
        return $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/accept");
    }

    public function test_reserving_a_long_stay_charges_nothing_and_holds_nothing(): void
    {
        $booking = $this->apply('ana@example.com');

        $this->assertSame(Booking::STATUS_APPLIED, $booking->status);
        $this->assertNull($booking->expires_at);
        $this->assertSame(0, $booking->amountPaid());
        $this->assertSame([], $this->invoices);
        $this->assertSame(['move_in'], $booking->payments()->where('kind', '!=', 'rent')->pluck('kind')->all());
        $this->assertSame('scheduled', $booking->payments()->where('kind', 'move_in')->value('status'));
        $this->assertTrue(app(Availability::class)->check($this->property, Carbon::parse('2027-02-01'), Carbon::parse('2027-03-08'))['available']);
        Bus::assertNotDispatched(CreateHospitableReservation::class);
        Mail::assertQueued(ApplicationReceived::class, fn ($mail) => $mail->hasTo('ana@example.com'));
        // Staff hear about it once the rental application is sent, not now.
        Mail::assertNotQueued(StaffBookingAlert::class);

        // The ID goes in with the application, so My Bookings doesn't ask for it separately.
        $this->actingAs($booking->user)->getJson('/api/me/bookings')
            ->assertJsonPath('0.needs_verification', false)
            ->assertJsonPath('0.needs_application', true);
        $this->actingAs($booking->user)
            ->getJson("/api/me/bookings/{$booking->reference}/application-link")
            ->assertOk()
            ->assertJsonPath('url', fn ($url) => str_contains($url, 'signature='));

        // Pressing Reserve again is the same application.
        $this->actingAs($booking->user)->postJson('/api/bookings', $this->reserveDetails())->assertCreated();
        $this->assertSame(1, Booking::where('user_id', $booking->user_id)->count());

        // Until the application is in, there's nothing for staff to review.
        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=application_to_review')->assertJsonCount(0, 'data');
        $this->withApplication($booking);
        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=application_to_review')->assertJsonCount(1, 'data');

        // A second guest can apply for the same dates.
        $this->assertSame(Booking::STATUS_APPLIED, $this->apply('ben@example.com')->status);
    }

    public function test_approving_needs_the_rental_application(): void
    {
        $this->approve($this->apply('ana@example.com'))->assertStatus(422);
    }

    public function test_approval_emails_the_payment_link_and_the_first_payer_gets_the_stay(): void
    {
        $ana = $this->withApplication($this->apply('ana@example.com'));
        $ben = $this->apply('ben@example.com');
        $guest = User::find($ana->user_id);

        $this->approve($ana)->assertOk()->assertJsonPath('status', Booking::STATUS_APPROVED);
        $this->assertSame([], $this->invoices); // nothing charged automatically
        $this->assertNotNull($ana->fresh()->verified_at); // the ID was part of the application
        Mail::assertQueued(ApplicationApproved::class, fn ($mail) => $mail->hasTo('ana@example.com'));

        // The move-in payment includes the application fee.
        $this->actingAs($guest)->getJson("/api/me/bookings/{$ana->reference}/move-in")
            ->assertOk()
            ->assertJsonPath('blocker', null)
            ->assertJsonPath('payment.items', fn ($items) => collect($items)->firstWhere('key', 'application_fee')['amount'] === 5000);

        $secret = $this->actingAs($guest)->postJson("/api/me/bookings/{$ana->reference}/move-in", ['payment_method_id' => 'pm_new_card'])
            ->assertOk()
            ->json('client_secret');
        // While paying, the dates are held.
        $this->assertFalse(app(Availability::class)->check($this->property, Carbon::parse('2027-02-01'), Carbon::parse('2027-03-08'))['available']);

        $this->invoices[substr($secret, strlen('secret_'))] = 'paid';
        $this->actingAs($guest)->postJson("/api/me/bookings/{$ana->reference}/move-in/confirm")
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_BOOKED);
        $this->assertSame('pm_new_card', $ana->fresh()->stripe_payment_method_id);
        $this->assertSame(Booking::STATUS_DATES_TAKEN, $ben->fresh()->status);
        Bus::assertDispatched(CreateHospitableReservation::class, fn ($job) => $job->bookingId === $ana->id);

        // Ben's page says the dates are gone and paying is refused.
        $this->actingAs(User::find($ben->user_id))->getJson("/api/me/bookings/{$ben->reference}/move-in")->assertJsonPath('blocker', 'dates_taken');
    }

    public function test_an_unpaid_approval_lapses_and_staff_can_approve_again(): void
    {
        $ana = $this->withApplication($this->apply('ana@example.com'));
        $this->approve($ana)->assertOk();

        $this->travel(47)->hours();
        $this->artisan('bookings:lapse-approvals')->assertSuccessful();
        $this->assertSame(Booking::STATUS_APPROVED, $ana->fresh()->status);

        $this->travel(2)->hours();
        $this->artisan('bookings:lapse-approvals')->assertSuccessful();
        $this->assertSame(Booking::STATUS_APPROVAL_LAPSED, $ana->fresh()->status);
        $this->actingAs(User::find($ana->user_id))->postJson("/api/me/bookings/{$ana->reference}/move-in", ['payment_method_id' => 'pm_x'])
            ->assertStatus(409);

        $this->approve($ana)->assertOk()->assertJsonPath('status', Booking::STATUS_APPROVED);
    }

    public function test_rejecting_a_candidate_charges_nothing(): void
    {
        $ana = $this->apply('ana@example.com');

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$ana->id}/reject")
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_CANCELLED)
            ->assertJsonPath('refund_due', null);
    }

    public function test_dates_booked_elsewhere_close_the_application_on_approval(): void
    {
        $ana = $this->withApplication($this->apply('ana@example.com'));
        Booking::create([
            'property_id' => $this->property->id, 'source' => Booking::SOURCE_HOSPITABLE, 'status' => Booking::STATUS_BOOKED,
            'check_in' => '2027-02-10', 'check_out' => '2027-02-15',
        ]);

        $this->approve($ana)->assertStatus(422);
        $this->assertSame(Booking::STATUS_DATES_TAKEN, $ana->fresh()->status);
    }

    public function test_staff_see_the_other_candidates_and_the_approval_window_is_a_rule(): void
    {
        $ana = $this->apply('ana@example.com');
        $ben = $this->apply('ben@example.com');

        $this->actingAs($this->staff)->getJson("/api/a/bookings/{$ana->id}")
            ->assertJsonPath('is_candidate', true)
            ->assertJsonPath('other_candidates.0.reference', $ben->reference);

        $this->actingAs($this->staff)->postJson('/api/a/settings/rules', ['verification_hours' => 24, 'non_refundable_percent' => 10, 'approval_hours' => 72])
            ->assertOk()
            ->assertJsonPath('approval_hours', 72);
    }
}
