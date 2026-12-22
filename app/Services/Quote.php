<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\CalendarDay;
use App\Models\Payment;
use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Models\PropertyTax;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Prices a stay: Hospitable's nightly prices, Sobi's fees for the listing,
 * a Stripe promotion code, and when each part is charged. Amounts are cents.
 *
 * Each listing can also have "other fees" that staff name themselves, a line
 * each, never discounted.
 *
 *  - Up to 29 nights: cleaning, pet, extra guest and other fees, all in the first
 *    payment; the rent split by the listing's payment terms (paid in full at
 *    booking when there are none).
 *  - 30 nights or more: rent by calendar month. Nothing at booking: once
 *    staff approve the application, the move-in payment is the first month
 *    (and the next one too when check-in is on the 15th or later), moving
 *    costs, the application fee, the deposit and any per-stay fees; then each
 *    month's rent on the 1st, with any per-month fees.
 *
 * Taxes come from Hospitable (see taxRule() for the state rules) and are
 * worked out on each payment after its discount.
 *
 * Discounts never touch the refundable deposit. On long stays they come off
 * the rent only. A percentage comes off every payment; a fixed amount comes
 * off the first one. Stripe applies the code the same way when charging.
 */
class Quote
{
    /** In cents. */
    public const SMALLEST_PAYMENT = 50;

    public function __construct(
        private Availability $availability,
        private StripePromotions $promotions,
    ) {}

    /**
     * @param  array{adults: int, children: int, infants: int, pets: int}  $guests
     */
    public function for(Property $property, Carbon $checkIn, Carbon $checkOut, array $guests, ?string $discountCode = null, ?User $user = null): array
    {
        $checkIn = $checkIn->copy()->startOfDay();
        $checkOut = $checkOut->copy()->startOfDay();
        $settings = PropertyBookingSettings::for($property);
        $currency = $property->currency ?: 'USD';
        $seatedGuests = $guests['adults'] + $guests['children'];
        $petsAllowed = (bool) $property->houseRules?->pets_allowed;

        $verdict = $this->availability->check($property, $checkIn, $checkOut);

        if ($verdict['available'] && $property->capacity_max && $seatedGuests > $property->capacity_max) {
            $verdict = ['available' => false, 'reason' => 'too_many_guests', 'min_stay' => null, 'capacity' => $property->capacity_max];
        }
        if ($verdict['available'] && $guests['pets'] > 0 && ! $petsAllowed) {
            $verdict = ['available' => false, 'reason' => 'pets_not_allowed', 'min_stay' => null];
        }

        // Hospitable's prices, then raised by the listing's markup: from here on
        // every night, month's rent, tax and discount works on what guests pay.
        $basePrices = $this->nightlyPrices($property, $checkIn, $checkOut);
        $prices = $basePrices === null ? null : array_map(fn (int $price) => $settings->guestPrice($price), $basePrices);
        if ($verdict['available'] && $prices === null) {
            $verdict = ['available' => false, 'reason' => 'no_calendar', 'min_stay' => null];
        }

        if (! $verdict['available']) {
            return ['available' => false, 'verdict' => $verdict, 'currency' => $currency];
        }

        $nights = count($prices);
        $stayType = $this->stayType($nights);
        $accommodation = array_sum($prices);

        $lines = [[
            'key' => 'accommodation',
            'amount' => $accommodation,
            'nights' => $nights,
            'average' => (int) round($accommodation / $nights),
            'discountable' => true,
        ]];

        $taxRule = $this->taxRule($property, $nights);

        $rentMonths = null;
        if ($stayType === 'short') {
            $this->addShortStayFees($lines, $settings, $nights, $seatedGuests, $petsAllowed ? $guests['pets'] : 0);
            $payments = $this->installments($lines, $settings, $checkIn);
        } else {
            [$payments, $rentMonths] = $this->monthlyRent($lines, $settings, $prices, $checkIn, $seatedGuests, $petsAllowed ? $guests['pets'] : 0, $taxRule['taxed_nights']);
        }

        $discount = null;
        $discountError = null;
        $discountMinimum = null;
        $fullPayments = $payments;
        if ($discountCode !== null && trim($discountCode) !== '') {
            [$discount, $discountError, $discountMinimum] = $this->applyDiscount(trim($discountCode), $payments, $lines, $property, $currency, $user);
        }

        $taxes = $this->addTaxes($payments, $taxRule, $property);

        if ($discount && $this->hasPaymentTooSmall($payments)) {
            $discount = null;
            $discountError = 'amount_too_small';
            $payments = $fullPayments;
            $taxes = $this->addTaxes($payments, $taxRule, $property);
        }
        $taxTotal = 0;
        foreach ($taxes as $tax) {
            $taxTotal += $tax['amount'];
        }

        $subtotal = 0;
        foreach ($lines as $line) {
            $subtotal += $line['amount'];
        }
        $discountTotal = $discount['amount'] ?? 0;

        return [
            'available' => true,
            'verdict' => $verdict,
            'currency' => $currency,
            'check_in' => $checkIn->toDateString(),
            'check_out' => $checkOut->toDateString(),
            'nights' => $nights,
            'stay_type' => $stayType,
            'lines' => array_map(fn ($line) => array_diff_key($line, ['discountable' => true]), $lines),
            'subtotal' => $subtotal,
            'discount' => $discount,
            'discount_error' => $discountError,
            // The least a stay has to cost for the code, when that is the problem.
            'discount_minimum' => $discountMinimum,
            // The taxes as guests see them, one line per kind and place, with
            // what each adds up to over all the payments.
            'taxes' => $taxes,
            'tax_total' => $taxTotal,
            'total' => $subtotal - $discountTotal + $taxTotal,
            // Long stays: nothing at booking, the move-in payment once staff approve the application.
            'due_now' => $stayType === 'monthly' ? 0 : $payments[0]['amount'],
            'due_on_approval' => $stayType === 'monthly' ? $payments[0]['amount'] : null,
            'refundable_deposit' => $settings->security_deposit > 0 && $stayType !== 'short' ? $settings->security_deposit : 0,
            'payments' => array_map(fn ($payment) => array_diff_key($payment, ['discountable' => true]), $payments),
            // Long stays only: the rent month by month, for checkout to list.
            'rent_months' => $rentMonths,
            'acceptance' => $stayType === 'short' ? $settings->acceptance_mode : 'manual',
            // The booking keeps the policy it was made under, even if the listing's changes later.
            'cancellation_policy' => $settings->cancellationPolicy($stayType === 'short' ? 'short' : 'long'),
            'payment_options' => $settings->paymentOptions($nights),
            // For staff only; Quote::forGuest leaves these out.
            'markup_percent' => $settings->markup_percent,
            'markup_amount' => $accommodation - array_sum($basePrices),
            // The terms the guest agrees to at checkout, as staff have set them.
            'verification_hours' => (int) Setting::get('verification_hours'),
            'non_refundable_percent' => (int) Setting::get('non_refundable_percent'),
        ];
    }

