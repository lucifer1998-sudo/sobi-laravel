<?php

namespace Tests\Feature;

use App\Models\BlockedDate;
use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class AdminBookingsTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));

        config([
            'services.hospitable.api_url' => 'https://hospitable.test/v2',
            'services.hospitable.api_key' => 'token',
            'services.hospitable.writes_enabled' => false,
            'services.hospitable.write_property_ids' => [],
        ]);
        Http::fake(['*' => Http::response(['data' => ['id' => 'aaaaaaaa-1111-2222-3333-444444444444']], 201)]);

        Role::create(['name' => 'staff']);
        Role::create(['name' => 'user']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');

        $this->property = Property::factory()->create();

        $date = Carbon::parse('2026-10-01');
        for ($i = 0; $i < 60; $i++) {
            CalendarDay::create([
                'property_id' => $this->property->id,
                'date' => $date->toDateString(),
                'available' => true,
                'price' => 20000,
                'currency' => 'USD',
                'min_stay' => 3,
                'synced_at' => now(),
            ]);
            $date->addDay();
        }
    }

    private function manualBooking(array $changes = []): array
    {
        return array_merge([
            'property_id' => $this->property->id,
            'check_in' => '2026-10-10',
            'check_out' => '2026-10-14',
            'adults' => 2,
            'guest_first_name' => 'Ana',
            'guest_last_name' => 'Silva',
            'guest_email' => 'ana@example.com',
            'notify_emails' => ['owner@example.com', 'cleaner@example.com'],
        ], $changes);
    }

    public function test_guests_without_a_staff_role_are_kept_out(): void
    {
        $guest = User::factory()->create();
        $guest->assignRole('user');

        $this->actingAs($guest)->getJson('/api/a/bookings')->assertForbidden();
        $this->actingAs($guest)->postJson('/api/a/bookings', $this->manualBooking())->assertForbidden();
        $this->actingAs($guest)->getJson("/api/a/bookings/calendar?property_id={$this->property->id}")->assertForbidden();
        $this->actingAs($guest)->postJson("/api/a/listings/{$this->property->id}/blocked-dates", ['first_night' => '2026-10-10', 'last_night' => '2026-10-11', 'reason' => 'owner'])->assertForbidden();
    }

    public function test_a_manual_booking_is_booked_and_left_unsent_while_writes_are_off(): void
    {
        $response = $this->actingAs($this->staff)->postJson('/api/a/bookings', $this->manualBooking());

        $response->assertCreated()
            ->assertJsonPath('status', Booking::STATUS_BOOKED)
            ->assertJsonPath('source', Booking::SOURCE_MANUAL)
            ->assertJsonPath('guest_name', 'Ana Silva')
            ->assertJsonPath('notify_emails', ['owner@example.com', 'cleaner@example.com']);

        $booking = Booking::firstOrFail();
        $this->assertSame('not_sent', $booking->hospitable_sync_status);
        $this->assertSame($this->staff->id, $booking->created_by);
        Http::assertNothingSent();
    }

    public function test_a_manual_booking_over_another_stay_is_refused_even_with_override(): void
    {
        $this->actingAs($this->staff)->postJson('/api/a/bookings', $this->manualBooking())->assertCreated();

        $this->actingAs($this->staff)
            ->postJson('/api/a/bookings', $this->manualBooking(['check_in' => '2026-10-12', 'check_out' => '2026-10-16', 'override_rules' => true]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('check_in');
    }

    public function test_minimum_stay_can_be_overridden_on_purpose(): void
    {
        $short = $this->manualBooking(['check_in' => '2026-10-20', 'check_out' => '2026-10-21']);

        $this->actingAs($this->staff)->postJson('/api/a/bookings', $short)
            ->assertStatus(422)
            ->assertJsonFragment(['This listing has a minimum stay of 3 nights. Tick "override" to book it anyway.']);

        $this->actingAs($this->staff)->postJson('/api/a/bookings', array_merge($short, ['override_rules' => true]))
            ->assertCreated();
    }

    public function test_with_writes_on_the_manual_booking_becomes_a_hospitable_reservation(): void
    {
        config([
            'services.hospitable.writes_enabled' => true,
            'services.hospitable.write_property_ids' => [$this->property->id],
        ]);

        $this->actingAs($this->staff)->postJson('/api/a/bookings', $this->manualBooking())->assertCreated();

        $booking = Booking::firstOrFail();
        $this->assertSame('synced', $booking->hospitable_sync_status);
        $this->assertSame('aaaaaaaa-1111-2222-3333-444444444444', $booking->hospitable_reservation_id);

        Http::assertSent(function ($request) use ($booking) {
            return $request->method() === 'POST'
                && str_ends_with($request->url(), '/reservations')
                && $request['reservation_code'] === $booking->reference
                && $request['guest']['first_name'] === 'Ana'
                && $request['financials']['accommodation'] === 80000;
        });
    }

    public function test_the_list_filters_by_listing_and_status(): void
    {
        $other = Property::factory()->create();
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-10-05', 'check_out' => '2026-10-08', 'status' => 'booked']);
        Booking::create(['property_id' => $other->id, 'source' => 'hospitable', 'check_in' => '2026-10-05', 'check_out' => '2026-10-08', 'status' => 'booked']);
        Booking::create(['property_id' => $other->id, 'source' => 'hospitable', 'check_in' => '2026-10-09', 'check_out' => '2026-10-12', 'status' => 'cancelled']);

        $this->actingAs($this->staff)->getJson("/api/a/bookings?property_id={$other->id}")
            ->assertOk()
            ->assertJsonPath('total', 2);

        $this->actingAs($this->staff)->getJson("/api/a/bookings?property_id={$other->id}&status=booked")
            ->assertOk()
            ->assertJsonPath('total', 1);
    }

    public function test_the_month_view_shows_open_stays_and_blocks_touching_the_month(): void
    {
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-09-28', 'check_out' => '2026-10-03', 'status' => 'booked']);
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-10-20', 'check_out' => '2026-10-23', 'status' => 'cancelled']);
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-11-02', 'check_out' => '2026-11-05', 'status' => 'booked']);
        BlockedDate::create(['property_id' => $this->property->id, 'start_date' => '2026-10-25', 'end_date' => '2026-10-27', 'reason' => 'owner']);

        $this->actingAs($this->staff)->getJson('/api/a/bookings/calendar?month=2026-10')
            ->assertOk()
            ->assertJsonCount(1, 'properties')
            ->assertJsonCount(1, 'bookings')
            ->assertJsonPath('bookings.0.check_in', '2026-09-28')
            ->assertJsonCount(1, 'blocks');
    }

    public function test_the_month_view_puts_units_under_their_house_with_days_and_the_houses_stays(): void
    {
        $house = $this->property;
        $house->update(['name' => 'B House']);
        $unit = Property::factory()->create(['name' => 'A Unit', 'parent_id' => $house->id]);
        Property::factory()->create(['name' => 'C Other']);
        Booking::create(['property_id' => $house->id, 'source' => 'hospitable', 'platform' => 'airbnb', 'check_in' => '2026-10-15', 'check_out' => '2026-10-18', 'status' => 'booked']);
        CalendarDay::create(['property_id' => $unit->id, 'date' => '2026-10-15', 'available' => false, 'status_reason' => 'BLOCKED', 'status_source' => 'RESERVATION', 'price' => 25000, 'min_stay' => 3, 'synced_at' => now()]);
        CalendarDay::create(['property_id' => $unit->id, 'date' => '2026-10-20', 'available' => true, 'status_reason' => 'AVAILABLE', 'price' => 16000, 'min_stay' => 2, 'synced_at' => now()]);

        $this->actingAs($this->staff)->getJson('/api/a/bookings/calendar?month=2026-10')
            ->assertOk()
            ->assertJsonPath('properties.0.name', 'B House')
            ->assertJsonPath('properties.1.name', 'A Unit')
            ->assertJsonPath('properties.1.is_child', true)
            ->assertJsonPath('properties.1.linked_ids', [$house->id])
            ->assertJsonPath('properties.2.name', 'C Other')
            ->assertJsonPath("days.{$unit->id}.0.source", 'RESERVATION')
            ->assertJsonPath("days.{$unit->id}.1.price", 16000);

        // Showing only the unit still brings the house's stay, to draw it hatched.
        $this->actingAs($this->staff)->getJson("/api/a/bookings/calendar?month=2026-10&property_id={$unit->id}")
            ->assertJsonCount(1, 'properties')
            ->assertJsonPath('bookings.0.property_id', $house->id);
    }

    public function test_the_calendar_takes_any_range_of_days_up_to_a_limit(): void
    {
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-12-28', 'check_out' => '2027-01-03', 'status' => 'booked']);
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2027-02-10', 'check_out' => '2027-02-12', 'status' => 'booked']);

        $this->actingAs($this->staff)->getJson('/api/a/bookings/calendar?start=2026-12-20&end=2027-01-20')
            ->assertOk()
            ->assertJsonPath('start', '2026-12-20')
            ->assertJsonPath('end', '2027-01-20')
            ->assertJsonCount(1, 'bookings');

        $this->actingAs($this->staff)->getJson('/api/a/bookings/calendar?start=2026-01-01&end=2027-06-01')
            ->assertStatus(422);
    }

    public function test_rates_are_refused_for_a_listing_sobi_cannot_write_to(): void
    {
        $this->actingAs($this->staff)
            ->postJson("/api/a/listings/{$this->property->id}/rates", ['first_night' => '2026-10-10', 'last_night' => '2026-10-11', 'price' => 25000])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Prices for this listing can only be changed in Hospitable.');

        Http::assertNothingSent();
        $this->assertSame(20000, CalendarDay::where('property_id', $this->property->id)->where('date', '2026-10-10')->value('price'));

        $this->actingAs($this->staff)->getJson('/api/a/bookings/calendar?month=2026-10')
            ->assertJsonPath('properties.0.can_edit_rates', false);
    }

    public function test_rates_are_sent_to_hospitable_and_copied_into_sobi(): void
    {
        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => [$this->property->id]]);
        Http::fake(['*' => Http::response(['status' => 'accepted'], 202)]);

        $this->actingAs($this->staff)->getJson('/api/a/bookings/calendar?month=2026-10')
            ->assertJsonPath('properties.0.can_edit_rates', true);

        $this->actingAs($this->staff)
            ->postJson("/api/a/listings/{$this->property->id}/rates", ['first_night' => '2026-10-10', 'last_night' => '2026-10-12', 'price' => 25000, 'min_stay' => 2])
            ->assertOk()
            ->assertJsonPath('updated', 3);

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && count($request['dates']) === 3
            && $request['dates'][0] === ['date' => '2026-10-10', 'price' => ['amount' => 25000], 'min_stay' => 2]);
        $nights = CalendarDay::where('property_id', $this->property->id)->whereBetween('date', ['2026-10-10', '2026-10-12'])->get();
        $this->assertSame([25000], $nights->pluck('price')->unique()->values()->all());
        $this->assertSame([2], $nights->pluck('min_stay')->unique()->values()->all());
        $this->assertSame(20000, CalendarDay::where('property_id', $this->property->id)->where('date', '2026-10-13')->value('price'));
    }

    public function test_rates_hospitable_refuses_leave_sobi_unchanged(): void
    {
        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => [$this->property->id]]);
        // setUp already fakes every call as a success, and the first fake wins.
        Http::swap(new HttpFactory);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response(['reason_phrase' => 'This property has a channel that is calendar restricted'], 422)]);

        $this->actingAs($this->staff)
            ->postJson("/api/a/listings/{$this->property->id}/rates", ['first_night' => '2026-10-10', 'last_night' => '2026-10-10', 'min_stay' => 7])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Hospitable did not accept the change: This property has a channel that is calendar restricted');

        $this->assertSame(3, CalendarDay::where('property_id', $this->property->id)->where('date', '2026-10-10')->value('min_stay'));
    }

    public function test_rates_need_a_price_or_a_minimum_stay_and_future_nights(): void
    {
        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => [$this->property->id]]);

        $this->actingAs($this->staff)
            ->postJson("/api/a/listings/{$this->property->id}/rates", ['first_night' => '2026-09-20', 'last_night' => '2026-09-21'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['first_night', 'price']);
    }

    public function test_review_flow_accept_then_verify_ends_booked(): void
    {
        $booking = Booking::create(['property_id' => $this->property->id, 'source' => 'sobi', 'check_in' => '2026-10-05', 'check_out' => '2026-10-09', 'status' => 'pending_review', 'acceptance' => 'manual']);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/accept")
            ->assertOk()->assertJsonPath('status', 'reserved');

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$booking->id}/verify")
            ->assertOk()->assertJsonPath('status', 'booked');
    }

    public function test_cancelling_frees_the_dates_and_channel_stays_cannot_be_changed_here(): void
    {
        $manual = Booking::create(['property_id' => $this->property->id, 'source' => 'manual', 'check_in' => '2026-10-05', 'check_out' => '2026-10-08', 'status' => 'booked']);
        $airbnb = Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-10-10', 'check_out' => '2026-10-13', 'status' => 'booked']);

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$manual->id}/cancel")
            ->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertSame(0, Booking::holdingNightsBetween('2026-10-05', '2026-10-08')->count());

        $this->actingAs($this->staff)->postJson("/api/a/bookings/{$airbnb->id}/cancel")->assertStatus(422);
        $this->assertSame('booked', $airbnb->fresh()->status);
    }

    public function test_blocks_are_stored_with_an_exclusive_end_and_refuse_overlaps(): void
    {
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'check_in' => '2026-10-20', 'check_out' => '2026-10-23', 'status' => 'booked']);

        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/blocked-dates", [
            'first_night' => '2026-10-10',
            'last_night' => '2026-10-12',
            'reason' => 'maintenance',
            'note' => 'Painting',
        ])->assertCreated()
            ->assertJsonPath('end_date', '2026-10-13')
            ->assertJsonPath('last_night', '2026-10-12')
            ->assertJsonPath('hospitable_sync_status', 'not_sent');

        // Over a guest's stay.
        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/blocked-dates", [
            'first_night' => '2026-10-21', 'last_night' => '2026-10-21', 'reason' => 'owner',
        ])->assertStatus(422);

        // Over the first block.
        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/blocked-dates", [
            'first_night' => '2026-10-12', 'last_night' => '2026-10-14', 'reason' => 'owner',
        ])->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_with_writes_on_a_block_closes_the_nights_in_hospitable_and_removing_it_reopens_them(): void
    {
        config([
            'services.hospitable.writes_enabled' => true,
            'services.hospitable.write_property_ids' => [$this->property->id],
        ]);

        $block = $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/blocked-dates", [
            'first_night' => '2026-10-10', 'last_night' => '2026-10-11', 'reason' => 'maintenance',
        ])->assertCreated()->json();

        $this->assertSame('synced', BlockedDate::find($block['id'])->hospitable_sync_status);

        $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/blocked-dates/{$block['id']}/delete")->assertOk();

        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['dates'][0]['available'] === false && count($request['dates']) === 2);
        Http::assertSent(fn ($request) => $request->method() === 'PUT' && $request['dates'][0]['available'] === true);
    }

    public function test_one_listings_calendar_shows_its_days_stays_and_blocks(): void
    {
        Booking::create(['property_id' => $this->property->id, 'source' => 'hospitable', 'guest_name' => 'Jo', 'check_in' => '2026-10-05', 'check_out' => '2026-10-08', 'status' => 'booked']);
        BlockedDate::create(['property_id' => $this->property->id, 'start_date' => '2026-11-01', 'end_date' => '2026-11-03', 'reason' => 'owner']);
        Property::factory()->create();

        $this->actingAs($this->staff)->getJson("/api/a/bookings/calendar?start=2026-10-01&end=2026-12-01&property_id={$this->property->id}")
            ->assertOk()
            ->assertJsonCount(1, 'properties')
            ->assertJsonPath("days.{$this->property->id}.0.price", 20000)
            ->assertJsonCount(1, 'bookings')
            ->assertJsonPath('bookings.0.guest_name', 'Jo')
            ->assertJsonCount(1, 'blocks')
            ->assertJsonPath('blocks.0.end_date', '2026-11-03');
    }
}
