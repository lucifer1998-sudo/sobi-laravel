<?php

namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyTax;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SyncTaxesTest extends TestCase
{
    use RefreshDatabase;

    private function hospitableTax(string $id, string $name, float $rate, array $changes = []): array
    {
        return array_merge([
            'identifier' => $id,
            'name' => $name,
            'jurisdictional_name' => "{$name} (MA/BOSTON)",
            'tax_type' => 'lodging',
            'jurisdiction_type' => 'State',
            'charge_type' => 'percent',
            'calculation_type' => 'per-reservation',
            'value' => ['value' => $rate, 'formatted_string' => ''],
            'subjects' => ['nightly-rate', 'cleaning-fees'],
            'max_number_of_nights' => 30,
            'is_active' => ['airbnb-official' => false, 'direct' => true],
        ], $changes);
    }

    public function test_direct_percentage_taxes_are_copied_and_ones_gone_from_hospitable_are_removed(): void
    {
        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
        $property = Property::factory()->create(['hospitable_status' => 'active']);
        PropertyTax::create([
            'property_id' => $property->id, 'hospitable_id' => 'old', 'name' => 'Old tax', 'jurisdictional_name' => 'Old tax',
            'tax_type' => 'lodging', 'jurisdiction_type' => 'State', 'rate' => 0.01, 'subjects' => ['nightly-rate'],
        ]);

        Http::fake(['*/taxes' => Http::response(['data' => [
            $this->hospitableTax('state', 'State lodging tax', 0.057),
            $this->hospitableTax('airbnb_only', 'City lodging tax', 0.03, ['is_active' => ['airbnb-official' => true, 'direct' => false]]),
            $this->hospitableTax('flat', 'City fee', 5, ['charge_type' => 'flat']),
        ]])]);

        $this->artisan('hospitable:sync-taxes')->assertSuccessful();

        $taxes = PropertyTax::where('property_id', $property->id)->get();
        $this->assertSame(['state'], $taxes->pluck('hospitable_id')->all());
        $this->assertSame(0.057, $taxes[0]->rate);
        $this->assertSame(30, $taxes[0]->max_nights);
        $this->assertSame(['nightly-rate', 'cleaning-fees'], $taxes[0]->subjects);
        $this->assertSame('State', $taxes[0]->jurisdiction_type);
    }

    public function test_hospitable_not_answering_keeps_the_taxes_we_had(): void
    {
        config(['services.hospitable.api_url' => 'https://hospitable.test/v2', 'services.hospitable.api_key' => 'token']);
        $property = Property::factory()->create(['hospitable_status' => 'active']);
        PropertyTax::create([
            'property_id' => $property->id, 'hospitable_id' => 'state', 'name' => 'State lodging tax', 'jurisdictional_name' => 'State lodging tax',
            'tax_type' => 'lodging', 'jurisdiction_type' => 'State', 'rate' => 0.057, 'subjects' => ['nightly-rate'],
        ]);
        Http::fake(['*' => Http::response([], 500)]);

        $this->artisan('hospitable:sync-taxes')->assertSuccessful();

        $this->assertSame(1, PropertyTax::where('property_id', $property->id)->count());
    }
}
