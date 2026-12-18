<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Services\HospitablePricing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Fees and Payment terms sections of the listing editor. Owners and
 * staff only. Amounts are in cents.
 */
class BookingSettingsController extends Controller
{
    private const MAX_AMOUNT = 10000000; // $100,000 in cents.

    public function show(string $id): JsonResponse
    {
        $this->authorizeStaff();

        $property = Property::findOrFail($id);

        return response()->json($this->format(PropertyBookingSettings::for($property), $property));
    }

    /**
     * What Hospitable charges for this listing, for the Fees section's "Copy
     * fees from Hospitable" button. Nothing is saved here; the form fills in
     * and staff save it like any other change.
     */
    public function hospitableFees(string $id, HospitablePricing $pricing): JsonResponse
    {
        $this->authorizeStaff();

        $property = Property::findOrFail($id);
        $suggested = $pricing->suggestedFees($property);

        if ($suggested === null) {
            abort(502, 'Hospitable did not answer. Try again in a minute.');
        }

        return response()->json($suggested + ['capacity_max' => $property->capacity_max]);
    }

    /**
     * Each editor section sends only its own fields, so everything is optional
     * and only what arrives is saved.
     */
    public function update(Request $request, string $id): JsonResponse
    {
        $this->authorizeStaff();

        $property = Property::findOrFail($id);

        $validated = $request->validate([
            'acceptance_mode' => 'sometimes|in:auto,manual',
            'markup_percent' => 'sometimes|numeric|min:0|max:100',
            'payment_methods' => 'sometimes|array',
            'payment_methods.short.ach' => 'boolean',
            'payment_methods.long.ach' => 'boolean',
            'payment_methods.long.zelle' => 'boolean',
            'zelle_details' => 'sometimes|array',
            'zelle_details.recipient' => 'nullable|string|max:120',
            'zelle_details.handle' => 'nullable|string|max:120|required_if_accepted:payment_methods.long.zelle',
            'zelle_details.note' => 'nullable|string|max:500',
            'cleaning_fee' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'cleaning_fee_mode' => 'sometimes|in:per_stay,per_night',
            'pet_fee' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'pet_fee_mode' => 'sometimes|in:per_stay,per_night,per_pet_per_stay,per_pet_per_night',
            'extra_guest_fee' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'extra_guest_threshold' => 'sometimes|nullable|integer|min:1|max:50',
            'application_fee' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'security_deposit' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'moving_costs' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'long_cleaning_fee' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'long_cleaning_fee_mode' => 'sometimes|in:per_stay,per_month',
            'long_pet_fee' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'long_pet_fee_mode' => 'sometimes|in:per_pet_per_month,per_pet_per_stay',
            'long_extra_guest_fee' => 'sometimes|integer|min:0|max:'.self::MAX_AMOUNT,
            'long_extra_guest_fee_mode' => 'sometimes|in:per_guest_per_month,per_guest_per_stay',
            'long_extra_guest_threshold' => 'sometimes|nullable|integer|min:1|max:50',
            'payment_terms' => 'sometimes|array|min:1|max:3',
            'payment_terms.*.percent' => 'nullable|integer|min:1|max:100',
            'payment_terms.*.days_before_check_in' => 'nullable|integer|min:1|max:365',
            ...$this->cancellationRules('cancellation_policy'),
            ...$this->cancellationRules('long_cancellation_policy'),
            ...$this->otherFeeRules('other_fees', PropertyBookingSettings::OTHER_FEE_MODES),
            ...$this->otherFeeRules('long_other_fees', PropertyBookingSettings::LONG_OTHER_FEE_MODES),
        ], [
            'zelle_details.handle.required_if_accepted' => 'Add the Zelle email or phone number guests send the money to, or turn Zelle off.',
        ], [
            'markup_percent' => 'Sobi fee',
            'other_fees.*.name.en' => 'fee name',
            'other_fees.*.amount' => 'fee amount',
            'long_other_fees.*.name.en' => 'fee name',
            'long_other_fees.*.amount' => 'fee amount',
        ]);

        $settings = PropertyBookingSettings::for($property);
        $settings->fill($validated);

        if (array_key_exists('payment_methods', $validated)) {
            $settings->payment_methods = [
                'short' => ['ach' => (bool) ($validated['payment_methods']['short']['ach'] ?? false)],
                'long' => [
                    'ach' => (bool) ($validated['payment_methods']['long']['ach'] ?? false),
                    'zelle' => (bool) ($validated['payment_methods']['long']['zelle'] ?? false),
                ],
            ];
        }

        if (array_key_exists('zelle_details', $validated)) {
            $settings->zelle_details = [
                'recipient' => trim((string) ($validated['zelle_details']['recipient'] ?? '')),
                'handle' => trim((string) ($validated['zelle_details']['handle'] ?? '')),
                'note' => trim((string) ($validated['zelle_details']['note'] ?? '')),
            ];
        }

        foreach (['cancellation_policy', 'long_cancellation_policy'] as $field) {
            if (array_key_exists($field, $validated)) {
                $settings->{$field} = $this->normalizedCancellation($validated[$field], $field);
            }
        }

        foreach (['other_fees', 'long_other_fees'] as $field) {
            if (array_key_exists($field, $validated)) {
                $settings->{$field} = $this->normalizedOtherFees($validated[$field] ?? []);
            }
        }

        if (array_key_exists('payment_terms', $validated)) {
            $settings->payment_terms = $this->normalizedTerms($validated['payment_terms']);
        }

        if ($settings->extra_guest_fee > 0 && ! $settings->extra_guest_threshold) {
            throw ValidationException::withMessages([
                'extra_guest_threshold' => ['Say how many guests the price covers before the extra guest fee starts.'],
            ]);
        }

        if ($settings->long_extra_guest_fee > 0 && ! $settings->long_extra_guest_threshold) {
            throw ValidationException::withMessages([
                'long_extra_guest_threshold' => ['Say how many guests the rent covers before the extra guest fee starts.'],
            ]);
        }

        $settings->save();

        return response()->json($this->format($settings, $property));
    }