    /**
     * A quote as guests may see it: without the listing's markup, which is
     * the client's own business.
     */
    public static function forGuest(?array $quote): ?array
    {
        if ($quote === null) {
            return null;
        }

        unset($quote['markup_percent'], $quote['markup_amount']);

        return $quote;
    }

    private function stayType(int $nights): string
    {
        return $nights < config('booking.long_stay_nights') ? 'short' : 'monthly';
    }

    /**
     * Each night's price keyed by date, or null when any night has none.
     *
     * @return array<string, int>|null
     */
    private function nightlyPrices(Property $property, Carbon $checkIn, Carbon $checkOut): ?array
    {
        $byDate = CalendarDay::where('property_id', $property->id)
            ->where('date', '>=', $checkIn->toDateString())
            ->where('date', '<', $checkOut->toDateString())
            ->get()
            ->keyBy(fn (CalendarDay $day) => $day->date->toDateString());

        $prices = [];
        for ($night = $checkIn->copy(); $night->lt($checkOut); $night->addDay()) {
            $day = $byDate->get($night->toDateString());
            if (! $day || $day->price === null) {
                return null;
            }
            $prices[$night->toDateString()] = (int) $day->price;
        }

        return $prices;
    }

    private function addShortStayFees(array &$lines, PropertyBookingSettings $settings, int $nights, int $seatedGuests, int $pets): void
    {
        $cleaning = $settings->cleaning_fee_mode === 'per_night' ? $settings->cleaning_fee * $nights : $settings->cleaning_fee;
        $this->addLine($lines, 'cleaning_fee', $cleaning, true);

        if ($pets > 0) {
            $pet = match ($settings->pet_fee_mode) {
                'per_night' => $settings->pet_fee * $nights,
                'per_pet_per_stay' => $settings->pet_fee * $pets,
                'per_pet_per_night' => $settings->pet_fee * $pets * $nights,
                default => $settings->pet_fee,
            };
            $this->addLine($lines, 'pet_fee', $pet, true);
        }

        if ($settings->extra_guest_fee > 0 && $settings->extra_guest_threshold) {
            $extraGuests = max(0, $seatedGuests - $settings->extra_guest_threshold);
            if ($extraGuests > 0) {
                $lines[] = [
                    'key' => 'extra_guest_fee',
                    'amount' => $settings->extra_guest_fee * $extraGuests * $nights,
                    'guests' => $extraGuests,
                    'nights' => $nights,
                    'discountable' => true,
                ];
            }
        }

        foreach ($settings->other_fees ?: [] as $fee) {
            $amount = match ($fee['mode']) {
                'per_night' => $fee['amount'] * $nights,
                'per_guest_per_stay' => $fee['amount'] * $seatedGuests,
                'per_guest_per_night' => $fee['amount'] * $seatedGuests * $nights,
                'per_pet_per_stay' => $fee['amount'] * $pets,
                'per_pet_per_night' => $fee['amount'] * $pets * $nights,
                default => $fee['amount'],
            };
            if ($amount > 0) {
                $lines[] = $this->otherFeeItem($fee, $amount);
            }
        }
    }

