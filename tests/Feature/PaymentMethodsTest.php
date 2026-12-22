<?php

namespace Tests\Feature;

use App\Jobs\CreateHospitableReservation;
use App\Mail\Bookings\BookingConfirmed;
use App\Mail\Bookings\RentReminder;
use App\Mail\Bookings\ScheduledPaymentFailed;
use App\Mail\Bookings\StaffBookingAlert;
use App\Mail\Bookings\VerificationRequest;
use App\Mail\Bookings\ZelleInstructions;
use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Payment;
use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Models\RentalApplication;
use App\Models\User;
use App\Services\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class PaymentMethodsTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $staff;

    private User $guest;

    /** @var array<string, string> Invoice id => status. */
    public array $invoices = [];

    /** @var array<int, string> */
    public array $paidWith = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        config([
            'services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token',
            'services.stripe.webhook_secret' => 'whsec_test', 'mail.admin_address' => 'staff@sobi.test',
        ]);
        Http::fake(['*' => Http::response(['data' => ['days' => []]])]);
        Mail::fake();
        Bus::fake([CreateHospitableReservation::class]);

        Role::create(['name' => 'staff']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->guest = User::factory()->create(['email' => 'ana@example.com', 'stripe_customer_id' => 'cus_ana']);

        $this->property = Property::factory()->create();
        PropertyBookingSettings::create([
            'property_id' => $this->property->id,
            'application_fee' => 5000,
            'payment_methods' => ['short' => ['ach' => true], 'long' => ['ach' => true, 'zelle' => true]],
            'zelle_details' => ['recipient' => 'Sobi Rentals LLC', 'handle' => 'pay@sobirentals.com', 'note' => ''],
        ]);
        $date = Carbon::parse('2026-10-01');
        for ($i = 0; $i < 250; $i++) {
            CalendarDay::create([
                'property_id' => $this->property->id, 'date' => $date->toDateString(), 'available' => true,
                'price' => 10000, 'currency' => 'USD', 'min_stay' => 1, 'synced_at' => now(),
            ]);
            $date->addDay();
        }

        $test = $this;
        $this->app->instance(StripeBilling::class, new class($test) extends StripeBilling
        {
            public function __construct(private PaymentMethodsTest $test) {}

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
                $this->test->paidWith[] = $paymentMethodId;

                return str_starts_with($paymentMethodId, 'pm_bank') ? 'processing' : 'paid';
            }

            public function invoiceStatus(string $invoiceId): array
            {
                return ['status' => $this->test->invoices[$invoiceId] ?? 'open', 'amount_paid' => 0, 'payment_intent' => "pi_{$invoiceId}", 'failure' => null];
            }

            public function voidInvoice(string $invoiceId): void
            {
                $this->test->invoices[$invoiceId] = 'void';
            }

            public function removeCard(string $paymentMethodId): void {}
        });
    }

    private function checkout(string $checkIn, string $checkOut, string $paymentMethodId, ?User $guest = null)
    {
        return $this->actingAs($guest ?? $this->guest)->postJson('/api/bookings', [
            'property_id' => $this->property->id, 'check_in' => $checkIn, 'check_out' => $checkOut,
            'adults' => 2, 'trip_reason' => 'Work', 'pledge' => true, 'terms_accepted' => true,
            'payment_method_id' => $paymentMethodId,
        ]);
    }

    private function webhook(string $type, string $invoiceId): void
    {
        $payload = json_encode(['id' => 'evt_'.Str::random(6), 'object' => 'event', 'type' => $type, 'data' => ['object' => ['id' => $invoiceId, 'object' => 'invoice']]]);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_test');

        $this->call('POST', '/api/webhooks/stripe', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}"], $payload)->assertOk();
    }

    public function test_listing_settings_decide_which_methods_a_stay_can_use(): void
    {
        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/booking-settings")
            ->assertJsonPath('payment_methods.long.zelle', true)
            ->assertJsonPath('zelle_details.handle', 'pay@sobirentals.com')
            ->assertJsonPath('zelle_min_nights', 60);

        $quote = fn ($in, $out) => $this->postJson("/api/properties/{$this->property->id}/quote", ['check_in' => $in, 'check_out' => $out, 'adults' => 2])->json('payment_options');

        $this->assertSame(['card' => true, 'ach' => true, 'zelle' => false], $quote('2026-10-10', '2026-10-13'));
        $this->assertSame(['card' => true, 'ach' => true, 'zelle' => false], $quote('2027-01-01', '2027-02-15')); // 45 nights
        $this->assertSame(['card' => true, 'ach' => true, 'zelle' => true], $quote('2027-01-01', '2027-03-05')); // 63 nights

        // Zelle needs the listing's Zelle email or phone.
        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/booking-settings", [
            'payment_methods' => ['short' => ['ach' => true], 'long' => ['ach' => true, 'zelle' => true]],
            'zelle_details' => ['recipient' => 'Owner', 'handle' => '', 'note' => ''],
        ])->assertJsonValidationErrors('zelle_details.handle');
        PropertyBookingSettings::where('property_id', $this->property->id)->update(['zelle_details' => null]);
        $this->assertFalse($quote('2027-01-01', '2027-03-05')['zelle']);
        PropertyBookingSettings::where('property_id', $this->property->id)->update(['zelle_details' => json_encode(['handle' => 'owner@example.com'])]);
        $this->assertTrue($quote('2027-01-01', '2027-03-05')['zelle']);

        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/booking-settings", ['payment_methods' => ['short' => ['ach' => false], 'long' => ['ach' => false, 'zelle' => false]]])
            ->assertOk()
            ->assertJsonPath('payment_methods.short.ach', false);
        $this->assertSame(['card' => true, 'ach' => false, 'zelle' => false], $quote('2027-01-01', '2027-03-05'));
    }

    public function test_a_short_stay_paid_by_bank_is_confirmed_while_the_debit_clears(): void
    {
        $this->checkout('2026-10-10', '2026-10-13', 'pm_bank_1')
            ->assertCreated()
            ->assertJsonPath('client_secret', null)
            ->assertJsonPath('booking.status', Booking::STATUS_RESERVED);

        $first = Payment::where('sequence', 1)->firstOrFail();
        $this->assertSame(Payment::STATUS_PROCESSING, $first->status);
        $this->assertSame('us_bank_account', $first->booking->payment_method_type);
        Bus::assertDispatched(CreateHospitableReservation::class);

        // Days later the bank confirms it.
        $this->invoices[$first->stripe_invoice_id] = 'paid';
        $this->webhook('invoice.paid', $first->stripe_invoice_id);
        $this->assertSame(Payment::STATUS_PAID, $first->fresh()->status);
    }

    public function test_a_returned_bank_debit_tells_the_guest_how_to_pay_another_way(): void
    {
        $this->checkout('2026-10-10', '2026-10-13', 'pm_bank_1')->assertCreated();
        $first = Payment::where('sequence', 1)->firstOrFail();

        $this->webhook('invoice.payment_failed', $first->stripe_invoice_id);

        $this->assertSame(Payment::STATUS_FAILED, $first->fresh()->status);
        Mail::assertQueued(ScheduledPaymentFailed::class, fn ($mail) => $mail->hasTo('ana@example.com')
            && str_contains($mail->render(), '/pay?payment=1'));
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::PAYMENT_FAILED);

        // The guest pays it by card from the link, and the card pays from now on.
        $booking = $first->booking;
        $this->actingAs($this->guest)->getJson("/api/me/bookings/{$booking->reference}/payments/1")->assertJsonPath('blocker', null);
        $secret = $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/payments/1", ['payment_method_id' => 'pm_card_2'])
            ->assertOk()->json('client_secret');
        $this->invoices[substr($secret, strlen('secret_'))] = 'paid';
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/payments/1/confirm")->assertOk();

        $this->assertSame(Payment::STATUS_PAID, $first->fresh()->status);
        $this->assertSame(['pm_card_2', 'card'], [$booking->fresh()->stripe_payment_method_id, $booking->fresh()->payment_method_type]);
    }

    public function test_bank_accounts_are_refused_where_the_listing_does_not_take_them(): void
    {
        PropertyBookingSettings::where('property_id', $this->property->id)->update(['payment_methods' => json_encode(['short' => ['ach' => false]])]);

        $this->checkout('2026-10-10', '2026-10-13', 'pm_bank_1')->assertJsonPath('errors.payment_code.0', 'card_only');
    }

    /** An approved 63-night candidate, ready to pay the move-in payment. */
    private function approvedCandidate(?User $guest = null): Booking
    {
        $guest ??= $this->guest;
        $this->checkout('2027-01-01', '2027-03-05', 'pm_card_1', $guest)->assertCreated();
        $booking = Booking::where('user_id', $guest->id)->latest('id')->firstOrFail();
        RentalApplication::create([
            'application_id' => Str::random(32), 'booking_id' => $booking->id, 'property_id' => $booking->property_id,
            'first_name' => 'A', 'last_name' => 'B', 'email' => $guest->email, 'phone' => '1', 'apartment' => 'A',
            'agreed_at' => now(), 'signature_path' => 'x.png',
        ]);
        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/accept")->assertOk()->assertJsonPath('status', Booking::STATUS_APPROVED);

        return $booking->fresh();
    }

    public function test_an_approved_guest_can_pay_the_move_in_by_bank(): void
    {
        $booking = $this->approvedCandidate();

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in", ['payment_method_id' => 'pm_bank_1'])
            ->assertOk()
            ->assertJsonPath('client_secret', null)
            ->assertJsonPath('booking.status', Booking::STATUS_BOOKED);
        $this->assertSame(Payment::STATUS_PROCESSING, $booking->payments()->where('kind', 'move_in')->value('status'));
    }

    public function test_stripes_webhooks_for_a_paid_move_in_payment_book_the_stay_once(): void
    {
        $booking = $this->approvedCandidate();
        $secret = $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in", ['payment_method_id' => 'pm_card_1'])
            ->assertOk()->json('client_secret');
        $invoiceId = substr($secret, strlen('secret_'));
        $this->invoices[$invoiceId] = 'paid';

        // Stripe sends both events for one paid invoice.
        $this->webhook('invoice.paid', $invoiceId);
        $this->webhook('invoice.payment_succeeded', $invoiceId);

        $booking->refresh();
        $this->assertSame(Booking::STATUS_BOOKED, $booking->status);
        $this->assertNull($booking->expires_at);
        $this->assertNotNull($booking->accepted_at);
        Bus::assertDispatchedTimes(CreateHospitableReservation::class, 1);
        Mail::assertNotQueued(VerificationRequest::class);
        Mail::assertQueued(BookingConfirmed::class, 1);
    }

    public function test_zelle_waits_for_staff_and_the_first_to_pay_still_wins(): void
    {
        $booking = $this->approvedCandidate();
        $this->actingAs($this->guest)->getJson("/api/me/bookings/{$booking->reference}/move-in")
            ->assertJsonPath('options.zelle', true)
            ->assertJsonPath('zelle.handle', 'pay@sobirentals.com');

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/zelle")
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_APPROVED)
            ->assertJsonPath('payment_method_type', 'zelle');
        Mail::assertQueued(ZelleInstructions::class, fn ($mail) => $mail->hasTo('ana@example.com') && str_contains($mail->render(), 'pay@sobirentals.com'));
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::ZELLE_PENDING);

        // Waiting for Zelle, the approval doesn't lapse.
        $this->travel(3)->days();
        $this->artisan('bookings:lapse-approvals')->assertSuccessful();
        $this->assertSame(Booking::STATUS_APPROVED, $booking->fresh()->status);

        $sequence = $booking->payments()->where('kind', 'move_in')->value('sequence');
        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/payments/{$sequence}/mark-paid")
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_BOOKED);
    }

    public function test_my_bookings_shows_the_zelle_wait_and_i_have_sent_it_stops_paying_twice(): void
    {
        $booking = $this->approvedCandidate();
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/zelle")->assertOk();
        $move = $booking->payments()->where('kind', 'move_in')->first();

        // Past the approval window, the guest can still pay another way.
        $this->travel(3)->days();
        $this->actingAs($this->guest)->getJson('/api/me/bookings')
            ->assertJsonPath('0.zelle.state', 'waiting')
            ->assertJsonPath('0.zelle.amount', $move->amount)
            ->assertJsonPath('0.zelle.handle', 'pay@sobirentals.com')
            ->assertJsonPath('0.can_pay', true);

        // Choosing Zelle again doesn't send the instructions twice.
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/zelle")->assertOk();
        Mail::assertQueued(ZelleInstructions::class, 1);

        // Staff can find it.
        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=zelle_to_confirm')
            ->assertJsonPath('data.0.reference', $booking->reference)
            ->assertJsonPath('data.0.attention', fn ($labels) => in_array('zelle_to_confirm', $labels, true));

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/zelle/sent")
            ->assertOk()
            ->assertJsonPath('zelle.state', 'sent')
            ->assertJsonPath('can_pay', false);
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::ZELLE_SENT && str_contains($mail->render(), $booking->reference));
        $this->actingAs($this->staff)->getJson("/api/a/bookings/{$booking->id}")
            ->assertJsonPath('payments.0.zelle_sent_at', fn ($sentAt) => $sentAt !== null);

        // Once it's sent, paying by card as well is refused.
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in", ['payment_method_id' => 'pm_card_1'])
            ->assertStatus(409);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/payments/{$move->sequence}/mark-paid")
            ->assertJsonPath('status', Booking::STATUS_BOOKED);
        $this->actingAs($this->guest)->getJson('/api/me/bookings')->assertJsonPath('0.zelle', null);
    }

    public function test_a_guest_who_chose_zelle_can_pay_by_card_instead_and_staff_are_told(): void
    {
        $booking = $this->approvedCandidate();
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/zelle")->assertOk();

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in", ['payment_method_id' => 'pm_card_1'])->assertOk();
        $this->actingAs($this->guest)->getJson('/api/me/bookings')->assertJsonPath('0.zelle', null);

        $this->invoices[$booking->payments()->where('kind', 'move_in')->value('stripe_invoice_id')] = 'paid';
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/confirm")
            ->assertJsonPath('status', Booking::STATUS_BOOKED);
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::MOVE_IN_PAID && str_contains($mail->render(), 'no Zelle transfer is coming'));
    }

    public function test_zelle_is_only_for_stays_of_60_nights_or_more(): void
    {
        $this->checkout('2027-01-01', '2027-02-15', 'pm_card_1')->assertCreated();
        $booking = Booking::firstOrFail();
        $booking->update(['status' => Booking::STATUS_APPROVED, 'approval_expires_at' => now()->addDay()]);

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/zelle")->assertJsonValidationErrors('booking');
    }

    public function test_rent_paid_by_zelle_is_reminded_never_charged_and_chased_on_day_3_and_5(): void
    {
        $booking = Booking::create([
            'property_id' => $this->property->id, 'user_id' => $this->guest->id, 'source' => Booking::SOURCE_SOBI,
            'check_in' => '2026-10-01', 'check_out' => '2026-12-20', 'stay_type' => 'monthly', 'status' => Booking::STATUS_BOOKED,
            'guest_email' => 'ana@example.com', 'payment_method_type' => 'zelle', 'total' => 1,
        ]);
        $rent = $booking->payments()->create(['sequence' => 3, 'kind' => 'rent', 'status' => 'scheduled', 'due_date' => '2026-11-01', 'amount' => 300000]);

        $this->travelTo(Carbon::parse('2026-10-25 14:00'));
        $this->artisan('bookings:rent-reminders')->assertSuccessful();
        Mail::assertQueued(RentReminder::class, fn ($mail) => $mail->stage === RentReminder::ZELLE_DUE);

        $this->travelTo(Carbon::parse('2026-11-01 10:00'));
        $this->artisan('bookings:charge-due')->assertSuccessful();
        $this->assertSame([], $this->paidWith);
        $this->assertSame('scheduled', $rent->fresh()->status);

        $this->travelTo(Carbon::parse('2026-11-03 10:00'));
        $this->artisan('bookings:charge-due')->assertSuccessful();
        Mail::assertQueued(RentReminder::class, fn ($mail) => $mail->stage === RentReminder::OVERDUE);

        $this->travelTo(Carbon::parse('2026-11-05 10:00'));
        $this->artisan('bookings:charge-due')->assertSuccessful();
        Mail::assertQueued(RentReminder::class, fn ($mail) => $mail->stage === RentReminder::FINAL);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/payments/3/mark-paid")->assertOk();
        $this->assertSame(Payment::STATUS_PAID, $rent->fresh()->status);
    }

    public function test_guests_choose_which_saved_method_pays_upcoming_payments(): void
    {
        $this->checkout('2026-10-10', '2026-10-13', 'pm_card_1')->assertCreated();
        $booking = Booking::firstOrFail();
        $booking->update(['status' => Booking::STATUS_BOOKED]);

        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/payment-method", ['payment_method_id' => 'pm_bank_9'])
            ->assertOk()
            ->assertJsonPath('payment_method_type', 'us_bank_account');
    }

    public function test_staff_set_the_zelle_details_per_listing(): void
    {
        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/booking-settings", [
            'zelle_details' => ['recipient' => ' Owner LLC ', 'handle' => '555-0100', 'note' => 'Memo please'],
        ])
            ->assertOk()
            ->assertJsonPath('zelle_details', ['recipient' => 'Owner LLC', 'handle' => '555-0100', 'note' => 'Memo please']);

        // The guest's Zelle instructions use this listing's details.
        $booking = $this->approvedCandidate();
        $this->actingAs($this->guest)->postJson("/api/me/bookings/{$booking->reference}/move-in/zelle")->assertOk();
        Mail::assertQueued(ZelleInstructions::class, fn ($mail) => str_contains($mail->render(), '555-0100') && str_contains($mail->render(), 'Owner LLC'));
    }
}
