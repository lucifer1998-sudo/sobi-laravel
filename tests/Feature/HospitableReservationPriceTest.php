<?php

namespace Tests\Feature;

use App\Jobs\CreateHospitableReservation;
use App\Models\Booking;
use App\Models\Property;
use App\Services\HospitableWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class HospitableReservationPriceTest extends TestCase
{
    use RefreshDatabase;

    private const PROPERTY = '11111111-2222-3333-4444-555555555555';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.hospitable.api_url' => 'https://hospitable.test/v2',
            'services.hospitable.api_key' => 'token',
            'services.hospitable.writes_enabled' => true,
            'services.hospitable.write_property_ids' => [self::PROPERTY],
        ]);
        Http::fake(['*' => Http::response(['data' => ['id' => 'abc']], 201)]);
        Queue::fake();
        Property::factory()->create(['id' => self::PROPERTY]);
    }

    /** Sends the booking and returns the body Hospitable got. */
    private function send(array $prices): array
    {
        $booking = Booking::create([
            'property_id' => self::PROPERTY,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(9)->toDateString(),
            'status' => Booking::STATUS_BOOKED,
            'guest_name' => 'Ana Lopez',
            'guest_email' => 'ana@example.com',
            'currency' => 'USD',
            ...$prices,
        ]);

        (new CreateHospitableReservation($booking->id))->handle(app(HospitableWriter::class));

        return Http::recorded()->first()[0]->data();
    }

    public function test_the_full_breakdown_adds_up_to_what_the_guest_paid(): void
    {
        $financials = $this->send([
            'subtotal' => 40000,
            'fees_total' => 26000,
            'discount_total' => 5000,
            'tax_total' => 6100,
            'total' => 67100,
            'price_breakdown' => [
                'lines' => [
                    ['key' => 'accommodation', 'amount' => 40000],
                    ['key' => 'cleaning_fee', 'amount' => 15000],
                    ['key' => 'pet_fee', 'amount' => 5000],
                    ['key' => 'extra_guest_fee', 'amount' => 4000, 'guests' => 1],
                    ['key' => 'other_fee', 'amount' => 2000, 'name' => ['en' => 'Parking', 'es' => 'Aparcamiento']],
                ],
                'discount' => ['code' => 'WINTER', 'amount' => 5000],
            ],
        ])['financials'];

        $this->assertEquals([
            'accommodation' => 40000,
            'currency' => 'USD',
            'cleaning_fee' => 15000,
            'pet_fee' => 5000,
            'other_fees' => [
                ['label' => 'Extra guest fee', 'amount' => 4000],
                ['label' => 'Parking', 'amount' => 2000],
            ],
            'pass_through_taxes' => 6100,
            'discounts' => [['label' => 'Discount code WINTER', 'amount' => 5000]],
        ], $financials);

        $sent = 40000 + 15000 + 5000 + 4000 + 2000 + 6100 - 5000;
        $this->assertSame(67100, $sent);
    }

    public function test_the_refundable_deposit_goes_in_the_note_not_the_price(): void
    {
        $body = $this->send([
            'subtotal' => 300000,
            'fees_total' => 105000,
            'total' => 405000,
            'price_breakdown' => ['lines' => [
                ['key' => 'accommodation', 'amount' => 300000],
                ['key' => 'application_fee', 'amount' => 5000],
                ['key' => 'security_deposit', 'amount' => 100000],
            ]],
        ]);

        $this->assertEquals([
            'accommodation' => 300000,
            'currency' => 'USD',
            'other_fees' => [['label' => 'Application fee', 'amount' => 5000]],
        ], $body['financials']);
        $this->assertStringContainsString('Refundable security deposit of 1,000.00 USD', $body['notes']);
    }

    public function test_a_booking_without_a_breakdown_sends_the_nights_only(): void
    {
        $body = $this->send(['subtotal' => 40000, 'total' => 40000]);

        $this->assertEquals(['accommodation' => 40000, 'currency' => 'USD'], $body['financials']);
    }
}