    /**
     * A line or payment item for one of the fees staff name themselves. It
     * carries the name in every language, so a booking keeps the name it was
     * made with even if the fee is renamed or removed later.
     */
    private function otherFeeItem(array $fee, int $amount): array
    {
        return [
            'key' => 'other_fee',
            'fee_id' => $fee['id'],
            'name' => $fee['name'],
            'amount' => $amount,
            'discountable' => false,
        ];
    }

    private function addLine(array &$lines, string $key, int $amount, bool $discountable): void
    {
        if ($amount > 0) {
            $lines[] = ['key' => $key, 'amount' => $amount, 'discountable' => $discountable];
        }
    }

    /**
     * One charge. A null due date means "at booking" for the first payment,
     * and "when staff approve" for a long stay's move-in payment.
     *
     * Kinds: first (short stays, at booking), installment (short stays,
     * later), move_in (long stays, once approved) and rent (long stays,
     * monthly). Bookings made before December 2026 may also have an
     * application payment: the application fee, charged at booking.
     */
    private function payment(?string $dueDate, array $items, string $kind): array
    {
        $amount = 0;
        $discountable = 0;
        $parts = [];

        foreach ($items as $item) {
            $amount += $item['amount'];
            if ($item['discountable']) {
                $discountable += $item['amount'];
            }
            $part = ['key' => $item['key'], 'amount' => $item['amount'], 'discountable' => $item['discountable']];
            if ($item['key'] === 'other_fee') {
                $part['fee_id'] = $item['fee_id'];
                $part['name'] = $item['name'];
            }
            if (isset($item['taxable'])) {
                $part['taxable'] = $item['taxable'];
            }
            $parts[] = $part;
        }

        return [
            'kind' => $kind,
            'due_date' => $dueDate,
            'amount' => $amount,
            'discountable' => $discountable,
            'discount' => 0,
            'items' => $parts,
        ];
    }

    /**
     * A short stay's rent split by the listing's payment terms (VRBO style);
     * the cleaning, pet, extra guest and other fees all come with the first payment. A payment whose date
     * has already passed is folded into the first, so nothing is ever due in
     * the past.
     */
    private function installments(array $lines, PropertyBookingSettings $settings, Carbon $checkIn): array
    {
        $terms = $settings->payment_terms ?: PropertyBookingSettings::SINGLE_PAYMENT;
        $rent = $lines[0]['amount'];

        $firstItems = [];
        $rentLeft = $rent;
        $later = [];

        foreach ($terms as $index => $term) {
            $isLast = $index === count($terms) - 1;
            // The last share takes whatever rounding left, so the parts add up exactly.
            $share = $isLast ? $rentLeft : (int) round($rent * $term['percent'] / 100);
            $rentLeft -= $share;

            $dueDate = $index === 0 ? null : $checkIn->copy()->subDays((int) $term['days_before_check_in']);

            if ($dueDate === null || $dueDate->lte(today())) {
                $firstItems[] = ['key' => 'rent', 'amount' => $share, 'discountable' => true];
            } else {
                $later[] = $this->payment($dueDate->toDateString(), [['key' => 'rent', 'amount' => $share, 'discountable' => true]], 'installment');
            }
        }

        $firstItems = $this->mergeRent($firstItems);
        foreach (array_slice($lines, 1) as $fee) {
            $firstItems[] = $fee;
        }

        return array_merge([$this->payment(null, $firstItems, 'first')], $later);
    }

