<?php

namespace Tests\Feature;

use App\Models\CalendarDay;
use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CalendarSyncButtonTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['staff', 'user'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->property = Property::factory()->create();
        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
    }

    private function staff(): User
    {
        $staff = User::factory()->create();
        $staff->assignRole('staff');

        return $staff;
    }

    public function test_staff_pull_a_listings_calendar_from_hospitable_now(): void
    {
        CalendarDay::create([
            'property_id' => $this->property->id, 'date' => '2027-02-16', 'available' => false,
            'status_source' => 'AVAILABILITY_WINDOW', 'price' => 20000, 'currency' => 'USD', 'min_stay' => 3, 'synced_at' => now()->subHour(),
        ]);
        Http::fake(['hospitable.test/*' => Http::response(['data' => ['days' => [[
            'date' => '2027-02-16', 'min_stay' => 2,
            'status' => ['reason' => 'AVAILABLE', 'source_type' => 'PLATFORM', 'available' => true],
            'price' => ['amount' => 22000, 'currency' => 'USD'],
        ]]]])]);

        $this->actingAs($this->staff())->postJson("/api/a/bookings/calendar/sync/{$this->property->id}")
            ->assertOk()
            ->assertJsonPath('days', 1);

        $day = CalendarDay::where('property_id', $this->property->id)->whereDate('date', '2027-02-16')->first();
        $this->assertTrue($day->available);
        $this->assertSame(22000, $day->price);
        $this->assertSame(2, $day->min_stay);
    }

    public function test_a_failed_answer_from_hospitable_is_reported(): void
    {
        Http::fake(['hospitable.test/*' => Http::response([], 500)]);

        $this->actingAs($this->staff())->postJson("/api/a/bookings/calendar/sync/{$this->property->id}")->assertStatus(502);
    }

    public function test_guests_cannot_sync(): void
    {
        $guest = User::factory()->create();
        $guest->assignRole('user');

        $this->actingAs($guest)->postJson("/api/a/bookings/calendar/sync/{$this->property->id}")->assertForbidden();
    }
}