    private function cancellationRules(string $field): array
    {
        return [
            $field => 'sometimes|array',
            "{$field}.preset" => 'required_with:'.$field.'|in:custom,'.implode(',', array_keys(config('booking.cancellation_presets'))),
            "{$field}.rules" => 'nullable|array|max:5',
            "{$field}.rules.*.days_before" => 'required|integer|min:0|max:365',
            "{$field}.rules.*.refund_percent" => 'required|integer|min:1|max:100',
        ];
    }

    /**
     * A preset is saved by name, so its rules follow config. Custom rules are
     * sorted from the furthest before check-in, one per number of days, and
     * each must refund less than the one before it.
     */
    private function normalizedCancellation(array $policy, string $field): array
    {
        if ($policy['preset'] !== 'custom') {
            return ['preset' => $policy['preset']];
        }

        $rules = [];
        foreach ($policy['rules'] ?? [] as $rule) {
            $rules[(int) $rule['days_before']] = ['days_before' => (int) $rule['days_before'], 'refund_percent' => (int) $rule['refund_percent']];
        }
        krsort($rules);
        $rules = array_values($rules);

        for ($index = 1; $index < count($rules); $index++) {
            if ($rules[$index]['refund_percent'] >= $rules[$index - 1]['refund_percent']) {
                throw ValidationException::withMessages([
                    "{$field}.rules" => ['Each rule closer to check-in should refund less than the one before it.'],
                ]);
            }
        }

        return ['preset' => 'custom', 'rules' => $rules];
    }

    private function otherFeeRules(string $field, array $modes): array
    {
        return [
            $field => 'sometimes|nullable|array',
            "{$field}.*.id" => 'nullable|string|max:60',
            "{$field}.*.name.en" => 'required|string|max:60',
            "{$field}.*.name.es" => 'nullable|string|max:60',
            "{$field}.*.name.fr" => 'nullable|string|max:60',
            "{$field}.*.amount" => 'required|integer|min:0|max:'.self::MAX_AMOUNT,
            "{$field}.*.mode" => 'required|in:'.implode(',', $modes),
        ];
    }

    /**
     * Keeps only the fields Sobi uses and gives a new fee an id, so a
     * booking's lines and payments can tell two fees apart.
     */
    private function normalizedOtherFees(array $fees): array
    {
        $normalized = [];

        foreach (array_values($fees) as $fee) {
            $normalized[] = [
                'id' => $fee['id'] ?? Str::lower(Str::random(10)),
                'name' => [
                    'en' => trim($fee['name']['en']),
                    'es' => trim($fee['name']['es'] ?? ''),
                    'fr' => trim($fee['name']['fr'] ?? ''),
                ],
                'amount' => (int) $fee['amount'],
                'mode' => $fee['mode'],
            ];
        }

        return $normalized;
    }