    /**
     * A long stay rented by calendar month. Each month's rent is that month's
     * nightly prices added up, so a part month only covers the nights stayed.
     *
     * The move-in payment, once staff approve: the first month, plus the next
     * one when check-in is on the 15th or later, moving costs (shown inside
     * the first month's rent), the application fee, the deposit and any
     * per-stay fees. Every other month
     * is charged on its 1st. Per-month fees are charged in full for each
     * calendar month the stay touches, with that month's rent; a per-night
     * other fee goes with the month its nights fall in.
     *
     * Returns [payments, rent months for display]. Adds the long-stay fee
     * lines to $lines; none of them is discounted, only the rent is.
     */
    private function monthlyRent(array &$lines, PropertyBookingSettings $settings, array $prices, Carbon $checkIn, int $seatedGuests, int $pets, ?int $taxedNights): array
    {
        $months = [];
        $nightNumber = 0;
        foreach ($prices as $date => $price) {
            $month = substr($date, 0, 7);
            if (! isset($months[$month])) {
                $months[$month] = ['month' => $month, 'first_night' => $date, 'last_night' => $date, 'nights' => 0, 'rent' => 0, 'taxable_rent' => 0];
            }
            $months[$month]['last_night'] = $date;
            $months[$month]['nights']++;
            $months[$month]['rent'] += $price;
            // Where only the first nights are taxed, the rent of the rest isn't.
            $nightNumber++;
            if ($taxedNights === null || $nightNumber <= $taxedNights) {
                $months[$month]['taxable_rent'] += $price;
            }
        }
        $months = array_values($months);
        $monthCount = count($months);

        // Each long-stay fee is either charged once or with every month.
        $cleaningOnce = $settings->long_cleaning_fee_mode === 'per_month' ? 0 : $settings->long_cleaning_fee;
        $cleaningMonthly = $settings->long_cleaning_fee_mode === 'per_month' ? $settings->long_cleaning_fee : 0;

        $petOnce = 0;
        $petMonthly = 0;
        if ($pets > 0) {
            if ($settings->long_pet_fee_mode === 'per_pet_per_stay') {
                $petOnce = $settings->long_pet_fee * $pets;
            } else {
                $petMonthly = $settings->long_pet_fee * $pets;
            }
        }

        $extraGuests = 0;
        if ($settings->long_extra_guest_fee > 0 && $settings->long_extra_guest_threshold) {
            $extraGuests = max(0, $seatedGuests - $settings->long_extra_guest_threshold);
        }
        $extraGuestOnce = 0;
        $extraGuestMonthly = 0;
        if ($extraGuests > 0) {
            if ($settings->long_extra_guest_fee_mode === 'per_guest_per_stay') {
                $extraGuestOnce = $settings->long_extra_guest_fee * $extraGuests;
            } else {
                $extraGuestMonthly = $settings->long_extra_guest_fee * $extraGuests;
            }
        }

        $this->addLine($lines, 'cleaning_fee', $cleaningOnce + $cleaningMonthly * $monthCount, false);
        if ($petOnce + $petMonthly > 0) {
            $lines[] = ['key' => 'pet_fee', 'amount' => $petOnce + $petMonthly * $monthCount, 'pets' => $pets, 'months' => $petMonthly > 0 ? $monthCount : null, 'discountable' => false];
        }
        if ($extraGuestOnce + $extraGuestMonthly > 0) {
            $lines[] = ['key' => 'extra_guest_fee', 'amount' => $extraGuestOnce + $extraGuestMonthly * $monthCount, 'guests' => $extraGuests, 'months' => $extraGuestMonthly > 0 ? $monthCount : null, 'discountable' => false];
        }
        $this->addLine($lines, 'application_fee', $settings->application_fee, false);
        $this->addLine($lines, 'moving_costs', $settings->moving_costs, false);
        $this->addLine($lines, 'security_deposit', $settings->security_deposit, false);

        // Other fees: what each charges at booking, and in each month.
        $otherFees = [];
        foreach ($settings->long_other_fees ?: [] as $fee) {
            $once = match ($fee['mode']) {
                'per_stay' => $fee['amount'],
                'per_guest_per_stay' => $fee['amount'] * $seatedGuests,
                'per_pet_per_stay' => $fee['amount'] * $pets,
                default => 0,
            };
            $byMonth = [];
            foreach ($months as $month) {
                $byMonth[] = match ($fee['mode']) {
                    'per_month' => $fee['amount'],
                    'per_guest_per_month' => $fee['amount'] * $seatedGuests,
                    'per_pet_per_month' => $fee['amount'] * $pets,
                    'per_night' => $fee['amount'] * $month['nights'],
                    default => 0,
                };
            }
            $total = $once + array_sum($byMonth);
            if ($total > 0) {
                $lines[] = $this->otherFeeItem($fee, $total);
                $otherFees[] = ['fee' => $fee, 'once' => $once, 'by_month' => $byMonth];
            }
        }

        $monthsAtBooking = $checkIn->day >= 15 && $monthCount > 1 ? 2 : 1;

        $firstItems = [];
        $later = [];
        foreach ($months as $index => $month) {
            $items = [['key' => 'rent', 'amount' => $month['rent'], 'taxable' => $month['taxable_rent'], 'discountable' => true]];
            $this->addItem($items, 'cleaning_fee', $cleaningMonthly);
            $this->addItem($items, 'pet_fee', $petMonthly);
            $this->addItem($items, 'extra_guest_fee', $extraGuestMonthly);
            foreach ($otherFees as $other) {
                if ($other['by_month'][$index] > 0) {
                    $items[] = $this->otherFeeItem($other['fee'], $other['by_month'][$index]);
                }
            }

            if ($index < $monthsAtBooking) {
                $firstItems = array_merge($firstItems, $items);
            } else {
                $later[] = $this->payment($month['month'].'-01', $items, 'rent');
            }
        }

        $firstItems = $this->combineByKey($firstItems);
        $this->addItem($firstItems, 'moving_costs', $settings->moving_costs);
        $this->addItem($firstItems, 'cleaning_fee', $cleaningOnce);
        $this->addItem($firstItems, 'pet_fee', $petOnce);
        $this->addItem($firstItems, 'extra_guest_fee', $extraGuestOnce);
        $this->addItem($firstItems, 'security_deposit', $settings->security_deposit);
        foreach ($otherFees as $other) {
            if ($other['once'] > 0) {
                $firstItems[] = $this->otherFeeItem($other['fee'], $other['once']);
            }
        }
        $firstItems = $this->combineByKey($firstItems);

        // Moving costs are shown inside the first month's rent, not as a line.
        $rentMonths = [];
        foreach ($months as $index => $month) {
            $rentMonths[] = [
                'month' => $month['month'],
                'first_night' => $month['first_night'],
                'last_night' => $month['last_night'],
                'nights' => $month['nights'],
                'amount' => $month['rent'] + ($index === 0 ? $settings->moving_costs : 0),
            ];
        }

        // Nothing is charged when the guest applies, so the application fee
        // is part of the move-in payment.
        $this->addItem($firstItems, 'application_fee', $settings->application_fee);

        return [array_merge([
            $this->payment(null, $firstItems, 'move_in'),
        ], $later), $rentMonths];
    }

