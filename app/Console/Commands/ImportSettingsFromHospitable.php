<?php

namespace App\Console\Commands;

use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Services\HospitablePricing;
use Illuminate\Console\Command;

/**
 * Starts each listing's Sobi booking settings from Hospitable: cleaning, pet
 * and extra guest fees, guests included, whether bookings are accepted
 * automatically, the guest limit, check-in and checkout times, and whether
 * pets are allowed. Read only on Hospitable's side.
 *
 * Listings whose fees were already set in Sobi are left alone unless
 * --overwrite is given, because after this Sobi owns these settings.
 */
class ImportSettingsFromHospitable extends Command
{
    protected $signature = 'hospitable:import-settings
                            {--property= : Only this listing}
                            {--overwrite : Replace settings already set in Sobi}';

    protected $description = 'Copy fees, acceptance, guest limit, check-in times and pets from Hospitable into Sobi (read only)';

    public function handle(HospitablePricing $hospitable): int
    {
        $properties = $this->option('property')
            ? Property::whereKey($this->option('property'))->get()
            // Listings flagged removed by hospitable:sync-properties are gone from Hospitable.
            : Property::where('hospitable_status', 'active')->orderBy('name')->get();

        foreach ($properties as $property) {
            $settings = PropertyBookingSettings::for($property);
            $alreadySet = $settings->exists
                && ($settings->cleaning_fee > 0 || $settings->pet_fee > 0 || $settings->extra_guest_fee > 0);

            if ($alreadySet && ! $this->option('overwrite')) {
                $this->line("{$property->name}: already set in Sobi, left alone.");

                continue;
            }

            $suggested = $hospitable->suggestedFees($property);
            $basics = $hospitable->listingBasics($property);
            if ($suggested === null || $basics === null) {
                $this->error("{$property->name}: Hospitable did not answer.");

                continue;
            }

            $settings->fill($suggested['fees']);
            $settings->other_fees = PropertyBookingSettings::mergeOtherFees($settings->other_fees ?: [], $suggested['other_fees']);
            // The extra guest fee needs a number of guests to start after.
            if ($settings->extra_guest_fee > 0 && ! $settings->extra_guest_threshold) {
                $settings->extra_guest_fee = 0;
                $suggested['notes'][] = 'Extra guest fee: Hospitable has no "guests included", so it was left off.';
            }
            $settings->save();

            // The guest limit for direct bookings is pricing's maximum
            // occupancy, falling back to the listing's capacity.
            $capacity = $suggested['maximum_occupancy'] ?? $basics['capacity_max'];
            $listingChanges = array_filter([
                'capacity_max' => $capacity,
                'checkin_time' => $basics['checkin_time'],
                'checkout_time' => $basics['checkout_time'],
            ], fn ($value) => $value !== null);
            $property->update($listingChanges);

            if ($basics['pets_allowed'] !== null) {
                $property->houseRules()->updateOrCreate(['property_id' => $property->id], ['pets_allowed' => $basics['pets_allowed']]);
            }

            $this->info(sprintf(
                '%s: up to %s guests, %s, pets %s, check-in %s, checkout %s.',
                $property->name,
                $capacity ?? '?',
                $settings->acceptance_mode === 'auto' ? 'accepts automatically' : 'reviews each booking',
                $basics['pets_allowed'] ? 'allowed' : 'not allowed',
                $basics['checkin_time'] ?? '?',
                $basics['checkout_time'] ?? '?',
            ));
            $this->line(sprintf(
                '  Fees: cleaning %s (%s), pet %s (%s), extra guest %s%s.',
                $this->money($settings->cleaning_fee),
                $settings->cleaning_fee_mode,
                $this->money($settings->pet_fee),
                $settings->pet_fee_mode,
                $this->money($settings->extra_guest_fee),
                $settings->extra_guest_threshold ? " after {$settings->extra_guest_threshold} guests" : '',
            ));
            foreach ($settings->other_fees as $fee) {
                $this->line(sprintf('  Other fee: %s %s (%s).', $fee['name']['en'], $this->money($fee['amount']), $fee['mode']));
            }
            foreach ($suggested['notes'] as $note) {
                $this->warn("  {$note}");
            }
        }

        return self::SUCCESS;
    }

    private function money(int $cents): string
    {
        return '$'.number_format($cents / 100, 2);
    }
}
