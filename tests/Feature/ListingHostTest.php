<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListingHostTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_listing_without_a_host_shows_the_owner_and_never_the_whole_account(): void
    {
        config(['booking.default_host_email' => 'owner@example.com']);
        User::factory()->create(['name' => 'Cam', 'email' => 'owner@example.com', 'phone' => '555-0100']);
        $property = Property::factory()->create(['host_user_id' => null]);

        $host = $this->getJson("/api/properties/{$property->id}")->assertOk()->json('host');

        $this->assertSame('Cam', $host['name']);
        $this->assertSame(['name', 'avatar_url', 'created_at'], array_keys($host));
    }

    public function test_a_listing_with_its_own_host_shows_that_host(): void
    {
        config(['booking.default_host_email' => 'owner@example.com']);
        User::factory()->create(['name' => 'Cam', 'email' => 'owner@example.com']);
        $property = Property::factory()->create(['host_user_id' => User::factory()->create(['name' => 'Dana'])->id]);

        $this->getJson("/api/properties/{$property->id}")->assertJsonPath('host.name', 'Dana');
    }
}