    /**
     * A fee item for a long-stay payment. Long-stay fees are never discounted.
     */
    private function addItem(array &$items, string $key, int $amount): void
    {
        if ($amount > 0) {
            $items[] = ['key' => $key, 'amount' => $amount, 'discountable' => $key === 'rent'];
        }
    }

    /**
     * Adds up items with the same key (and the same other fee), keeping their
     * order, so a payment has one rent line rather than one per month.
     */
    private function combineByKey(array $items): array
    {
        $combined = [];
        foreach ($items as $item) {
            $key = $item['key'].($item['fee_id'] ?? '');
            if (isset($combined[$key])) {
                $combined[$key]['amount'] += $item['amount'];
                if (isset($item['taxable'])) {
                    $combined[$key]['taxable'] += $item['taxable'];
                }
            } else {
                $combined[$key] = $item;
            }
        }

        return array_values($combined);
    }

    private function mergeRent(array $items): array
    {
        $total = 0;
        foreach ($items as $item) {
            $total += $item['amount'];
        }

        return [['key' => 'rent', 'amount' => $total, 'discountable' => true]];
    }

    /**
     * Which of the listing's taxes apply to a stay this long, and to what.
     * Hospitable lists the rates; the state rules here follow what the client
     * files:
     *
     *  - Massachusetts: short-term rentals of more than 31 nights aren't
     *    taxed at all (Hospitable says 30, the state says 31).
     *  - Connecticut: stays of 90 nights or more aren't taxed; from 30 nights
     *    only the first 30 nights' rent is taxed, none of the fees.
     *  - Anywhere else: Hospitable's own night limit for each tax.
     *
     * @return array{taxes: \Illuminate\Support\Collection, taxed_nights: ?int, rent_only: bool}
     */
    private function taxRule(Property $property, int $nights): array
    {
        $taxes = $property->taxes()->orderBy('id')->get();
        $none = ['taxes' => collect(), 'taxed_nights' => null, 'rent_only' => false];

        if ($property->address_state === 'MA') {
            return $nights > 31 ? $none : ['taxes' => $taxes, 'taxed_nights' => null, 'rent_only' => false];
        }

        if ($property->address_state === 'CT') {
            if ($nights >= 90) {
                return $none;
            }
            if ($nights >= 30) {
                return ['taxes' => $taxes, 'taxed_nights' => 30, 'rent_only' => true];
            }

            return ['taxes' => $taxes, 'taxed_nights' => null, 'rent_only' => false];
        }

        $applying = $taxes->filter(fn (PropertyTax $tax) => $tax->max_nights === null || $nights <= $tax->max_nights)->values();

        return ['taxes' => $applying, 'taxed_nights' => null, 'rent_only' => false];
    }

