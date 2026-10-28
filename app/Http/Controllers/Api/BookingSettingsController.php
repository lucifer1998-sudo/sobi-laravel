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
            ...$this->otherFeeRules('other_fees', PropertyBookingSettings::OTHER_FEE_MODES),
            ...$this->otherFeeRules('long_other_fees', PropertyBookingSettings::LONG_OTHER_FEE_MODES),
        ], [], [
            'other_fees.*.name.en' => 'fee name',
            'other_fees.*.amount' => 'fee amount',
            'long_other_fees.*.name.en' => 'fee name',
            'long_other_fees.*.amount' => 'fee amount',
        ]);

        $settings = PropertyBookingSettings::for($property);
        $settings->fill($validated);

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
