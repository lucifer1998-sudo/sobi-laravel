<?php

namespace App\Services;

use App\Http\Traits\HospitableTrait;
use App\Models\Amenity;
use App\Models\Property;
use App\Models\PropertyAmenity;
use App\Models\PropertyHouseRule;
use App\Models\PropertyImage;
use App\Models\RoomDetail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Turns Hospitable property data into a Sobi listing. Used by
 * hospitable:sync-properties, the property webhooks and the admin
 * "Sync from Hospitable" button. Read only towards Hospitable.
 */
class HospitablePropertyImport
{
    use HospitableTrait;

    /**
     * Imports a property Sobi doesn't have yet. A property Sobi already has is
     * left alone apart from its Hospitable bookkeeping: its content belongs to
     * Sobi after the first import, so edits made in the admin are never
     * overwritten. Returns "created" or "seen".
     */
    public function import(array $propertyData): string
    {
        $propertyId = $propertyData['id'] ?? null;

        if (! $propertyId) {
            throw new \Exception('Property ID is missing');
        }

        $existing = Property::find($propertyId);

        if ($existing) {
            $existing->update([
                'hospitable_status' => 'active',
                'hospitable_seen_at' => now(),
                'parent_id' => $propertyData['parent_child']['parent'] ?? $existing->parent_id,
            ]);

            return 'seen';
        }

        $propertyAttributes = $this->mapPropertyData($propertyData);

        DB::transaction(function () use ($propertyId, $propertyAttributes, $propertyData) {
            // New properties stay hidden until somebody has set their fees,
            // payment terms and translations, whatever Hospitable says.
            Property::create(array_merge($propertyAttributes, [
                'id' => $propertyId,
                'listed' => false,
                'hospitable_status' => 'active',
                'hospitable_imported_at' => now(),
                'hospitable_seen_at' => now(),
            ]));

            if (isset($propertyData['house_rules'])) {
                $this->syncHouseRules($propertyId, $propertyData);
            }

            if (isset($propertyData['amenities']) && is_array($propertyData['amenities'])) {
                $this->syncAmenities($propertyId, $propertyData['amenities']);
            }

            $this->syncImages($propertyId);

            if (isset($propertyData['room_details']) && is_array($propertyData['room_details'])) {
                $this->syncRoomDetails($propertyId, $propertyData['room_details']);
            }
        });

        return 'created';
    }

    /**
     * Copies Hospitable's current content over a property Sobi already has.
     * Only for an admin who asks for a fresh copy of one listing; the normal
     * sync never does this. Whether the listing is published is kept.
     */
    public function reimport(Property $property, array $propertyData): void
    {
        $attributes = $this->mapPropertyData($propertyData);
        unset($attributes['listed']);

        DB::transaction(function () use ($property, $attributes, $propertyData) {
            $property->update(array_merge($attributes, ['hospitable_seen_at' => now()]));

            if (isset($propertyData['house_rules'])) {
                $this->syncHouseRules($property->id, $propertyData);
            }
            if (isset($propertyData['amenities']) && is_array($propertyData['amenities'])) {
                $this->syncAmenities($property->id, $propertyData['amenities']);
            }
            $this->syncImages($property->id);
            if (isset($propertyData['room_details']) && is_array($propertyData['room_details'])) {
                $this->syncRoomDetails($property->id, $propertyData['room_details']);
            }
        });
    }

    /**
     * Flags a property Hospitable deleted, merged away, or stopped returning.
     * Nothing is unlisted or deleted; the admin sees a badge and decides.
     */
    public function flag(string $propertyId, string $status): void
    {
        Property::whereKey($propertyId)->update(['hospitable_status' => $status]);
    }

    /**
     * Map API property data to database attributes.
     */
    protected function mapPropertyData(array $data): array
    {
        $address = $data['address'] ?? [];
        $coordinates = $address['coordinates'] ?? [];
        $capacity = $data['capacity'] ?? [];
        $parentChild = $data['parent_child'] ?? null;

        // Extract parent_id from parent_child relationship
        $parentId = null;
        if ($parentChild && isset($parentChild['parent']) && $parentChild['parent'] !== null) {
            $parentId = $parentChild['parent'];
        }

        return [
            'parent_id' => $parentId,
            'name' => $data['name'] ?? '',
            'public_name' => $data['public_name'] ?? null,
            'picture_url' => $data['picture'] ?? null,
            'timezone_offset' => $data['timezone'] ?? null,
            'listed' => $data['listed'] ?? false,
            'currency' => $data['currency'] ?? null,
            'summary' => $data['summary'] ?? null,
            'description' => $data['description'] ?? null,
            'checkin_time' => $this->parseTime($data['checkin'] ?? null),
            'checkout_time' => $this->parseTime($data['checkout'] ?? null),
            'property_type' => $data['property_type'] ?? null,
            'room_type' => $data['room_type'] ?? null,
            'calendar_restricted' => $data['calendar_restricted'] ?? false,

            // Address fields
            'address_number' => $address['number'] ?? null,
            'address_street' => $address['street'] ?? null,
            'address_city' => $address['city'] ?? null,
            'address_state' => $address['state'] ?? null,
            'address_postcode' => $address['postcode'] ?? null,
            'address_country_code' => $address['country'] ?? null,
            'address_country_name' => $address['country_name'] ?? null,
            'address_display' => $address['display'] ?? null,
            'latitude' => isset($coordinates['latitude']) ? (float) $coordinates['latitude'] : null,
            'longitude' => isset($coordinates['longitude']) ? (float) $coordinates['longitude'] : null,

            // Capacity fields
            'capacity_max' => $capacity['max'] ?? null,
            'capacity_bedrooms' => $capacity['bedrooms'] ?? null,
            'capacity_beds' => $capacity['beds'] ?? null,
            'capacity_bathrooms' => $capacity['bathrooms'] ?? null,
        ];
    }

