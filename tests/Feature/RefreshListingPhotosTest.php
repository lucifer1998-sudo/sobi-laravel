<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class RefreshListingPhotosTest extends TestCase
{
    use RefreshDatabase;

    private User $staff;

    private Property $property;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['staff', 'user'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->property = Property::factory()->create();

        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
    }

    private function photo(string $url, int $order, bool $cover = false): PropertyImage
    {
        return PropertyImage::create(['property_id' => $this->property->id, 'url' => $url, 'order' => $order, 'is_primary' => $cover]);
    }

    private function hospitableHas(array $urls): void
    {
        Http::fake(['hospitable.test/*' => Http::response([
            'data' => array_map(fn ($url) => ['url' => $url, 'caption' => null], $urls),
            'meta' => ['current_page' => 1, 'last_page' => 1],
        ])]);
    }

    private function refresh()
    {
        return $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/photos/refresh");
    }

    private function urls(): array
    {
        return PropertyImage::where('property_id', $this->property->id)->orderBy('order')->get()
            ->map(fn ($image) => $image->getRawOriginal('url').($image->is_primary ? ' (cover)' : ''))->all();
    }

    public function test_hospitable_photos_are_replaced_and_uploaded_ones_kept_after_them(): void
    {
        $this->photo('https://assets.hospitable.com/old-1.jpg', 0, true);
        $this->photo('/storage/listings/uploaded.jpg', 1);
        $this->photo('https://assets.hospitable.com/old-2.jpg', 2);
        $this->hospitableHas(['https://assets.hospitable.com/new-1.jpg', 'https://assets.hospitable.com/new-2.jpg', 'https://assets.hospitable.com/new-3.jpg']);

        $this->refresh()->assertOk()->assertJsonPath('from_hospitable', 3)->assertJsonCount(4, 'images');

        $this->assertSame([
            'https://assets.hospitable.com/new-1.jpg (cover)',
            'https://assets.hospitable.com/new-2.jpg',
            'https://assets.hospitable.com/new-3.jpg',
            '/storage/listings/uploaded.jpg',
        ], $this->urls());
    }

    public function test_an_uploaded_cover_photo_stays_the_cover(): void
    {
        $this->photo('/storage/listings/cover.jpg', 0, true);
        $this->hospitableHas(['https://assets.hospitable.com/new-1.jpg']);

        $this->refresh()->assertOk();

        $this->assertSame(['https://assets.hospitable.com/new-1.jpg', '/storage/listings/cover.jpg (cover)'], $this->urls());
    }

    public function test_nothing_changes_when_hospitable_has_no_photos(): void
    {
        $this->photo('https://assets.hospitable.com/old-1.jpg', 0, true);

        $this->hospitableHas([]);
        $this->refresh()->assertStatus(422);
        $this->assertSame(['https://assets.hospitable.com/old-1.jpg (cover)'], $this->urls());
    }

    public function test_nothing_changes_when_hospitable_fails(): void
    {
        $this->photo('https://assets.hospitable.com/old-1.jpg', 0, true);

        Http::fake(['hospitable.test/*' => Http::response([], 500)]);
        $this->refresh()->assertStatus(502);
        $this->assertSame(['https://assets.hospitable.com/old-1.jpg (cover)'], $this->urls());
    }

    public function test_only_staff_can_refresh(): void
    {
        $guest = User::factory()->create();
        $guest->assignRole('user');

        $this->actingAs($guest)->postJson("/api/a/listings/{$this->property->id}/photos/refresh")->assertForbidden();
    }
}
