<?php

namespace Tests\Feature;

use App\Models\BlockedDate;
use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Property;
use App\Services\Availability;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        $this->property = Property::factory()->create();
        $this->openCalendar('2026-10-01', 60);
    }

    private function openCalendar(string $start, int $days, array $overrides = []): void
    {
        $date = Carbon::parse($start);

        for ($i = 0; $i < $days; $i++) {
            CalendarDay::create(array_merge([
                'property_id' => $this->property->id,
                'date' => $date->toDateString(),
                'available' => true,
                'status_reason' => 'AVAILABLE',
                'price' => 20000,
                'currency' => 'USD',
                'min_stay' => 2,
                'synced_at' => now(),
            ], $overrides));
            $date->addDay();
        }
    }

    private function check(string $checkIn, string $checkOut): array
    {
        return app(Availability::class)->check($this->property, Carbon::parse($checkIn), Carbon::parse($checkOut));
    }

    private function booking(string $checkIn, string $checkOut, string $status): Booking
    {
        return Booking::create([
            'property_id' => $this->property->id,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => $checkIn,
            'check_out' => $checkOut,
            'status' => $status,
        ]);
    }

    public function test_an_open_stay_is_available(): void
    {
        $this->assertTrue($this->check('2026-10-10', '2026-10-13')['available']);
    }

    public function test_a_stay_shorter_than_the_minimum_is_refused_with_the_minimum(): void
    {
        $result = $this->check('2026-10-10', '2026-10-11');

        $this->assertFalse($result['available']);
        $this->assertSame('min_stay', $result['reason']);
        $this->assertSame(2, $result['min_stay']);
    }

    public function test_a_night_blocked_in_hospitable_is_refused(): void
    {
        CalendarDay::where('date', '2026-10-11')->update(['available' => false, 'status_reason' => 'RESERVED']);

        $this->assertSame('unavailable', $this->check('2026-10-10', '2026-10-13')['reason']);
    }

    public function test_nights_with_no_calendar_from_hospitable_are_never_sold(): void
    {
        // The calendar only covers 60 days from 1 October.
        $this->assertSame('no_calendar', $this->check('2026-11-28', '2026-12-02')['reason']);
    }

    public function test_closed_for_checkin_and_checkout_are_respected(): void
    {
        CalendarDay::where('date', '2026-10-10')->update(['closed_for_checkin' => true]);
        CalendarDay::where('date', '2026-10-20')->update(['closed_for_checkout' => true]);

        $this->assertSame('closed_for_checkin', $this->check('2026-10-10', '2026-10-13')['reason']);
        $this->assertSame('closed_for_checkout', $this->check('2026-10-17', '2026-10-20')['reason']);
    }

    public function test_back_to_back_stays_do_not_overlap(): void
    {
        $this->booking('2026-10-05', '2026-10-10', Booking::STATUS_BOOKED);

        $this->assertTrue($this->check('2026-10-10', '2026-10-12')['available']);
        $this->assertTrue($this->check('2026-10-03', '2026-10-05')['available']);
        $this->assertSame('unavailable', $this->check('2026-10-09', '2026-10-12')['reason']);
    }

    public function test_cancelled_expired_and_conflicting_bookings_free_their_dates(): void
    {
        $this->booking('2026-10-10', '2026-10-13', Booking::STATUS_CANCELLED);
        $this->booking('2026-10-10', '2026-10-13', Booking::STATUS_EXPIRED);
        $this->booking('2026-10-10', '2026-10-13', Booking::STATUS_CONFLICT);

        $this->assertTrue($this->check('2026-10-10', '2026-10-13')['available']);
    }

    public function test_reserved_and_pending_review_bookings_hold_their_dates(): void
    {
        $this->booking('2026-10-10', '2026-10-13', Booking::STATUS_RESERVED);
        $this->booking('2026-10-20', '2026-10-23', Booking::STATUS_PENDING_REVIEW);

        $this->assertSame('unavailable', $this->check('2026-10-11', '2026-10-14')['reason']);
        $this->assertSame('unavailable', $this->check('2026-10-21', '2026-10-24')['reason']);
    }

    public function test_admin_blocks_are_refused_but_their_end_date_is_free(): void
    {
        BlockedDate::create([
            'property_id' => $this->property->id,
            'start_date' => '2026-10-10',
            'end_date' => '2026-10-12',
            'reason' => 'maintenance',
        ]);

        $this->assertSame('unavailable', $this->check('2026-10-11', '2026-10-14')['reason']);
        $this->assertTrue($this->check('2026-10-12', '2026-10-14')['available']);
    }

    public function test_past_and_backwards_dates_are_refused(): void
    {
        $this->assertSame('in_the_past', $this->check('2026-09-28', '2026-10-03')['reason']);
        $this->assertSame('invalid_dates', $this->check('2026-10-10', '2026-10-10')['reason']);
    }

    public function test_the_endpoint_returns_days_from_price_and_the_stay_verdict(): void
    {
        CalendarDay::where('date', '2026-10-02')->update(['price' => 15000]);
        $this->booking('2026-10-04', '2026-10-06', Booking::STATUS_BOOKED);

        $response = $this->getJson("/api/properties/{$this->property->id}/availability?from=2026-10-01&to=2026-10-08&check_in=2026-10-10&check_out=2026-10-11");

        $response->assertOk()
            ->assertJsonPath('currency', 'USD')
            ->assertJsonPath('from_price', 15000)
            ->assertJsonCount(7, 'days')
            ->assertJsonPath('days.3.date', '2026-10-04')
            ->assertJsonPath('days.3.available', false)
            ->assertJsonPath('days.5.available', true)
            ->assertJsonPath('stay.reason', 'min_stay');
    }

    public function test_unlisted_properties_are_hidden_from_guests(): void
    {
        $hidden = Property::factory()->unlisted()->create();

        $this->getJson("/api/properties/{$hidden->id}/availability")->assertNotFound();
    }

    public function test_a_stay_on_the_parent_listing_closes_its_units_but_units_do_not_close_each_other(): void
    {
        $house = $this->property;
        $unitOne = Property::factory()->create(['parent_id' => $house->id]);
        $unitTwo = Property::factory()->create(['parent_id' => $house->id]);
        foreach ([$unitOne, $unitTwo] as $unit) {
            $this->property = $unit;
            $this->openCalendar('2026-10-01', 60);
        }

        Booking::create(['property_id' => $house->id, 'source' => Booking::SOURCE_SOBI, 'check_in' => '2026-10-10', 'check_out' => '2026-10-13', 'status' => Booking::STATUS_RESERVED]);
        $availability = app(Availability::class);

        $this->assertSame('unavailable', $availability->check($unitOne, Carbon::parse('2026-10-11'), Carbon::parse('2026-10-14'))['reason']);
        $this->assertTrue($availability->check($unitOne, Carbon::parse('2026-10-13'), Carbon::parse('2026-10-15'))['available']);

        Booking::where('property_id', $house->id)->delete();
        Booking::create(['property_id' => $unitOne->id, 'source' => Booking::SOURCE_SOBI, 'check_in' => '2026-10-20', 'check_out' => '2026-10-23', 'status' => Booking::STATUS_BOOKED]);

        $this->assertSame('unavailable', $availability->check($house, Carbon::parse('2026-10-21'), Carbon::parse('2026-10-24'))['reason']);
        $this->assertTrue($availability->check($unitTwo, Carbon::parse('2026-10-20'), Carbon::parse('2026-10-23'))['available']);
        $this->assertFalse(collect($availability->days($house, Carbon::parse('2026-10-20'), Carbon::parse('2026-10-23')))->contains('available', true));
    }

    public function test_a_block_on_the_parent_listing_does_not_close_its_units(): void
    {
        $house = $this->property;
        $unit = Property::factory()->create(['parent_id' => $house->id]);
        $this->property = $unit;
        $this->openCalendar('2026-10-01', 60);

        BlockedDate::create(['property_id' => $house->id, 'start_date' => '2026-10-10', 'end_date' => '2026-10-13', 'reason' => 'maintenance']);

        $this->assertTrue(app(Availability::class)->check($unit, Carbon::parse('2026-10-10'), Carbon::parse('2026-10-13'))['available']);
    }
}