    /**
     * Sync house rules for a property.
     */
    protected function syncHouseRules(string $propertyId, array $propertyData): void
    {
        $houseRules = $propertyData['house_rules'] ?? [];

        // Extract house rules (values can be boolean or null)
        $petsAllowed = $houseRules['pets_allowed'] ?? false;
        $smokingAllowed = $houseRules['smoking_allowed'] ?? false;
        $eventsAllowed = $houseRules['events_allowed'] ?? false;

        // Convert null to false (database expects boolean)
        $petsAllowed = $petsAllowed === null ? false : (bool) $petsAllowed;
        $smokingAllowed = $smokingAllowed === null ? false : (bool) $smokingAllowed;
        $eventsAllowed = $eventsAllowed === null ? false : (bool) $eventsAllowed;

        PropertyHouseRule::updateOrCreate(
            ['property_id' => $propertyId],
            [
                'pets_allowed' => $petsAllowed,
                'smoking_allowed' => $smokingAllowed,
                'events_allowed' => $eventsAllowed,
            ]
        );
    }

    /**
     * Sync amenities for a property.
     */
    protected function syncAmenities(string $propertyId, array $amenities): void
    {
        // Delete existing amenities
        PropertyAmenity::where('property_id', $propertyId)->delete();

        // Insert new amenities
        foreach ($amenities as $amenity) {
            $amenityName = is_array($amenity)
                ? ($amenity['name'] ?? $amenity['title'] ?? $amenity['label'] ?? '')
                : (string) $amenity;

            if (! empty($amenityName)) {
                // Find or create the amenity
                $amenity = Amenity::firstOrCreate(
                    ['name' => $amenityName],
                    [
                        'id' => (string) \Illuminate\Support\Str::uuid(),
                        'display_name' => ucfirst(str_replace('_', ' ', $amenityName)),
                        'icon_url' => null,
                    ]
                );

                // Link the amenity to the property
                PropertyAmenity::create([
                    'property_id' => $propertyId,
                    'amenity_id' => $amenity->id,
                ]);
            }
        }
    }

    /**
     * Sync images for a property from the Hospitable API.
     */
    protected function syncImages(string $propertyId): void
    {
        try {
            // Fetch images from API with pagination support
            $allImages = [];
            $page = 1;
            $perPage = 100;

            do {
                $response = $this->getPropertyImages($propertyId, [
                    'page' => $page,
                    'per_page' => $perPage,
                ]);

                if (! $response) {
                    break;
                }

                // Extract images from response (handle different response structures)
                $images = $response['data'] ?? $response['images'] ?? $response;

                if (! is_array($images) || empty($images)) {
                    break;
                }

                $allImages = array_merge($allImages, $images);

                // Check if there are more pages
                $meta = $response['meta'] ?? [];
                $currentPage = $meta['current_page'] ?? $page;
                $lastPage = $meta['last_page'] ?? null;

                if ($lastPage && $currentPage < $lastPage) {
                    $page++;
                } else {
                    break;
                }
            } while (true);

            // Delete existing images
            PropertyImage::where('property_id', $propertyId)->delete();

            // Insert new images
            foreach ($allImages as $index => $imageData) {
                $imageUrl = null;
                $caption = null;

                // Handle different response structures
                if (is_string($imageData)) {
                    $imageUrl = $imageData;
                } elseif (is_array($imageData)) {
                    $imageUrl = $imageData['url'] ?? $imageData['picture'] ?? $imageData['image_url'] ?? $imageData['src'] ?? null;
                    $caption = $imageData['caption'] ?? $imageData['description'] ?? $imageData['title'] ?? null;
                }

                if (! empty($imageUrl)) {
                    PropertyImage::create([
                        'property_id' => $propertyId,
                        'url' => $imageUrl,
                        'caption' => $caption,
                        'order' => $index,
                        'is_primary' => $index === 0, // First image is primary
                    ]);
                }
            }
        } catch (\Exception $e) {
            // Log error but don't fail the entire sync
            Log::warning("Failed to sync images for property {$propertyId}: ".$e->getMessage());
        }
    }

    /**
     * Sync room details for a property.
     */
    protected function syncRoomDetails(string $propertyId, array $roomDetails): void
    {
        // Delete existing room details
        RoomDetail::where('property_id', $propertyId)->delete();

        // Insert new room details
        foreach ($roomDetails as $roomDetail) {
            $type = $roomDetail['type'] ?? null;
            $beds = $roomDetail['beds'] ?? [];

            if (! empty($type)) {
                RoomDetail::create([
                    'property_id' => $propertyId,
                    'type' => $type,
                    'beds' => ! empty($beds) ? $beds : null,
                ]);
            }
        }
    }

    /**
     * Parse time string to time format or return null.
     *
     * @param  mixed  $time
     */
    protected function parseTime($time): ?string
    {
        if (empty($time)) {
            return null;
        }

        if ($time instanceof Carbon) {
            return $time->format('H:i:s');
        }

        try {
            // Try to parse as time (HH:MM or HH:MM:SS)
            if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $time, $matches)) {
                return sprintf('%02d:%02d:%02d', $matches[1], $matches[2], $matches[3] ?? 0);
            }

            // Try to parse as datetime
            $carbon = Carbon::parse($time);

            return $carbon->format('H:i:s');
        } catch (\Exception $e) {
            return null;
        }
    }
}
