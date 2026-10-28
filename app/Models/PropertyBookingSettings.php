<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PropertyBookingSettings extends Model
{
    /**
     * One payment, due in full at booking.
     */
    public const SINGLE_PAYMENT = [['percent' => 100, 'days_before_check_in' => null]];

    /**
     * How an "other fee" staff have named themselves can be charged.
     */
    public const OTHER_FEE_MODES = ['per_stay', 'per_night', 'per_guest_per_stay', 'per_guest_per_night', 'per_pet_per_stay', 'per_pet_per_night'];

    public const LONG_OTHER_FEE_MODES = ['per_stay', 'per_month', 'per_guest_per_stay', 'per_guest_per_month', 'per_pet_per_stay', 'per_pet_per_month', 'per_night'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'property_id',
        'acceptance_mode',
        'cleaning_fee',
        'cleaning_fee_mode',
        'pet_fee',
        'pet_fee_mode',
        'extra_guest_fee',
        'extra_guest_threshold',
        'other_fees',
        'application_fee',
        'security_deposit',
        'moving_costs',
        'long_cleaning_fee',
        'long_cleaning_fee_mode',
        'long_pet_fee',
        'long_pet_fee_mode',
        'long_extra_guest_fee',
        'long_extra_guest_fee_mode',
        'long_extra_guest_threshold',
        'long_other_fees',
        'payment_terms',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cleaning_fee' => 'integer',
            'pet_fee' => 'integer',
            'extra_guest_fee' => 'integer',
            'extra_guest_threshold' => 'integer',
            'application_fee' => 'integer',
            'security_deposit' => 'integer',
            'moving_costs' => 'integer',
            'long_cleaning_fee' => 'integer',
            'long_pet_fee' => 'integer',
            'long_extra_guest_fee' => 'integer',
            'long_extra_guest_threshold' => 'integer',
            'other_fees' => 'array',
            'long_other_fees' => 'array',
            'payment_terms' => 'array',
        ];
    }

    /**
     * The listing's saved settings, or unsaved defaults when nobody has set
     * any: no fees, the app-wide acceptance mode, and short stays paid in
     * one payment at booking.
     */
    public static function for(Property $property): self
    {
        $settings = static::where('property_id', $property->id)->first();

        if ($settings) {
            return $settings;
        }

        return new static([
            'property_id' => $property->id,
            'acceptance_mode' => Setting::get('acceptance_mode'),
            'cleaning_fee' => 0,
            'cleaning_fee_mode' => 'per_stay',
            'pet_fee' => 0,
            'pet_fee_mode' => 'per_stay',
            'extra_guest_fee' => 0,
            'extra_guest_threshold' => null,
            'other_fees' => [],
            'application_fee' => 0,
            'security_deposit' => 0,
            'moving_costs' => 0,
            'long_cleaning_fee' => 0,
            'long_cleaning_fee_mode' => 'per_stay',
            'long_pet_fee' => 0,
            'long_pet_fee_mode' => 'per_pet_per_month',
            'long_extra_guest_fee' => 0,
            'long_extra_guest_fee_mode' => 'per_guest_per_month',
            'long_extra_guest_threshold' => null,
            'long_other_fees' => [],
            'payment_terms' => self::SINGLE_PAYMENT,
        ]);
    }

    /**
     * Adds other fees copied from Hospitable to the ones already set: a fee
     * copied before is updated, a new one is added, and fees staff typed in
     * themselves are kept.
     */
    public static function mergeOtherFees(array $existing, array $copied): array
    {
        $merged = $existing;

        foreach ($copied as $fee) {
            $found = false;
            foreach ($merged as $index => $current) {
                if ($current['id'] === $fee['id']) {
                    $merged[$index] = $fee;
                    $found = true;
                }
            }
            if (! $found) {
                $merged[] = $fee;
            }
        }

        return $merged;
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }
}
