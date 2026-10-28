<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Property;
use App\Models\WebhookEvent;
use App\Services\HospitablePropertyImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class HospitableWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'cHJpbWFyeUBleGFtcGxlLmNvbQ==';

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.hospitable.api_url' => 'https://hospitable.test/v2',
            'services.hospitable.api_key' => 'token',
            'services.hospitable.webhook_secret' => self::SECRET,
        ]);

        // Processing a reservation re-reads its nights from the calendar.
        // Only GETs are expected; anything else fails the test.
        Http::fake(function ($request) {
            $this->assertSame('GET', $request->method(), 'Sobi must not write to Hospitable here');

            return Http::response(['data' => ['days' => []]]);
        });

        $this->property = Property::factory()->create();
    }

    private function payload(array $changes = []): array
    {
        $raw = file_get_contents(base_path('tests/Fixtures/hospitable/reservation-created.json'));
        $payload = json_decode(str_replace('PROPERTY_ID', $this->property->id, $raw), true);

        return array_replace_recursive($payload, $changes);
    }

    private function send(array $payload, ?string $signature = null)
    {
        $body = json_encode($payload);
        $signature ??= hash_hmac('sha256', $body, self::SECRET);

        return $this->call('POST', '/api/webhooks/hospitable', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SIGNATURE' => $signature,
        ], $body);
    }

    public function test_a_signed_reservation_is_stored_and_becomes_a_booking(): void
    {
        $this->send($this->payload())->assertOk();

        $booking = Booking::where('hospitable_reservation_id', '6f58fd0a-a9cb-3746-9219-384a156ff7bb')->firstOrFail();

        $this->assertSame(Booking::SOURCE_HOSPITABLE, $booking->source);
        $this->assertSame(Booking::STATUS_BOOKED, $booking->status);
        $this->assertSame('airbnb', $booking->platform);
        $this->assertSame('2026-10-12', $booking->check_in->toDateString());
        $this->assertSame('2026-10-15', $booking->check_out->toDateString());
        $this->assertSame(2, $booking->adults);
        $this->assertSame(1, $booking->children);
        $this->assertSame('Test Guest', $booking->guest_name);
        $this->assertNotNull(WebhookEvent::first()->processed_at);
        $this->assertTrue(WebhookEvent::first()->signature_checked);
    }

    public function test_a_bad_signature_is_refused_and_not_stored(): void
    {
        $this->send($this->payload(), 'not-the-signature')->assertStatus(401);

        $this->assertSame(0, WebhookEvent::count());
        $this->assertSame(0, Booking::count());
    }

    public function test_a_retried_event_is_only_processed_once(): void
    {
        $this->send($this->payload())->assertOk();
        $this->send($this->payload())->assertOk();

        $this->assertSame(1, WebhookEvent::count());
        $this->assertSame(1, Booking::count());
    }

    public function test_a_cancellation_frees_the_dates(): void
    {
        $this->send($this->payload())->assertOk();
        $this->send($this->payload([
            'id' => '01GTKD6ZYFVQMR0RWP4HBBHNZD',
            'action' => 'reservation.changed',
            'triggers' => ['status_changed'],
            'data' => ['reservation_status' => ['current' => ['category' => 'cancelled']]],
        ]))->assertOk();

        $this->assertSame(Booking::STATUS_CANCELLED, Booking::first()->status);
        $this->assertSame(0, Booking::holdingNightsBetween('2026-10-12', '2026-10-15')->count());
    }

    public function test_requests_hold_the_dates_while_pending(): void
    {
        $this->send($this->payload([
            'data' => ['reservation_status' => ['current' => ['category' => 'request', 'sub_category' => 'request to book']]],
        ]))->assertOk();

        $this->assertSame(Booking::STATUS_PENDING_REVIEW, Booking::first()->status);
    }

    public function test_a_reservation_sobi_created_is_matched_by_its_reference(): void
    {
        $sobiBooking = Booking::create([
            'property_id' => $this->property->id,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => '2026-10-12',
            'check_out' => '2026-10-15',
            'status' => Booking::STATUS_RESERVED,
        ]);

        $this->send($this->payload(['data' => ['code' => $sobiBooking->reference]]))->assertOk();

        $this->assertSame(1, Booking::count());
        $sobiBooking->refresh();
        $this->assertSame('6f58fd0a-a9cb-3746-9219-384a156ff7bb', $sobiBooking->hospitable_reservation_id);
        // Sobi runs its own status flow for its bookings.
        $this->assertSame(Booking::STATUS_RESERVED, $sobiBooking->status);
    }

    public function test_test_webhooks_and_unknown_properties_change_nothing(): void
    {
        $this->send($this->payload(['triggers' => ['test']]))->assertOk();
        $this->send($this->payload([
            'id' => 'another-event',
            'data' => ['id' => '00000000-0000-0000-0000-000000000001', 'properties' => [['id' => 'not-in-sobi']]],
        ]))->assertOk();

        $this->assertSame(0, Booking::count());
    }

    public function test_property_events_import_new_properties_hidden_and_never_overwrite(): void
    {
        $original = $this->property->name;

        $import = app(HospitablePropertyImport::class);
        $this->assertSame('seen', $import->import(['id' => $this->property->id, 'name' => 'Renamed in Hospitable']));
        $this->assertSame($original, $this->property->fresh()->name);

        $this->send([
            'id' => 'property-event-1',
            'action' => 'property.deleted',
            'data' => ['id' => $this->property->id],
        ])->assertOk();

        $this->assertSame('removed', $this->property->fresh()->hospitable_status);
        $this->assertTrue($this->property->fresh()->listed);
    }

    public function test_a_new_property_from_hospitable_is_imported_hidden(): void
    {
        $this->send([
            'id' => 'property-event-2',
            'action' => 'property.created',
            'data' => [
                'id' => '11111111-2222-3333-4444-555555555555',
                'name' => 'New in Hospitable',
                'listed' => true,
                'currency' => 'USD',
                'capacity' => ['max' => 4, 'bedrooms' => 2, 'beds' => 2, 'bathrooms' => 1],
                'address' => ['city' => 'Boston', 'state' => 'MA'],
            ],
        ])->assertOk();

        $property = Property::findOrFail('11111111-2222-3333-4444-555555555555');

        $this->assertSame('New in Hospitable', $property->name);
        $this->assertFalse($property->listed);
        $this->assertNotNull($property->hospitable_imported_at);
    }
}
