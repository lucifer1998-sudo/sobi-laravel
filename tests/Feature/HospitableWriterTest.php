<?php

namespace Tests\Feature;

use App\Jobs\CancelHospitableReservation;
use App\Jobs\RefreshHospitableCalendar;
use App\Models\Booking;
use App\Models\Property;
use App\Models\User;
use App\Services\HospitableWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HospitableWriterTest extends TestCase
{
    use RefreshDatabase;

    private const PROPERTY = '11111111-2222-3333-4444-555555555555';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.hospitable.api_url' => 'https://hospitable.test/v2',
            'services.hospitable.api_key' => 'token',
        ]);
    }

    private function fakeHospitable(): void
    {
        Http::fake(['*' => Http::response(['data' => ['id' => 'abc']])]);
    }

    public function test_nothing_is_sent_while_writes_are_off(): void
    {
        $this->fakeHospitable();
        config(['services.hospitable.writes_enabled' => false, 'services.hospitable.write_property_ids' => [self::PROPERTY]]);

        $result = app(HospitableWriter::class)->setAvailability(self::PROPERTY, ['2026-10-12'], false, 'Maintenance');

        $this->assertFalse($result['sent']);
        Http::assertNothingSent();
    }

    public function test_nothing_is_sent_for_a_property_outside_the_allowlist(): void
    {
        $this->fakeHospitable();
        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => []]);

        $writer = app(HospitableWriter::class);
        $writer->createReservation(self::PROPERTY, ['check_in' => '2026-10-12', 'check_out' => '2026-10-15']);
        $writer->cancelReservation(self::PROPERTY, 'reservation-uuid');

        Http::assertNothingSent();
    }

    public function test_an_allowlisted_property_with_writes_on_is_sent(): void
    {
        $this->fakeHospitable();
        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => [self::PROPERTY]]);

        app(HospitableWriter::class)->setAvailability(self::PROPERTY, ['2026-10-12', '2026-10-13'], false, 'Maintenance');

        Http::assertSent(function ($request) {
            return $request->method() === 'PUT'
                && str_ends_with($request->url(), 'properties/'.self::PROPERTY.'/calendar')
                && count($request['dates']) === 2
                && $request['dates'][0]['available'] === false;
        });
    }

    public function test_a_star_allowlist_opens_every_property_but_writes_off_still_wins(): void
    {
        $writer = app(HospitableWriter::class);

        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => ['*']]);
        $this->assertTrue($writer->allowedFor(self::PROPERTY));
        $this->assertTrue($writer->allowedFor('any-other-listing'));

        config(['services.hospitable.writes_enabled' => false]);
        $this->assertFalse($writer->allowedFor(self::PROPERTY));
    }

    public function test_rates_send_only_the_values_that_changed(): void
    {
        $this->fakeHospitable();
        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => [self::PROPERTY]]);
        $writer = app(HospitableWriter::class);

        $writer->setRates(self::PROPERTY, ['2026-11-01', '2026-11-02'], 24900, null);
        $writer->setRates(self::PROPERTY, ['2026-11-03'], null, 5);

        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['dates'] === [
                ['date' => '2026-11-01', 'price' => ['amount' => 24900]],
                ['date' => '2026-11-02', 'price' => ['amount' => 24900]],
            ]);
        Http::assertSent(fn ($request) => $request->method() === 'PUT'
            && $request['dates'] === [['date' => '2026-11-03', 'min_stay' => 5]]);
    }

    public function test_a_cancelled_reservation_is_read_back_a_minute_later(): void
    {
        $this->fakeHospitable();
        config(['services.hospitable.writes_enabled' => true, 'services.hospitable.write_property_ids' => [self::PROPERTY]]);
        Queue::fake([RefreshHospitableCalendar::class]);
        Property::factory()->create(['id' => self::PROPERTY]);
        $booking = Booking::create([
            'property_id' => self::PROPERTY,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(8)->toDateString(),
            'status' => Booking::STATUS_CANCELLED,
            'hospitable_reservation_id' => 'reservation-uuid',
        ]);

        (new CancelHospitableReservation($booking->id))->handle(app(HospitableWriter::class));

        Queue::assertPushed(RefreshHospitableCalendar::class, fn ($job) => $job->propertyId === self::PROPERTY
            && $job->startDate === $booking->check_in->toDateString()
            && $job->delay !== null);
    }

    public function test_nothing_is_read_back_when_the_cancellation_was_not_sent(): void
    {
        $this->fakeHospitable();
        config(['services.hospitable.writes_enabled' => false]);
        Queue::fake([RefreshHospitableCalendar::class]);
        Property::factory()->create(['id' => self::PROPERTY]);
        $booking = Booking::create([
            'property_id' => self::PROPERTY,
            'source' => Booking::SOURCE_SOBI,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(8)->toDateString(),
            'status' => Booking::STATUS_CANCELLED,
            'hospitable_reservation_id' => 'reservation-uuid',
        ]);

        (new CancelHospitableReservation($booking->id))->handle(app(HospitableWriter::class));

        Queue::assertNotPushed(RefreshHospitableCalendar::class);
    }

    public function test_the_admin_sync_is_for_owners_and_staff_only(): void
    {
        Role::create(['name' => 'owner']);
        Role::create(['name' => 'user']);
        $guest = User::factory()->create();
        $guest->assignRole('user');
        $owner = User::factory()->create();
        $owner->assignRole('owner');

        Http::fake(['*' => Http::response(['data' => [], 'meta' => ['last_page' => 1]])]);

        $this->actingAs($guest)->postJson('/api/a/listings/sync')->assertForbidden();

        Property::factory()->create();
        $this->actingAs($owner)->postJson('/api/a/listings/sync')
            ->assertOk()
            ->assertJson(['created' => 0, 'removed' => 0]);
    }
}
