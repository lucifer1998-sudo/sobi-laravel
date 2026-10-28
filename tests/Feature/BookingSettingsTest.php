<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class BookingSettingsTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Role::create(['name' => 'staff']);
        Role::create(['name' => 'user']);
        $this->staff = User::factory()->create();
        $this->staff->assignRole('staff');
        $this->property = Property::factory()->create();
    }

    private function save(array $fields)
    {
        return $this->actingAs($this->staff)->postJson("/api/a/listings/{$this->property->id}/booking-settings", $fields);
    }

    public function test_a_listing_with_nothing_set_gets_no_fees_and_one_payment(): void
    {
        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/booking-settings")
            ->assertOk()
            ->assertJsonPath('acceptance_mode', 'auto')
            ->assertJsonPath('cleaning_fee', 0)
            ->assertJsonPath('long_stay_nights', 30)
            ->assertJsonPath('payment_terms', [['percent' => 100, 'days_before_check_in' => null]]);

        $this->assertSame(0, PropertyBookingSettings::count());
    }

    public function test_each_section_saves_only_its_own_fields(): void
    {
        $this->save(['cleaning_fee' => 9500, 'cleaning_fee_mode' => 'per_stay', 'pet_fee' => 2500, 'pet_fee_mode' => 'per_night'])->assertOk();
        $this->save(['payment_terms' => [['percent' => 50], ['days_before_check_in' => 30]]])->assertOk();

        $settings = PropertyBookingSettings::firstOrFail();
        $this->assertSame(9500, $settings->cleaning_fee);
        $this->assertSame('per_night', $settings->pet_fee_mode);
        $this->assertSame([
            ['percent' => 50, 'days_before_check_in' => null],
            ['percent' => 50, 'days_before_check_in' => 30],
        ], $settings->payment_terms);
    }

    public function test_the_vrbo_example_works_and_the_last_payment_is_the_remainder(): void
    {
        // 40% at booking, 40% 60 days before, the rest 30 days before. The
        // last percentage sent is ignored: it is always the remainder.
        $this->save(['payment_terms' => [
            ['percent' => 40, 'days_before_check_in' => 90],
            ['percent' => 40, 'days_before_check_in' => 60],
            ['percent' => 5, 'days_before_check_in' => 30],
        ]])->assertOk()
            ->assertJsonPath('payment_terms', [
                ['percent' => 40, 'days_before_check_in' => null],
                ['percent' => 40, 'days_before_check_in' => 60],
                ['percent' => 20, 'days_before_check_in' => 30],
            ]);
    }

    public function test_earlier_payments_must_leave_something_for_the_last(): void
    {
        $this->save(['payment_terms' => [
            ['percent' => 60],
            ['percent' => 40, 'days_before_check_in' => 60],
            ['days_before_check_in' => 30],
        ]])->assertStatus(422)->assertJsonValidationErrors('payment_terms');
    }

    public function test_later_payments_must_fall_closer_to_check_in(): void
    {
        $this->save(['payment_terms' => [
            ['percent' => 30],
            ['percent' => 30, 'days_before_check_in' => 30],
            ['days_before_check_in' => 60],
        ]])->assertStatus(422)->assertJsonValidationErrors('payment_terms.2.days_before_check_in');
    }

    public function test_more_than_three_payments_and_missing_due_dates_are_refused(): void
    {
        $this->save(['payment_terms' => [['percent' => 25], ['percent' => 25, 'days_before_check_in' => 90], ['percent' => 25, 'days_before_check_in' => 60], ['days_before_check_in' => 30]]])
            ->assertStatus(422);

        $this->save(['payment_terms' => [['percent' => 50], ['percent' => 50]]])
            ->assertStatus(422)->assertJsonValidationErrors('payment_terms.1.days_before_check_in');
    }

    public function test_an_extra_guest_fee_needs_the_number_of_guests_it_starts_after(): void
    {
        $this->save(['extra_guest_fee' => 2000])->assertStatus(422)->assertJsonValidationErrors('extra_guest_threshold');
        $this->save(['extra_guest_fee' => 2000, 'extra_guest_threshold' => 4])->assertOk()->assertJsonPath('extra_guest_threshold', 4);
    }

    public function test_only_owners_and_staff_can_see_or_change_it(): void
    {
        $guest = User::factory()->create();
        $guest->assignRole('user');

        $this->actingAs($guest)->getJson("/api/a/listings/{$this->property->id}/booking-settings")->assertForbidden();
        $this->actingAs($guest)->postJson("/api/a/listings/{$this->property->id}/booking-settings", ['cleaning_fee' => 1])->assertForbidden();
    }

    /**
     * Hospitable's pricing as the API returns it: Luke Rd #1's shape, with a
     * direct override on the cleaning fee and a percentage pet fee.
     */
    private function fakeHospitablePricing(array $changes = []): void
    {
        $fee = fn (int $amount, string $method, string $type = 'fixed', $direct = null) => [
            'default' => ['type' => $type, 'value' => ['amount' => $amount, 'formatted' => ''], 'calculation_method' => $method],
            'overrides' => ['airbnb' => null, 'direct' => $direct, 'vrbo' => null],
        ];

        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
        Http::fake([
            '*/availability-settings' => Http::response(['data' => ['instant_book' => ['default' => 'manual', 'overrides' => ['direct' => null]]]]),
            '*/pricing' => Http::response(['data' => array_merge([
                'currency' => 'USD',
                'cleaning_fee' => $fee(18900, 'per-stay', 'fixed', ['type' => 'fixed', 'value' => ['amount' => 20000], 'calculation_method' => 'per-stay']),
                'pet_fee' => $fee(10, 'per-stay', 'percent'),
                'extra_guest_fee' => $fee(2000, 'per-guest-per-night'),
                'guests_included' => ['default' => 3, 'overrides' => ['direct' => null]],
                'maximum_occupancy' => ['default' => 4, 'overrides' => ['direct' => null]],
            ], $changes)]),
            '*' => Http::response(['data' => [
                'capacity' => ['max' => 4],
                'checkin' => '16:00',
                'checkout' => '10:00',
                'house_rules' => ['pets_allowed' => true],
            ]]),
        ]);
    }

    public function test_hospitables_fees_are_suggested_using_the_direct_override(): void
    {
        $this->fakeHospitablePricing();

        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/booking-settings/hospitable-fees")
            ->assertOk()
            ->assertJsonPath('fees.cleaning_fee', 20000)
            ->assertJsonPath('fees.cleaning_fee_mode', 'per_stay')
            ->assertJsonPath('fees.extra_guest_fee', 2000)
            ->assertJsonPath('fees.extra_guest_threshold', 3)
            ->assertJsonMissingPath('fees.pet_fee')
            ->assertJsonPath('notes.0', fn ($note) => str_starts_with($note, 'Pet fee:'))
            ->assertJsonPath('fees.acceptance_mode', 'manual')
            ->assertJsonPath('maximum_occupancy', 4)
            ->assertJsonPath('capacity_max', $this->property->capacity_max);

        // Only suggested: nothing is saved until staff save the form.
        $this->assertSame(0, PropertyBookingSettings::count());
    }

    public function test_the_import_command_fills_listings_without_settings_and_leaves_set_ones(): void
    {
        $this->fakeHospitablePricing();
        $setByHand = Property::factory()->create();
        PropertyBookingSettings::for($setByHand)->fill(['cleaning_fee' => 9900])->save();

        $this->artisan('hospitable:import-settings')->assertSuccessful();

        $imported = PropertyBookingSettings::for($this->property);
        $this->assertSame(20000, $imported->cleaning_fee);
        $this->assertSame(2000, $imported->extra_guest_fee);
        $this->assertSame(3, $imported->extra_guest_threshold);
        $this->assertSame(0, $imported->pet_fee);
        $this->assertSame('manual', $imported->acceptance_mode);
        $listing = $this->property->fresh();
        $this->assertSame(4, $listing->capacity_max);
        $this->assertSame('16:00', substr((string) $listing->checkin_time, 0, 5));
        $this->assertTrue((bool) $listing->houseRules->pets_allowed);
        $this->assertSame(9900, PropertyBookingSettings::for($setByHand)->cleaning_fee);

        $this->artisan('hospitable:import-settings', ['--property' => $setByHand->id, '--overwrite' => true])->assertSuccessful();
        $this->assertSame(20000, PropertyBookingSettings::for($setByHand)->cleaning_fee);
    }

    public function test_the_import_command_skips_listings_gone_from_hospitable(): void
    {
        $this->fakeHospitablePricing();
        $removed = Property::factory()->create(['hospitable_status' => 'removed']);

        $this->artisan('hospitable:import-settings')->assertSuccessful();

        $this->assertFalse(PropertyBookingSettings::where('property_id', $removed->id)->exists());
        $this->assertTrue(PropertyBookingSettings::where('property_id', $this->property->id)->exists());
    }

    public function test_a_per_pet_fee_is_copied_as_per_pet(): void
    {
        $this->fakeHospitablePricing(['pet_fee' => [
            'default' => ['type' => 'fixed', 'value' => ['amount' => 15000], 'calculation_method' => 'per-pet-per-stay'],
            'overrides' => ['direct' => null],
        ]]);

        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/booking-settings/hospitable-fees")
            ->assertJsonPath('fees.pet_fee', 15000)
            ->assertJsonPath('fees.pet_fee_mode', 'per_pet_per_stay');
    }

    public function test_other_fees_are_saved_with_an_id_and_validated(): void
    {
        $this->save([
            'other_fees' => [['name' => ['en' => ' Linens ', 'es' => 'Ropa de cama'], 'amount' => 3000, 'mode' => 'per_night']],
            'long_other_fees' => [['id' => 'kept', 'name' => ['en' => 'Parking', 'fr' => ''], 'amount' => 5000, 'mode' => 'per_month']],
        ])->assertOk()
            ->assertJsonPath('other_fees.0.name', ['en' => 'Linens', 'es' => 'Ropa de cama', 'fr' => ''])
            ->assertJsonPath('other_fees.0.id', fn ($id) => is_string($id) && $id !== '')
            ->assertJsonPath('long_other_fees.0.id', 'kept');

        $this->save(['other_fees' => [['name' => ['en' => ''], 'amount' => 3000, 'mode' => 'per_stay']]])
            ->assertJsonValidationErrors('other_fees.0.name.en');
        // Per month is for long stays only.
        $this->save(['other_fees' => [['name' => ['en' => 'Parking'], 'amount' => 3000, 'mode' => 'per_month']]])
            ->assertJsonValidationErrors('other_fees.0.mode');
        $this->save(['long_other_fees' => [['name' => ['en' => 'Wifi'], 'amount' => 3000, 'mode' => 'per_guest_per_night']]])
            ->assertJsonValidationErrors('long_other_fees.0.mode');

        // An empty list removes them all.
        $this->save(['other_fees' => []])->assertOk()->assertJsonPath('other_fees', []);
    }

    public function test_hospitables_extra_fees_are_suggested_as_short_stay_other_fees(): void
    {
        $fee = fn (int $amount, string $method, string $type = 'fixed') => [
            'default' => ['type' => $type, 'value' => ['amount' => $amount], 'calculation_method' => $method],
            'overrides' => ['direct' => null],
        ];
        $this->fakeHospitablePricing([
            'linens_fee' => $fee(2500, 'per-stay'),
            'resort_fee' => $fee(500, 'per-guest-per-night'),
            'community_fee' => $fee(0, 'per-stay'),
            'management_fee' => $fee(5, 'per-stay', 'percent'),
        ]);

        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/booking-settings/hospitable-fees")
            ->assertJsonPath('other_fees', [
                ['id' => 'hospitable_linens_fee', 'name' => ['en' => 'Linens fee', 'es' => '', 'fr' => ''], 'amount' => 2500, 'mode' => 'per_stay'],
                ['id' => 'hospitable_resort_fee', 'name' => ['en' => 'Resort fee', 'es' => '', 'fr' => ''], 'amount' => 500, 'mode' => 'per_guest_per_night'],
            ])
            ->assertJsonPath('notes', fn ($notes) => collect($notes)->contains(fn ($note) => str_starts_with($note, 'Management fee:')));

        // The import keeps fees typed in by hand and updates copied ones.
        PropertyBookingSettings::for($this->property)->fill(['other_fees' => [
            ['id' => 'by_hand', 'name' => ['en' => 'Towels', 'es' => '', 'fr' => ''], 'amount' => 100, 'mode' => 'per_stay'],
            ['id' => 'hospitable_linens_fee', 'name' => ['en' => 'Linens fee', 'es' => '', 'fr' => ''], 'amount' => 1, 'mode' => 'per_stay'],
        ]])->save();
        $this->artisan('hospitable:import-settings', ['--property' => $this->property->id, '--overwrite' => true])->assertSuccessful();

        $saved = collect(PropertyBookingSettings::for($this->property)->other_fees)->pluck('amount', 'id')->all();
        $this->assertSame(['by_hand' => 100, 'hospitable_linens_fee' => 2500, 'hospitable_resort_fee' => 500], $saved);
    }

    public function test_hospitable_not_answering_is_said_plainly(): void
    {
        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
        Http::fake(['*' => Http::response([], 500)]);

        $this->actingAs($this->staff)->getJson("/api/a/listings/{$this->property->id}/booking-settings/hospitable-fees")
            ->assertStatus(502);
    }
}