    /**
     * Follows VRBO's payment terms: the first payment is due at booking, any
     * middle one has its own percentage, and the last is always whatever is
     * left, so the total can never miss 100%. Later payments must fall closer
     * to check-in than earlier ones.
     */
    private function normalizedTerms(array $terms): array
    {
        $terms = array_values($terms);
        $count = count($terms);

        if ($count === 1) {
            return PropertyBookingSettings::SINGLE_PAYMENT;
        }

        $normalized = [];
        $setPercent = 0;

        foreach ($terms as $index => $term) {
            $isFirst = $index === 0;
            $isLast = $index === $count - 1;

            if (! $isLast) {
                $percent = (int) ($term['percent'] ?? 0);

                if ($percent < 1) {
                    throw ValidationException::withMessages([
                        "payment_terms.{$index}.percent" => ['Choose a percentage for this payment.'],
                    ]);
                }

                $setPercent += $percent;
            }

            $days = $isFirst ? null : (int) ($term['days_before_check_in'] ?? 0);

            if (! $isFirst && $days < 1) {
                throw ValidationException::withMessages([
                    "payment_terms.{$index}.days_before_check_in" => ['Choose how many days before check-in this payment is taken.'],
                ]);
            }

            $normalized[] = ['percent' => $isLast ? null : $percent, 'days_before_check_in' => $days];
        }

        if ($setPercent >= 100) {
            throw ValidationException::withMessages([
                'payment_terms' => ['The earlier payments add up to 100% or more, which leaves nothing for the last one.'],
            ]);
        }

        $normalized[$count - 1]['percent'] = 100 - $setPercent;

        if ($count === 3 && $normalized[1]['days_before_check_in'] <= $normalized[2]['days_before_check_in']) {
            throw ValidationException::withMessages([
                'payment_terms.2.days_before_check_in' => ['The third payment has to be taken closer to check-in than the second.'],
            ]);
        }

        return $normalized;
    }

    private function format(PropertyBookingSettings $settings, Property $property): array
    {
        return [
            'property_id' => $property->id,
            'pets_allowed' => (bool) $property->houseRules?->pets_allowed,
            'capacity_max' => $property->capacity_max,
            'currency' => $property->currency ?: 'USD',
            'long_stay_nights' => config('booking.long_stay_nights'),
            'acceptance_mode' => $settings->acceptance_mode,
            'markup_percent' => $settings->markup_percent,
            'cleaning_fee' => $settings->cleaning_fee,
            'cleaning_fee_mode' => $settings->cleaning_fee_mode,
            'pet_fee' => $settings->pet_fee,
            'pet_fee_mode' => $settings->pet_fee_mode,
            'extra_guest_fee' => $settings->extra_guest_fee,
            'extra_guest_threshold' => $settings->extra_guest_threshold,
            'other_fees' => $settings->other_fees ?: [],
            'application_fee' => $settings->application_fee,
            'security_deposit' => $settings->security_deposit,
            'moving_costs' => $settings->moving_costs,
            'long_cleaning_fee' => $settings->long_cleaning_fee,
            'long_cleaning_fee_mode' => $settings->long_cleaning_fee_mode,
            'long_pet_fee' => $settings->long_pet_fee,
            'long_pet_fee_mode' => $settings->long_pet_fee_mode,
            'long_extra_guest_fee' => $settings->long_extra_guest_fee,
            'long_extra_guest_fee_mode' => $settings->long_extra_guest_fee_mode,
            'long_extra_guest_threshold' => $settings->long_extra_guest_threshold,
            'long_other_fees' => $settings->long_other_fees ?: [],
            'payment_terms' => $settings->payment_terms ?: PropertyBookingSettings::SINGLE_PAYMENT,
            'payment_methods' => [
                'short' => ['ach' => (bool) ($settings->payment_methods['short']['ach'] ?? false)],
                'long' => [
                    'ach' => (bool) ($settings->payment_methods['long']['ach'] ?? false),
                    'zelle' => (bool) ($settings->payment_methods['long']['zelle'] ?? false),
                ],
            ],
            'zelle_details' => [
                'recipient' => $settings->zelle_details['recipient'] ?? '',
                'handle' => $settings->zelle_details['handle'] ?? '',
                'note' => $settings->zelle_details['note'] ?? '',
            ],
            'zelle_min_nights' => PropertyBookingSettings::ZELLE_MIN_NIGHTS,
            'cancellation_policy' => $settings->cancellationPolicy('short'),
            'long_cancellation_policy' => $settings->cancellationPolicy('long'),
            'cancellation_presets' => config('booking.cancellation_presets'),
        ];
    }

    private function authorizeStaff(): void
    {
        $user = Auth::user();

        if (! $user || ! $user->hasAnyRole(['owner', 'staff'])) {
            abort(403, 'You do not have access to booking settings.');
        }
    }
}