    /**
     * The Hospitable tax subject a payment item falls under, or null when no
     * tax covers it: the application fee, moving costs, the deposit, and
     * other fees staff typed in themselves.
     */
    private function taxSubject(array $item): ?string
    {
        return match ($item['key']) {
            'accommodation', 'rent' => 'nightly-rate',
            'cleaning_fee' => 'cleaning-fees',
            'pet_fee' => 'pet-fees',
            'extra_guest_fee' => 'extra-person-fees',
            // Only the fees copied from Hospitable that it taxes as lodging.
            'other_fee' => match ($item['fee_id']) {
                'hospitable_short_term_cleaning_fee' => 'cleaning-fees',
                'hospitable_linens_fee' => 'linen-fees',
                'hospitable_management_fee' => 'management-fees',
                'hospitable_resort_fee' => 'resort-fees',
                default => null,
            },
            default => null,
        };
    }

    /**
     * Adds each tax to every payment, on what that payment charges after its
     * discount, and returns them for the breakdown the way Airbnb shows them:
     * "Accommodations Tax (Boston)", with a city's taxes added together.
     */
    private function addTaxes(array &$payments, array $rule, Property $property): array
    {
        $totals = [];

        foreach ($payments as $index => $payment) {
            // A discount comes off the discountable items in proportion, so
            // each one is taxed on what is left of it.
            $discountShare = $payment['discountable'] > 0 ? $payment['discount'] / $payment['discountable'] : 0;

            $bases = [];
            foreach ($payment['items'] as $item) {
                $subject = $this->taxSubject($item);
                if ($subject === null || ($rule['rent_only'] && $item['key'] !== 'rent')) {
                    continue;
                }
                $base = $item['taxable'] ?? $item['amount'];
                if ($item['discountable']) {
                    $base -= $base * $discountShare;
                }
                $bases[$subject] = ($bases[$subject] ?? 0) + $base;
            }

            foreach ($rule['taxes'] as $tax) {
                $base = 0;
                foreach ($tax->subjects as $subject) {
                    $base += $bases[$subject] ?? 0;
                }
                $amount = (int) round($base * $tax->rate);
                if ($amount <= 0) {
                    continue;
                }

                $percent = round($tax->rate * 100, 4);
                $payments[$index]['items'][] = [
                    'key' => 'tax',
                    'tax_id' => $tax->hospitable_id,
                    'name' => $tax->name,
                    'percent' => $percent,
                    'amount' => $amount,
                    'discountable' => false,
                ];
                $payments[$index]['amount'] += $amount;

                [$kind, $place] = $this->guestTaxLabel($tax, $rule['taxes'], $property);
                $lineKey = "{$kind}:{$place}";
                if (! isset($totals[$lineKey])) {
                    $totals[$lineKey] = ['id' => $lineKey, 'kind' => $kind, 'place' => $place, 'amount' => 0];
                }
                $totals[$lineKey]['amount'] += $amount;
            }
        }

        return array_values($totals);
    }

