<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ListingCoverPhotoTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_cover_is_the_listings_own_photo_and_the_airbnb_link_only_a_fallback(): void
    {
        $property = Property::factory()->create(['picture_url' => 'https://a0.muscache.com/old.jpeg']);
        $this->assertSame('https://a0.muscache.com/old.jpeg', $property->coverPhotoUrl());

        PropertyImage::create(['property_id' => $property->id, 'url' => 'https://assets.hospitable.com/second.jpg', 'order' => 0, 'is_primary' => false]);
        PropertyImage::create(['property_id' => $property->id, 'url' => 'https://assets.hospitable.com/cover.jpg', 'order' => 1, 'is_primary' => true]);

        $this->assertSame('https://assets.hospitable.com/cover.jpg', $property->fresh()->coverPhotoUrl());
    }
}
