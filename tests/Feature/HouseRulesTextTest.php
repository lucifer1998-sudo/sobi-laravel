<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class HouseRulesTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_write_house_rules_per_language_and_the_listing_page_shows_them(): void
    {
        Role::create(['name' => 'staff']);
        $staff = User::factory()->create();
        $staff->assignRole('staff');
        $property = Property::factory()->create(['listed' => true, 'description' => 'A flat.']);

        $this->actingAs($staff)->postJson("/api/a/listings/{$property->id}", [
            'name' => $property->name,
            'description' => 'A flat.',
            'min_rent_age' => 21,
            'house_rules_text' => "Quiet hours 10pm to 8am.\nNo shoes inside.",
        ])->assertOk();
        $this->actingAs($staff)->postJson("/api/a/listings/{$property->id}/translations/es", [
            'name' => '', 'description' => '', 'house_rules_text' => 'Silencio de 22:00 a 8:00.',
        ])->assertOk();

        $this->getJson("/api/properties/{$property->id}")->assertJsonPath('house_rules_text', "Quiet hours 10pm to 8am.\nNo shoes inside.");
        $this->getJson("/api/properties/{$property->id}", ['Accept-Language' => 'es'])->assertJsonPath('house_rules_text', 'Silencio de 22:00 a 8:00.');
        // Not translated into French, so French visitors read the English.
        $this->getJson("/api/properties/{$property->id}", ['Accept-Language' => 'fr'])->assertJsonPath('house_rules_text', "Quiet hours 10pm to 8am.\nNo shoes inside.");

        // A save that doesn't send the field leaves it alone.
        $this->actingAs($staff)->postJson("/api/a/listings/{$property->id}", ['name' => $property->name, 'min_rent_age' => 21])->assertOk();
        $this->assertSame("Quiet hours 10pm to 8am.\nNo shoes inside.", $property->fresh()->house_rules_text);
    }
}
