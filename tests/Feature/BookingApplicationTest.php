<?php

namespace Tests\Feature;

use App\Mail\NewRentalApplication;
use App\Models\Booking;
use App\Models\Property;
use App\Models\User;
use App\Services\BookingApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BookingApplicationTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $guest;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        Mail::fake();
        Storage::fake('local');

        config([
            'mail.admin_address' => 'team@sobi.test',
            'services.frontend.url' => 'http://sobi.test',
            'services.hospitable.writes_enabled' => false,
        ]);

        Role::create(['name' => 'staff']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->guest = User::factory()->create();
        $this->property = Property::factory()->create(['name' => 'Chelsea Loft']);
    }

    private function longStay(array $changes = []): Booking
    {
        return Booking::create(array_merge([
            'property_id' => $this->property->id,
            'user_id' => $this->guest->id,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => '2026-11-01',
            'check_out' => '2026-12-15',
            'guest_name' => 'Ana Maria Silva',
            'guest_email' => 'ana@example.com',
            'guest_phone' => '+1 617 555 0100',
            'guest_locale' => 'es',
            'status' => Booking::STATUS_PENDING_REVIEW,
            'stay_type' => 'installments',
            'total' => 900000,
        ], $changes));
    }

    private function signedApiUrl(Booking $booking): string
    {
        $pageUrl = app(BookingApplication::class)->applyUrl($booking);
        parse_str(parse_url($pageUrl, PHP_URL_QUERY), $query);

        return "/api/booking-application/{$booking->reference}?expires={$query['expires']}&signature={$query['signature']}";
    }

    private function applicationForm(array $changes = []): array
    {
        return array_merge([
            'first_name' => 'Ana',
            'last_name' => 'Silva',
            'email' => 'ana@example.com',
            'phone' => '+1 617 555 0100',
            'apartment' => 'Whatever the browser says',
            'property_id' => 'not-the-booked-one',
            'agreed' => true,
            'signature' => 'data:image/png;base64,'.base64_encode('png'),
        ], $changes);
    }

    public function test_the_link_opens_the_wizard_in_the_guests_language_and_lasts_until_checkout(): void
    {
        $booking = $this->longStay();
        $url = app(BookingApplication::class)->applyUrl($booking);

        $this->assertStringStartsWith("http://sobi.test/es/rental-application/apply?booking={$booking->reference}&expires=", $url);

        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame(Carbon::parse('2026-12-15')->endOfDay()->timestamp, (int) $query['expires']);
    }

    public function test_the_signed_link_returns_the_guests_details_for_the_wizard(): void
    {
        $booking = $this->longStay();

        $this->getJson($this->signedApiUrl($booking))
            ->assertOk()
            ->assertJson([
                'reference' => $booking->reference,
                'first_name' => 'Ana',
                'last_name' => 'Maria Silva',
                'email' => 'ana@example.com',
                'property_id' => $this->property->id,
                'property_name' => 'Chelsea Loft',
                'check_in' => '2026-11-01',
                'check_out' => '2026-12-15',
                'already_sent' => false,
            ]);
    }

    public function test_a_tampered_link_is_refused(): void
    {
        $url = str_replace('signature=', 'signature=x', $this->signedApiUrl($this->longStay()));

        $this->getJson($url)->assertForbidden();
        $this->postJson($url, $this->applicationForm())->assertForbidden();
    }

    public function test_the_application_is_joined_to_the_booking_and_always_for_the_booked_listing(): void
    {
        $booking = $this->longStay();

        $this->postJson($this->signedApiUrl($booking), $this->applicationForm())
            ->assertCreated()
            ->assertJsonStructure(['application_id', 'document_upload_url']);

        $application = $booking->rentalApplications()->sole();
        $this->assertSame($this->property->id, $application->property_id);
        $this->assertSame('Chelsea Loft', $application->apartment);
        Mail::assertSent(NewRentalApplication::class);
    }

    public function test_short_stays_and_closed_bookings_do_not_take_an_application(): void
    {
        $short = $this->longStay(['check_out' => '2026-11-05', 'stay_type' => 'short']);
        $cancelled = $this->longStay(['status' => Booking::STATUS_CANCELLED]);

        $this->getJson($this->signedApiUrl($short))->assertStatus(410);
        $this->postJson($this->signedApiUrl($cancelled), $this->applicationForm())->assertStatus(410);
        $this->assertDatabaseCount('rental_applications', 0);
    }

    public function test_a_long_stay_cannot_be_accepted_until_the_application_is_in(): void
    {
        $booking = $this->longStay();

        $this->actingAs($this->staff)
            ->postJson("/api/a/bookings/{$booking->id}/accept")
            ->assertStatus(422)
            ->assertJsonPath('message', fn ($message) => str_contains($message, 'rental application'));

        $this->postJson($this->signedApiUrl($booking), $this->applicationForm())->assertCreated();

        $this->actingAs($this->staff)
            ->postJson("/api/a/bookings/{$booking->id}/accept")
            ->assertOk()
            ->assertJsonPath('status', Booking::STATUS_RESERVED)
            ->assertJsonPath('rental_application.name', 'Ana Silva');
    }

    public function test_staff_see_the_link_to_send_while_the_application_is_missing(): void
    {
        $booking = $this->longStay();

        $this->actingAs($this->staff)
            ->getJson("/api/a/bookings/{$booking->id}")
            ->assertOk()
            ->assertJsonPath('needs_application', true)
            ->assertJsonPath('rental_application', null)
            ->assertJsonPath('application_url', fn ($url) => str_contains($url, '/es/rental-application/apply?booking='));
    }

    public function test_the_guest_can_get_their_own_link_and_sees_whether_it_was_sent(): void
    {
        $booking = $this->longStay();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->getJson("/api/me/bookings/{$booking->reference}/application-link")->assertNotFound();

        $this->actingAs($this->guest)
            ->getJson("/api/me/bookings/{$booking->reference}/application-link")
            ->assertOk()
            ->assertJsonPath('url', fn ($url) => str_contains($url, 'signature='));

        $this->actingAs($this->guest)
            ->getJson('/api/me/bookings')
            ->assertJsonPath('0.needs_application', true)
            ->assertJsonPath('0.application_sent', false);
    }

    public function test_the_public_receipt_does_not_reveal_the_booking(): void
    {
        $booking = $this->longStay();
        $applicationId = $this->postJson($this->signedApiUrl($booking), $this->applicationForm())->json('application_id');

        $this->getJson("/api/applications/{$applicationId}")
            ->assertOk()
            ->assertJsonMissingPath('booking_id')
            ->assertJsonMissingPath('booking');

        $this->actingAs($this->staff)
            ->getJson("/api/applications/{$applicationId}")
            ->assertJsonPath('booking.reference', $booking->reference);
    }
}