    /**
     * [kind, place] for the guest's line, from Hospitable's
     * "City lodging tax (MA/BOSTON)":
     *
     *  - state and city lodging taxes: accommodations, in that state or city
     *  - any other lodging tax (Boston's convention center area): lodging, in
     *    the listing's city
     *  - sales taxes: sales, in the state
     */
    private function guestTaxLabel(PropertyTax $tax, $taxes, Property $property): array
    {
        $kind = 'lodging';
        if ($tax->tax_type === 'sales') {
            $kind = 'sales';
        } elseif (in_array($tax->jurisdiction_type, ['State', 'City'], true)) {
            $kind = 'accommodations';
        }

        if ($kind === 'lodging') {
            // The place named is an area, not somewhere guests know; use the city instead.
            $cityTax = $taxes->firstWhere('jurisdiction_type', 'City');

            return [$kind, $cityTax ? $this->taxPlace($cityTax) : $property->address_city];
        }

        return [$kind, $this->taxPlace($tax)];
    }

    /**
     * "Boston" from "City lodging tax (MA/BOSTON)".
     */
    private function taxPlace(PropertyTax $tax): string
    {
        if (preg_match('#/([^/)]+)\)\s*$#', $tax->jurisdictional_name, $match)) {
            return ucwords(strtolower(trim($match[1])));
        }

        return $tax->name;
    }

    /**
     * Checks the code against Stripe and takes it off the payments. Returns
     * [discount, null] or [null, reason code].
     */
    private function applyDiscount(string $code, array &$payments, array $lines, Property $property, string $currency, ?User $user): array
    {
        try {
            $promotion = $this->promotions->find($code);
        } catch (\RuntimeException $e) {
            return [null, 'check_failed', null];
        }

        if (! $promotion) {
            return [null, 'not_found', null];
        }

        $coupon = $promotion['coupon'];

        // Sobi charges a code with a minimum amount as a coupon of its own,
        // because Stripe refuses those codes on an invoice built line by line.
        $minimum = $promotion['restrictions']['minimum_amount'] ?? null;
        $ownCoupon = (bool) $minimum;

        if (($promotion['expires_at'] && $promotion['expires_at'] < now()->timestamp)
            || (! empty($coupon['redeem_by']) && $coupon['redeem_by'] < now()->timestamp)) {
            return [null, 'expired', null];
        }

        if ($this->isUsedUp($promotion)) {
            // Stripe counts a use as soon as there is an invoice, even when the
            // card is then declined. That guest can still use their code.
            if (! $this->lastTryWasUnpaid($promotion['id'], $user)) {
                return [null, 'used_up', null];
            }
            $ownCoupon = true;
        } elseif (($promotion['active'] ?? true) === false || ($coupon['valid'] ?? true) === false) {
            return [null, 'inactive', null];
        }

        // Coupons can be limited to listings with "property_ids" in their
        // Stripe metadata, comma separated. Stripe itself knows nothing of listings.
        $allowedProperties = trim((string) ($coupon['metadata']['property_ids'] ?? ''));
        if ($allowedProperties !== '' && ! in_array($property->id, array_map('trim', explode(',', $allowedProperties)), true)) {
            return [null, 'not_for_listing', null];
        }

        // These two depend on who is booking. A visitor who hasn't signed in
        // yet hears about them at checkout.
        if ($user && ! empty($promotion['customer']) && $promotion['customer'] !== $user->stripe_customer_id) {
            return [null, 'not_for_you', null];
        }
        if ($user && ! empty($promotion['restrictions']['first_time_transaction']) && $this->hasPaidBefore($user)) {
            return [null, 'first_booking_only', null];
        }

        $discountableTotal = 0;
        foreach ($lines as $line) {
            if ($line['discountable']) {
                $discountableTotal += $line['amount'];
            }
        }

        $minimumCurrency = strtoupper((string) ($promotion['restrictions']['minimum_amount_currency'] ?? $currency));
        if ($minimum && $minimumCurrency === strtoupper($currency) && $discountableTotal < $minimum) {
            return [null, 'minimum_amount', $minimum];
        }

        $discountTotal = 0;

        if (! empty($coupon['percent_off'])) {
            foreach ($payments as $index => $payment) {
                $cut = (int) round($payment['discountable'] * $coupon['percent_off'] / 100);
                $payments[$index]['discount'] = $cut;
                $payments[$index]['amount'] -= $cut;
                $discountTotal += $cut;
            }
        } elseif (! empty($coupon['amount_off'])) {
            if (strtoupper((string) ($coupon['currency'] ?? '')) !== strtoupper($currency)) {
                return [null, 'wrong_currency', null];
            }
            // A fixed amount comes off the first payment that has rent in it:
            // on a long stay that is the move-in payment, not the application fee.
            $target = 0;
            foreach ($payments as $index => $payment) {
                if ($payment['discountable'] > 0) {
                    $target = $index;
                    break;
                }
            }
            $cut = min((int) $coupon['amount_off'], $payments[$target]['discountable']);
            $payments[$target]['discount'] = $cut;
            $payments[$target]['amount'] -= $cut;
            $discountTotal = $cut;
        } else {
            return [null, 'not_found', null];
        }

        return [[
            'code' => $promotion['code'],
            'promotion_code_id' => $promotion['id'],
            'coupon_id' => $coupon['id'] ?? null,
            'percent_off' => $coupon['percent_off'] ?? null,
            'amount_off' => $coupon['amount_off'] ?? null,
            'amount' => $discountTotal,
            'own_coupon' => $ownCoupon,
        ], null, null];
    }

