<?php

namespace App\Services;

use App\Http\Traits\HospitableTrait;
use App\Models\Property;
use App\Models\PropertyBookingSettings;

/**
 * Reads a listing's booking settings from Hospitable (fees, instant book,
 * guest limit, check-in times, pets) and turns them into Sobi's. Read only.
 * Sobi owns these settings; Hospitable's values are only a starting point
 * that staff copy in (the Fees section, or hospitable:import-settings).
 *
 * Where Hospitable has a "direct" override for a fee, that one is used, since
 * Sobi bookings are direct bookings.
 */
class HospitablePricing
{
    use HospitableTrait;

    private const MODES = ['per-stay' => 'per_stay', 'per-night' => 'per_night'];

    // Pet fees can also be charged for each pet; cleaning can't.
    private const PET_MODES = self::MODES + ['per-pet-per-stay' => 'per_pet_per_stay', 'per-pet-per-night' => 'per_pet_per_night'];

    // Hospitable's fixed extra fees. Sobi has no field for them, so any that
    // are set become "other fees" for short stays.
    private const OTHER_FEES = [
        'short_term_cleaning_fee' => 'Short-term cleaning fee',
        'linens_fee' => 'Linens fee',
        'management_fee' => 'Management fee',
        'community_fee' => 'Community fee',
        'resort_fee' => 'Resort fee',
    ];

    /**
     * ['fees' => fields to fill, 'other_fees' => short-stay other fees,
     *  'notes' => what couldn't be copied and why, 'maximum_occupancy' => ?int],
     * or null when Hospitable did not answer.
     */
    public function suggestedFees(Property $property): ?array
    {
        $pricing = $this->executeApiCall('GET', "properties/{$property->id}/pricing");

        if (! isset($pricing['data'])) {
            return null;
        }

        $data = $pricing['data'];
        $fees = [];
        $notes = [];

        foreach (['cleaning_fee' => 'Cleaning fee', 'pet_fee' => 'Pet fee'] as $field => $label) {
            $fee = $this->forDirect($data[$field] ?? null);
            if ($fee === null) {
                continue;
            }
            $modes = $field === 'pet_fee' ? self::PET_MODES : self::MODES;
            $mode = $modes[$fee['calculation_method'] ?? ''] ?? null;
            if (($fee['type'] ?? null) !== 'fixed' || $mode === null) {
                $notes[] = "{$label}: Hospitable charges it as \"{$fee['type']}, {$fee['calculation_method']}\", which Sobi can't copy. Set it by hand.";

                continue;
            }
            $fees[$field] = (int) ($fee['value']['amount'] ?? 0);
            $fees["{$field}_mode"] = $mode;
        }

        $extraGuest = $this->forDirect($data['extra_guest_fee'] ?? null);
        if ($extraGuest !== null) {
            if (($extraGuest['type'] ?? null) === 'fixed' && ($extraGuest['calculation_method'] ?? null) === 'per-guest-per-night') {
                $fees['extra_guest_fee'] = (int) ($extraGuest['value']['amount'] ?? 0);
            } else {
                $notes[] = "Extra guest fee: Hospitable charges it as \"{$extraGuest['type']}, {$extraGuest['calculation_method']}\", which Sobi can't copy. Set it by hand.";
            }
        }

        // "Guests included" only matters when extra guests pay something.
        $guestsIncluded = $this->forDirect($data['guests_included'] ?? null);
        if (($fees['extra_guest_fee'] ?? 0) > 0 && $guestsIncluded) {
            $fees['extra_guest_threshold'] = (int) $guestsIncluded;
        } elseif (array_key_exists('extra_guest_fee', $fees)) {
            $fees['extra_guest_threshold'] = null;
        }

        $otherFees = [];
        foreach (self::OTHER_FEES as $field => $label) {
            $fee = $this->forDirect($data[$field] ?? null);
            if ($fee === null || (int) ($fee['value']['amount'] ?? 0) <= 0) {
                continue;
            }
            $mode = str_replace('-', '_', (string) ($fee['calculation_method'] ?? ''));
            if (($fee['type'] ?? null) !== 'fixed' || ! in_array($mode, PropertyBookingSettings::OTHER_FEE_MODES, true)) {
                $notes[] = "{$label}: Hospitable charges it as \"{$fee['type']}, {$fee['calculation_method']}\", which Sobi can't copy. Set it by hand.";

                continue;
            }
            // A fixed id, so copying again updates this fee instead of adding it twice.
            $otherFees[] = [
                'id' => "hospitable_{$field}",
                'name' => ['en' => $label, 'es' => '', 'fr' => ''],
                'amount' => (int) $fee['value']['amount'],
                'mode' => $mode,
            ];
        }

        $acceptance = $this->acceptanceMode($property);
        if ($acceptance !== null) {
            $fees['acceptance_mode'] = $acceptance;
        }

        $maximum = $this->forDirect($data['maximum_occupancy'] ?? null);

        return [
            'fees' => $fees,
            'other_fees' => $otherFees,
            'notes' => $notes,
            'maximum_occupancy' => $maximum ? (int) $maximum : null,
        ];
    }

    /**
     * Sobi's acceptance mode from Hospitable's instant book: "instant-all"
     * accepts every booking, anything else ("manual", "instant-low-risk")
     * reviews first, since Sobi can't judge a guest's risk the way Hospitable
     * does. Null when Hospitable did not answer.
     */
    public function acceptanceMode(Property $property): ?string
    {
        $settings = $this->executeApiCall('GET', "properties/{$property->id}/availability-settings");
        $instantBook = $this->forDirect($settings['data']['instant_book'] ?? null);

        if ($instantBook === null) {
            return null;
        }

        return $instantBook === 'instant-all' ? 'auto' : 'manual';
    }

    /**
     * Guest limit, check-in and checkout times, and whether pets are allowed,
     * from Hospitable's listing. Null when Hospitable did not answer.
     */
    public function listingBasics(Property $property): ?array
    {
        $listing = $this->executeApiCall('GET', "properties/{$property->id}");

        if (! isset($listing['data'])) {
            return null;
        }

        $data = $listing['data'];

        return [
            'capacity_max' => isset($data['capacity']['max']) ? (int) $data['capacity']['max'] : null,
            'checkin_time' => $data['checkin'] ?? null,
            'checkout_time' => $data['checkout'] ?? null,
            'pets_allowed' => isset($data['house_rules']['pets_allowed']) ? (bool) $data['house_rules']['pets_allowed'] : null,
        ];
    }

    /**
     * Hospitable's value for direct bookings: the "direct" override if set,
     * otherwise the default.
     */
    private function forDirect(?array $setting): mixed
    {
        if ($setting === null) {
            return null;
        }

        return $setting['overrides']['direct'] ?? $setting['default'] ?? null;
    }
}
