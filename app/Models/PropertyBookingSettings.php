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
        'markup_percent',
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
        'payment_methods',
        'zelle_details',
        'cancellation_policy',
        'long_cancellation_policy',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'markup_percent' => 'float',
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
            'payment_methods' => 'array',
            'zelle_details' => 'array',
            'cancellation_policy' => 'array',
            'long_cancellation_policy' => 'array',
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
            'markup_percent' => 0,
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

    // Zelle is only offered on stays at least this long.
    public const ZELLE_MIN_NIGHTS = 60;

    /**
     * Where guests send Zelle payments for this listing, or null when the
     * Zelle email or phone hasn't been filled in, which means no Zelle.
     *
     * @return array{recipient: string, handle: string, note: string}|null
     */
    public function zelleAccount(): ?array
    {
        $details = $this->zelle_details ?? [];
        if (trim((string) ($details['handle'] ?? '')) === '') {
            return null;
        }

        return [
            'recipient' => (string) ($details['recipient'] ?? ''),
            'handle' => (string) $details['handle'],
            'note' => (string) ($details['note'] ?? ''),
        ];
    }

    /**
     * How a stay of this many nights can be paid. Cards (and with them Apple
     * Pay and Google Pay) always; ACH where the listing allows, and Zelle
     * where it allows it and has its Zelle details filled in.
     *
     * @return array{card: bool, ach: bool, zelle: bool}
     */
    public function paymentOptions(int $nights): array
    {
        $isLong = $nights >= config('booking.long_stay_nights');
        $allowed = $this->payment_methods[$isLong ? 'long' : 'short'] ?? [];

        return [
            'card' => true,
            'ach' => (bool) ($allowed['ach'] ?? false),
            'zelle' => $isLong && $nights >= self::ZELLE_MIN_NIGHTS && (bool) ($allowed['zelle'] ?? false) && $this->zelleAccount() !== null,
        ];
    }

    /**
     * A night's price as guests see and pay it: Hospitable's price plus the
     * listing's markup. Staff screens show Hospitable's price.
     */
    public function guestPrice(int $cents): int
    {
        return (int) round($cents * (1 + $this->markup_percent / 100));
    }

    /**
     * The cancellation policy for a short or long stay, with a preset's rules
     * written out, so whoever reads it (the listing page, a booking's copy)
     * doesn't need the presets.
     *
     * @return array{preset: string, rules: array<int, array{days_before: int, refund_percent: int}>}
     */
    public function cancellationPolicy(string $stayLength): array
    {
        $saved = $stayLength === 'long' ? $this->long_cancellation_policy : $this->cancellation_policy;
        $preset = $saved['preset'] ?? config("booking.default_cancellation.{$stayLength}");

        if ($preset === 'custom') {
            return ['preset' => 'custom', 'rules' => $saved['rules'] ?? []];
        }

        return ['preset' => $preset, 'rules' => config("booking.cancellation_presets.{$preset}", [])];
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class, 'property_id');
    }
}
