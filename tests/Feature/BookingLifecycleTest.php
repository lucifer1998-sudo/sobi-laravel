<?php

namespace Tests\Feature;

use App\Mail\Bookings\BookingLapsed;
use App\Mail\Bookings\RentReminder;
use App\Mail\Bookings\ScheduledPaymentFailed;
use App\Mail\Bookings\StaffBookingAlert;
use App\Mail\Bookings\VerificationRequest;
use App\Models\Booking;
use App\Models\Payment;
use App\Models\Property;
use App\Models\Setting;
use App\Models\User;
use App\Services\BookingVerification;
use App\Services\StripeBilling;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BookingLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $guest;

    private User $staff;

    /** What the fake Stripe does when a scheduled invoice is charged. */
    public string $payOutcome = 'paid';

    /** @var array<int, string> */
    public array $stripeCalls = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        Mail::fake();
        Storage::fake('local');
        Http::fake(['*' => Http::response(['data' => ['days' => []]])]);

        config([
            'mail.admin_address' => 'team@sobi.test',
            'services.frontend.url' => 'http://sobi.test',
            'services.hospitable.writes_enabled' => false,
        ]);

        Role::create(['name' => 'staff']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->guest = User::factory()->create(['stripe_customer_id' => 'cus_guest']);
        $this->property = Property::factory()->create();

        $test = $this;
        $this->app->instance(StripeBilling::class, new class($test) extends StripeBilling
        {
            public function __construct(private BookingLifecycleTest $test) {}

            public function invoiceFor(Booking $booking, Payment $payment, bool $applyDiscount): array
            {
                $this->test->stripeCalls[] = "invoice:{$payment->sequence}:".($applyDiscount ? 'discount' : 'no-discount');

                return ['invoice_id' => "in_{$payment->id}", 'client_secret' => null, 'status' => 'open'];
            }

            public function payInvoice(string $invoiceId, string $paymentMethodId): string
            {
                if ($this->test->payOutcome === 'declined') {
                    throw new \RuntimeException('Your card was declined.');
                }

                return 'paid';
            }

            public function invoiceStatus(string $invoiceId): array
            {
                return ['status' => 'paid', 'amount_paid' => 0, 'payment_intent' => 'pi_later', 'failure' => null];
            }

            public function processingFee(string $paymentIntentId): int
            {
                $this->test->stripeCalls[] = "fee:{$paymentIntentId}";

                return 1509; // 2.9% + 30c of $510
            }
        });
    }

    /**
     * A paid Sobi booking: $510 paid at checkout, and optionally a later
     * scheduled payment.
     */
    private function paidBooking(array $changes = [], ?array $later = null): Booking
    {
        $booking = Booking::create(array_merge([
            'property_id' => $this->property->id,
            'user_id' => $this->guest->id,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => '2026-10-20',
            'check_out' => '2026-10-23',
            'guest_name' => 'Ana Silva',
            'guest_email' => 'ana@example.com',
            'guest_locale' => 'es',
            'status' => Booking::STATUS_RESERVED,
            'expires_at' => now()->addDay(),
            'total' => 51000,
            'stripe_payment_method_id' => 'pm_saved',
            'price_breakdown' => ['refundable_deposit' => 0],
        ], $changes));

        $booking->payments()->create(['sequence' => 1, 'kind' => 'first', 'status' => 'paid', 'amount' => 51000, 'paid_at' => now()]);

        if ($later) {
            $booking->payments()->create(array_merge(['sequence' => 2, 'kind' => 'installment', 'status' => 'scheduled'], $later));
        }

        return $booking;
    }

    private function signedApiUrl(Booking $booking): string
    {
        $pageUrl = app(BookingVerification::class)->uploadUrl($booking);
        parse_str(parse_url($pageUrl, PHP_URL_QUERY), $query);

        return "/api/verification/{$booking->reference}?expires={$query['expires']}&signature={$query['signature']}";
    }

    public function test_the_verification_email_goes_to_the_guest_in_their_language_with_a_signed_link(): void
    {
        $booking = $this->paidBooking();

        app(BookingVerification::class)->sendRequest($booking);

        Mail::assertQueued(VerificationRequest::class, function (VerificationRequest $mail) use ($booking) {
            return $mail->hasTo('ana@example.com')
                && $mail->locale === 'es'
                && str_starts_with($mail->uploadUrl, "http://sobi.test/es/verify?reference={$booking->reference}&expires=")
                && str_contains($mail->uploadUrl, 'signature=');
        });
        $this->assertNotNull($booking->fresh()->verification_requested_at);
    }

    public function test_staff_can_reword_the_verification_email_per_language(): void
    {
        Setting::put('verification_email', ['es' => ['subject' => 'Documento para {reference}', 'body' => "Hola {name}.\n\nSube tu documento."]]);
        $booking = $this->paidBooking();

        app()->setLocale('es');
        $mail = new VerificationRequest($booking->load('property'), 'http://sobi.test/es/verify');

        $mail->assertHasSubject("Documento para {$booking->reference}");
        $mail->assertSeeInHtml('Hola Ana Silva.');
    }

    public function test_the_signed_link_shows_the_booking_and_refuses_tampering_or_lateness(): void
    {
        $booking = $this->paidBooking();
        $url = $this->signedApiUrl($booking);

        $this->getJson($url)->assertOk()->assertJsonPath('reference', $booking->reference)->assertJsonPath('documents_received', 0);
        $this->getJson(str_replace('signature=', 'signature=x', $url))->assertForbidden();
        $this->getJson("/api/verification/{$booking->reference}")->assertForbidden();

        $this->travel(25)->hours();
        $this->getJson($url)->assertForbidden();
    }

    public function test_uploading_stores_the_documents_privately_and_tells_staff_once(): void
    {
        $booking = $this->paidBooking();
        $url = $this->signedApiUrl($booking);

        $this->post($url, ['documents' => [UploadedFile::fake()->image('passport.jpg')]], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('received', 1);
        $this->post($url, ['documents' => [UploadedFile::fake()->create('back.pdf', 200, 'application/pdf')]], ['Accept' => 'application/json'])
            ->assertOk();

        $documents = $booking->verificationDocuments()->get();
        $this->assertCount(2, $documents);
        Storage::disk('local')->assertExists($documents[0]->path);
        $this->assertNotNull($booking->fresh()->verification_submitted_at);
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::VERIFICATION_SUBMITTED && $mail->hasTo('team@sobi.test'));
        Mail::assertQueuedCount(1);

        $this->post($url, ['documents' => [UploadedFile::fake()->create('notes.exe', 10)]], ['Accept' => 'application/json'])
            ->assertStatus(422);
    }

    public function test_staff_see_the_documents_and_verifying_books_the_stay_and_closes_the_link(): void
    {
        $booking = $this->paidBooking();
        $url = $this->signedApiUrl($booking);
        $this->post($url, ['documents' => [UploadedFile::fake()->image('passport.jpg')]], ['Accept' => 'application/json'])->assertOk();

        $detail = $this->actingAs($this->staff)->getJson("/api/a/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonCount(1, 'documents')
            ->json();
        $this->actingAs($this->staff)->get("/api/a/bookings/{$booking->id}/documents/{$detail['documents'][0]['id']}")->assertOk();

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/verify")
            ->assertOk()->assertJsonPath('status', Booking::STATUS_BOOKED);

        $this->post($url, ['documents' => [UploadedFile::fake()->image('again.jpg')]], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_an_unverified_booking_lapses_frees_the_dates_and_flags_the_refund(): void
    {
        $lapsing = $this->paidBooking([], ['due_date' => '2026-10-10', 'amount' => 20000]);
        $verified = $this->paidBooking(['check_in' => '2026-11-01', 'check_out' => '2026-11-04', 'verified_at' => now(), 'status' => Booking::STATUS_BOOKED]);
        $fromAirbnb = Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-11-10', 'check_out' => '2026-11-12', 'status' => 'booked', 'expires_at' => now()]);

        $this->travel(25)->hours();
        $this->artisan('bookings:expire-unverified')->assertSuccessful();

        $lapsing->refresh();
        $this->assertSame(Booking::STATUS_EXPIRED, $lapsing->status);
        $this->assertSame(45900, $lapsing->refund_due); // $510 paid, 10% kept
        $this->assertSame('cancelled', $lapsing->payments()->where('sequence', 2)->value('status'));
        $this->assertSame(0, Booking::holdingNightsBetween('2026-10-20', '2026-10-23')->count());
        $this->assertSame(Booking::STATUS_BOOKED, $verified->fresh()->status);
        $this->assertSame('booked', $fromAirbnb->fresh()->status);

        Mail::assertQueued(BookingLapsed::class, fn ($mail) => $mail->hasTo('ana@example.com') && $mail->locale === 'es');
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::REFUND_DUE);
    }

    public function test_a_refund_has_stripes_processing_fee_taken_off_and_remembers_it(): void
    {
        $lapsing = $this->paidBooking();
        $lapsing->payments()->update(['stripe_payment_intent_id' => 'pi_first']);

        $this->travel(25)->hours();
        $this->artisan('bookings:expire-unverified')->assertSuccessful();

        $this->assertSame(45900 - 1509, $lapsing->fresh()->refund_due); // $510 paid, 10% kept, less Stripe's fee
        $this->assertSame(1509, $lapsing->payments()->first()->stripe_fee);
        $this->assertSame(['fee:pi_first'], $this->stripeCalls);
    }

    public function test_a_rejected_booking_is_refunded_in_full_less_stripes_fee(): void
    {
        $booking = $this->paidBooking(['status' => Booking::STATUS_PENDING_REVIEW]);
        $booking->payments()->update(['stripe_payment_intent_id' => 'pi_first']);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/reject")
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_CANCELLED)
            ->assertJsonPath('refund_due', 51000 - 1509);
    }

    public function test_staff_record_the_refund_once_and_the_list_filters_on_it(): void
    {
        $booking = $this->paidBooking(['status' => Booking::STATUS_EXPIRED, 'refund_due' => 45900]);

        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=refund_due')
            ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.attention', ['refund_due']);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/mark-refunded")->assertOk();
        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/mark-refunded")->assertStatus(422);
        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=refund_due')->assertJsonPath('total', 0);
    }

    public function test_a_deposit_is_flagged_after_check_out_until_staff_return_it(): void
    {
        $booking = $this->paidBooking(['status' => Booking::STATUS_BOOKED, 'verified_at' => now(), 'price_breakdown' => ['refundable_deposit' => 100000]]);

        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=deposit_to_return')->assertJsonPath('total', 0);

        $this->travelTo(Carbon::parse('2026-10-24 10:00'));
        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=deposit_to_return')->assertJsonPath('total', 1);
        $this->actingAs($this->staff)->getJson("/api/a/bookings/{$booking->id}")->assertJsonPath('refundable_deposit', 100000);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/mark-deposit-returned")->assertOk();
        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=deposit_to_return')->assertJsonPath('total', 0);
    }

    public function test_due_payments_are_charged_with_the_saved_card(): void
    {
        $booking = $this->paidBooking(['verified_at' => now(), 'status' => Booking::STATUS_BOOKED, 'price_breakdown' => ['discount' => ['percent_off' => 10]]], ['due_date' => '2026-10-05', 'amount' => 20000]);

        $this->artisan('bookings:charge-due')->assertSuccessful();
        $this->assertSame('scheduled', $booking->payments()->where('sequence', 2)->value('status')); // not due yet

        $this->travelTo(Carbon::parse('2026-10-05 10:00'));
        $this->artisan('bookings:charge-due')->assertSuccessful();

        $payment = $booking->payments()->where('sequence', 2)->first();
        $this->assertSame(Payment::STATUS_PAID, $payment->status);
        $this->assertSame('pi_later', $payment->stripe_payment_intent_id);
        $this->assertSame(['invoice:2:discount'], $this->stripeCalls);
    }

    public function test_a_declined_scheduled_payment_is_marked_and_both_sides_are_told(): void
    {
        $booking = $this->paidBooking(['verified_at' => now(), 'status' => Booking::STATUS_BOOKED], ['due_date' => '2026-10-01', 'amount' => 20000]);
        $this->payOutcome = 'declined';

        $this->artisan('bookings:charge-due')->assertSuccessful();

        $payment = $booking->payments()->where('sequence', 2)->first();
        $this->assertSame(Payment::STATUS_FAILED, $payment->status);
        $this->assertSame('Your card was declined.', $payment->failure_message);
        Mail::assertQueued(ScheduledPaymentFailed::class, fn ($mail) => $mail->hasTo('ana@example.com'));
        Mail::assertQueued(StaffBookingAlert::class, fn ($mail) => $mail->kind === StaffBookingAlert::PAYMENT_FAILED);

        $this->actingAs($this->staff)->getJson('/api/a/bookings?attention=payment_failed')->assertJsonPath('total', 1);
    }

    /** A long stay with one month's rent still to charge. */
    private function bookingWithRentDue(string $dueDate): Booking
    {
        return $this->paidBooking(
            ['verified_at' => now(), 'status' => Booking::STATUS_BOOKED, 'check_in' => '2026-10-20', 'check_out' => '2026-12-20'],
            ['kind' => Payment::KIND_RENT, 'due_date' => $dueDate, 'amount' => 245000],
        );
    }

    private function rentEmails(): array
    {
        return Mail::queued(RentReminder::class)->map(fn (RentReminder $mail) => $mail->stage)->values()->all();
    }

    public function test_rent_reminders_go_a_week_and_three_days_before_once_each(): void
    {
        $booking = $this->bookingWithRentDue('2026-11-01');

        $this->travelTo(Carbon::parse('2026-10-24 14:00')); // 8 days before
        $this->artisan('bookings:rent-reminders')->assertSuccessful();
        $this->assertSame([], $this->rentEmails());

        $this->travelTo(Carbon::parse('2026-10-25 14:00')); // a week before
        $this->artisan('bookings:rent-reminders')->assertSuccessful();
        $this->artisan('bookings:rent-reminders')->assertSuccessful();
        $this->assertSame([RentReminder::WEEK], $this->rentEmails());

        $this->travelTo(Carbon::parse('2026-10-29 14:00')); // three days before
        $this->artisan('bookings:rent-reminders')->assertSuccessful();
        $this->assertSame([RentReminder::WEEK, RentReminder::DAYS], $this->rentEmails());

        Mail::assertQueued(RentReminder::class, fn ($mail) => $mail->hasTo('ana@example.com') && $mail->locale === 'es');
        Mail::assertNotQueued(StaffBookingAlert::class);
        $this->assertNotNull($booking->payments()->where('sequence', 2)->value('reminder_3_sent_at'));
    }

    public function test_rent_booked_less_than_a_week_ahead_only_gets_the_three_day_reminder(): void
    {
        $this->bookingWithRentDue('2026-10-03');

        $this->artisan('bookings:rent-reminders')->assertSuccessful();
        $this->artisan('bookings:rent-reminders')->assertSuccessful();

        $this->assertSame([RentReminder::DAYS], $this->rentEmails());
    }

    public function test_failed_rent_is_retried_on_day_3_and_day_5_then_left_to_staff(): void
    {
        $booking = $this->bookingWithRentDue('2026-10-01');
        $this->payOutcome = 'declined';
        $rent = fn () => $booking->payments()->where('sequence', 2)->first();

        $this->artisan('bookings:charge-due')->assertSuccessful(); // the due date
        Mail::assertQueued(ScheduledPaymentFailed::class);
        $this->assertSame(1, $rent()->attempts);

        $this->travelTo(Carbon::parse('2026-10-02 10:00')); // too early to retry
        $this->artisan('bookings:charge-due')->assertSuccessful();
        $this->assertSame(1, $rent()->attempts);

        $this->travelTo(Carbon::parse('2026-10-03 10:00')); // day 3, the due date being day 1
        $this->artisan('bookings:charge-due')->assertSuccessful();
        $this->assertSame(2, $rent()->attempts);
        $this->assertSame([RentReminder::OVERDUE], $this->rentEmails());

        $this->travelTo(Carbon::parse('2026-10-05 10:00')); // day 5
        $this->artisan('bookings:charge-due')->assertSuccessful();
        $this->assertSame(3, $rent()->attempts);
        $this->assertSame([RentReminder::OVERDUE, RentReminder::FINAL], $this->rentEmails());

        $this->travelTo(Carbon::parse('2026-10-20 10:00')); // no more automatic attempts
        $this->artisan('bookings:charge-due')->assertSuccessful();
        $this->assertSame(3, $rent()->attempts);
        $this->assertSame(Payment::STATUS_FAILED, $rent()->status);
        $this->assertSame(Booking::STATUS_BOOKED, $booking->fresh()->status); // staff decide

        $alerts = Mail::queued(StaffBookingAlert::class)->filter(fn ($mail) => $mail->kind === StaffBookingAlert::PAYMENT_FAILED);
        $this->assertCount(3, $alerts);
        $this->assertStringContainsString('last automatic attempt', $alerts->last()->render());
    }

    public function test_a_retry_that_goes_through_marks_the_rent_paid(): void
    {
        $booking = $this->bookingWithRentDue('2026-10-01');
        $this->payOutcome = 'declined';
        $this->artisan('bookings:charge-due')->assertSuccessful();

        $this->payOutcome = 'paid';
        $this->travelTo(Carbon::parse('2026-10-03 10:00'));
        $this->artisan('bookings:charge-due')->assertSuccessful();

        $this->assertSame(Payment::STATUS_PAID, $booking->payments()->where('sequence', 2)->value('status'));
        $this->assertSame([], $this->rentEmails());
    }

    public function test_instalments_on_short_stays_are_not_retried(): void
    {
        $booking = $this->paidBooking(['verified_at' => now(), 'status' => Booking::STATUS_BOOKED], ['due_date' => '2026-10-01', 'amount' => 20000]);
        $this->payOutcome = 'declined';
        $this->artisan('bookings:charge-due')->assertSuccessful();

        $this->travelTo(Carbon::parse('2026-10-03 10:00'));
        $this->artisan('bookings:charge-due')->assertSuccessful();

        $this->assertSame(1, $booking->payments()->where('sequence', 2)->value('attempts'));
    }

    public function test_staff_reword_the_rent_reminders_and_guest_emails(): void
    {
        $this->actingAs($this->staff)->getJson('/api/a/settings/emails')
            ->assertJsonPath('*.key', ['verification', 'application_received', 'application_approved', 'booking_confirmed', 'zelle_instructions', 'zelle_rent_due', 'condition_statement', 'condition_statement_signed', 'review_request', 'review_reminder', 'review_final', 'lapsed', 'payment_failed', 'rent_week', 'rent_days', 'rent_overdue', 'rent_final']);
        $this->actingAs($this->staff)->getJson('/api/a/settings/emails/rent_week')
            ->assertJsonPath('sample.{amount}', '$2,450')
            ->assertJsonMissingPath('sample.{deadline}');

        $this->actingAs($this->staff)->postJson('/api/a/settings/emails/rent_week', [
            'wording' => ['es' => ['subject' => 'Alquiler {amount} el {due_date}', 'body' => 'Hola {name}']],
        ])->assertOk();

        $this->bookingWithRentDue('2026-10-08');
        $this->artisan('bookings:rent-reminders')->assertSuccessful();

        $mail = Mail::queued(RentReminder::class)->first();
        app()->setLocale('es');
        $this->assertStringStartsWith('Alquiler $2,450 el ', $mail->envelope()->subject);
    }

    public function test_staff_change_the_rules_in_settings(): void
    {
        $this->actingAs($this->staff)->postJson('/api/a/settings/rules', ['verification_hours' => 48, 'non_refundable_percent' => 15])
            ->assertOk()
            ->assertJsonPath('verification_hours', 48);

        $this->assertSame(15, Setting::get('non_refundable_percent'));
        $this->actingAs($this->guest)->getJson('/api/a/settings/rules')->assertForbidden();
    }

    public function test_staff_reword_the_verification_email_per_language(): void
    {
        $this->actingAs($this->staff)->getJson('/api/a/settings/emails')
            ->assertOk()
            ->assertJsonPath('0.key', 'verification')
            ->assertJsonPath('0.customised_locales', []);

        $this->actingAs($this->staff)->postJson('/api/a/settings/emails/verification', [
            'wording' => ['en' => ['subject' => 'ID please: {reference}', 'body' => 'Hello {name}']],
        ])->assertOk()
            ->assertJsonPath('wording.en.subject', 'ID please: {reference}')
            ->assertJsonPath('wording.fr.subject', '')
            ->assertJsonPath('placeholders.{reference}', 'Booking reference');

        $this->actingAs($this->staff)->getJson('/api/a/settings/emails')->assertJsonPath('0.customised_locales', ['en']);
        $this->actingAs($this->staff)->getJson('/api/a/settings/emails/unknown')->assertNotFound();

        // The email itself uses the new wording.
        $booking = $this->paidBooking(['guest_locale' => 'en']);
        app(BookingVerification::class)->sendRequest($booking);
        Mail::assertQueued(VerificationRequest::class, fn ($mail) => $mail->envelope()->subject === "ID please: {$booking->reference}");
    }

    public function test_guests_can_get_a_fresh_verification_link_from_my_bookings(): void
    {
        $booking = $this->paidBooking();

        $this->actingAs($this->guest)->getJson('/api/me/bookings')->assertJsonPath('0.needs_verification', true);
        $link = $this->actingAs($this->guest)->getJson("/api/me/bookings/{$booking->reference}/verification-link")->assertOk()->json('url');

        $this->assertStringContainsString("/es/verify?reference={$booking->reference}", $link);
    }
}
