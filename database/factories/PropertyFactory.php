<?php

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\Property>
 */
class PropertyFactory extends Factory
{
    /**
     * Property ids are Hospitable UUIDs, so the factory makes one up.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid(),
            'name' => fake()->streetAddress(),
            'public_name' => fake()->sentence(4),
            'listed' => true,
            'currency' => 'USD',
            'checkin_time' => '15:00:00',
            'checkout_time' => '11:00:00',
            'calendar_restricted' => false,
            'address_city' => 'Boston',
            'address_state' => 'MA',
            'capacity_max' => 4,
            'capacity_bedrooms' => 2,
            'capacity_beds' => 2,
            'capacity_bathrooms' => 1,
        ];
    }

    public function unlisted(): static
    {
        return $this->state(fn () => ['listed' => false]);
    }
}