    private function isUsedUp(array $promotion): bool
    {
        // Stripe never sees the uses of a code with a minimum amount, so
        // Sobi's own bookings are counted for those.
        $uses = 0;
        if (! empty($promotion['restrictions']['minimum_amount'])) {
            $uses = Booking::where('stripe_promotion_code_id', $promotion['id'])
                ->whereHas('payments', fn ($payments) => $payments->whereIn('status', [Payment::STATUS_PAID, Payment::STATUS_PROCESSING]))
                ->count();
        }

        $limits = [
            [$promotion['max_redemptions'], $promotion['times_redeemed']],
            [$promotion['coupon']['max_redemptions'] ?? null, $promotion['coupon']['times_redeemed'] ?? 0],
        ];
        foreach ($limits as [$limit, $redeemed]) {
            if ($limit && $redeemed + $uses >= $limit) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this guest's latest booking with the code got as far as an
     * invoice and was never paid. Only the latest counts, so one declined
     * card can't be turned into several discounted stays.
     */
    private function lastTryWasUnpaid(string $promotionId, ?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $first = Booking::where('user_id', $user->id)
            ->where('stripe_promotion_code_id', $promotionId)
            ->latest('id')
            ->first()
            ?->payments()->where('sequence', 1)->first();

        return $first !== null
            && $first->stripe_invoice_id !== null
            && in_array($first->status, [Payment::STATUS_PENDING, Payment::STATUS_FAILED, Payment::STATUS_CANCELLED], true);
    }

    private function hasPaidBefore(User $user): bool
    {
        return Payment::whereIn('status', [Payment::STATUS_PAID, Payment::STATUS_PROCESSING])
            ->whereHas('booking', fn ($bookings) => $bookings->where('user_id', $user->id))
            ->exists();
    }

    /**
     * Stripe doesn't charge less than 50 cents. It would mark the invoice
     * paid, take nothing and add the amount to the guest's next one.
     */
    private function hasPaymentTooSmall(array $payments): bool
    {
        foreach ($payments as $payment) {
            if ($payment['amount'] > 0 && $payment['amount'] < self::SMALLEST_PAYMENT) {
                return true;
            }
        }

        return false;
    }
}
