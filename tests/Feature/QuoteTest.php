<?php

namespace Tests\Feature;

use App\Models\CalendarDay;
use App\Models\Property;
use App\Models\PropertyBookingSettings;
use App\Models\PropertyHouseRule;
use App\Models\PropertyTax;
use App\Services\Quote;
use App\Services\StripePromotions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class QuoteTest extends TestCase
{
    use RefreshDatabase;

    private Property $property;

    /** @var array<string, array> Promotion codes the fake Stripe knows about. */
    private array $promotions = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-10-01 09:00'));
        $this->property = Property::factory()->create(['capacity_max' => 6]);
        PropertyHouseRule::create(['property_id' => $this->property->id, 'pets_allowed' => true]);

        // A year of $100 nights.
        $date = Carbon::parse('2026-10-01');
        for ($i = 0; $i < 400; $i++) {
            CalendarDay::create([
                'property_id' => $this->property->id,
                'date' => $date->toDateString(),
                'available' => true,
                'price' => 10000,
                'currency' => 'USD',
                'min_stay' => 1,
                'synced_at' => now(),
            ]);
            $date->addDay();
        }

        $test = $this;
        $this->app->instance(StripePromotions::class, new class($test) extends StripePromotions
        {
            public function __construct(private QuoteTest $test) {}

            public function find(string $code): ?array
            {
                if ($code === 'STRIPE_DOWN') {
                    throw new \RuntimeException('Stripe could not be reached.');
                }

                return $this->test->promotion($code);
            }
        });
    }

    public function promotion(string $code): ?array
    {
        return $this->promotions[strtoupper($code)] ?? null;
    }

    private function addPromotion(string $code, array $coupon, array $extra = []): void
    {
        $this->promotions[$code] = array_merge([
            'id' => 'promo_'.$code,
            'code' => $code,
            'coupon' => array_merge(['id' => 'coupon_'.$code, 'valid' => true], $coupon),
            'expires_at' => null,
            'max_redemptions' => null,
            'times_redeemed' => 0,
            'restrictions' => [],
        ], $extra);
    }

    private function settings(array $values): void
    {
        PropertyBookingSettings::create(array_merge(['property_id' => $this->property->id], $values));
    }

    private function quote(string $checkIn, string $checkOut, array $guests = [], ?string $code = null): array
    {
        return app(Quote::class)->for(
            $this->property->fresh(),
            Carbon::parse($checkIn),
            Carbon::parse($checkOut),
            array_merge(['adults' => 2, 'children' => 0, 'infants' => 0, 'pets' => 0], $guests),
            $code,
        );
    }

    private function amounts(array $quote): array
    {
        $amounts = [];
        foreach ($quote['lines'] as $line) {
            $amounts[$line['key']] = $line['amount'];
        }

        return $amounts;
    }

    public function test_a_short_stay_adds_cleaning_pet_and_extra_guest_fees_and_is_paid_at_booking(): void
    {
        $this->settings([
            'cleaning_fee' => 9500, 'cleaning_fee_mode' => 'per_stay',
            'pet_fee' => 1500, 'pet_fee_mode' => 'per_night',
            'extra_guest_fee' => 2000, 'extra_guest_threshold' => 4,
        ]);

        $quote = $this->quote('2026-10-10', '2026-10-13', ['adults' => 5, 'children' => 1, 'pets' => 1]);

        $this->assertSame('short', $quote['stay_type']);
        $this->assertSame([
            'accommodation' => 30000,
            'cleaning_fee' => 9500,
            'pet_fee' => 4500,         // $15 x 3 nights
            'extra_guest_fee' => 12000, // 2 guests over 4 x $20 x 3 nights
        ], $this->amounts($quote));
        $this->assertSame(56000, $quote['total']);
        $this->assertCount(1, $quote['payments']);
        $this->assertNull($quote['payments'][0]['due_date']);
        $this->assertSame(56000, $quote['due_now']);
    }

    public function test_a_quote_carries_the_cancellation_policy_for_its_stay_length(): void
    {
        $this->settings(['cancellation_policy' => ['preset' => 'strict']]);

        $this->assertSame('strict', $this->quote('2026-12-10', '2026-12-13')['cancellation_policy']['preset']);
        $this->assertSame('firm', $this->quote('2027-03-01', '2027-04-15')['cancellation_policy']['preset']);
    }

    public function test_a_pet_fee_can_be_charged_for_each_pet(): void
    {
        $this->settings(['pet_fee' => 10000, 'pet_fee_mode' => 'per_pet_per_stay']);
        $this->assertSame(20000, $this->amounts($this->quote('2026-10-10', '2026-10-13', ['pets' => 2]))['pet_fee']);

        PropertyBookingSettings::where('property_id', $this->property->id)->update(['pet_fee' => 1000, 'pet_fee_mode' => 'per_pet_per_night']);
        $this->assertSame(6000, $this->amounts($this->quote('2026-10-10', '2026-10-13', ['pets' => 2]))['pet_fee']); // $10 x 2 pets x 3 nights
    }

    public function test_a_short_stay_starting_soon_is_paid_in_full(): void
    {
        $this->settings(['payment_terms' => [
            ['percent' => 30, 'days_before_check_in' => null],
            ['percent' => 30, 'days_before_check_in' => 60],
            ['percent' => 40, 'days_before_check_in' => 30],
        ]]);

        // Check-in in 9 days: both later payments were due already.
        $soon = $this->quote('2026-10-10', '2026-10-20');
        $this->assertCount(1, $soon['payments']);

        // Far enough ahead, the terms split it.
        $later = $this->quote('2027-01-10', '2027-01-20');
        $this->assertCount(3, $later['payments']);
    }

    public function test_infants_never_count_as_extra_guests(): void
    {
        $this->settings(['extra_guest_fee' => 2000, 'extra_guest_threshold' => 2]);

        $quote = $this->quote('2026-10-10', '2026-10-12', ['adults' => 2, 'infants' => 2]);

        $this->assertArrayNotHasKey('extra_guest_fee', $this->amounts($quote));
    }

    public function test_too_many_guests_or_pets_where_none_are_allowed_are_refused(): void
    {
        $this->assertSame('too_many_guests', $this->quote('2026-10-10', '2026-10-12', ['adults' => 7])['verdict']['reason']);

        PropertyHouseRule::where('property_id', $this->property->id)->update(['pets_allowed' => false]);
        $this->assertSame('pets_not_allowed', $this->quote('2026-10-10', '2026-10-12', ['pets' => 1])['verdict']['reason']);
    }

    public function test_short_stays_split_the_rent_by_the_payment_terms_with_fees_in_the_first_payment(): void
    {
        $this->settings([
            'cleaning_fee' => 9500,
            'payment_terms' => [
                ['percent' => 40, 'days_before_check_in' => null],
                ['percent' => 40, 'days_before_check_in' => 60],
                ['percent' => 20, 'days_before_check_in' => 30],
            ],
        ]);

        // 20 nights from 1 February 2027: $2,000 rent.
        $quote = $this->quote('2027-02-01', '2027-02-21');

        $this->assertSame('short', $quote['stay_type']);
        $this->assertNull($quote['rent_months']);
        $payments = $quote['payments'];
        $this->assertCount(3, $payments);
        $this->assertSame(80000 + 9500, $payments[0]['amount']);
        $this->assertSame(['date' => '2026-12-03', 'amount' => 80000], ['date' => $payments[1]['due_date'], 'amount' => $payments[1]['amount']]);
        $this->assertSame(['date' => '2027-01-02', 'amount' => 40000], ['date' => $payments[2]['due_date'], 'amount' => $payments[2]['amount']]);
        $this->assertSame($quote['total'], $payments[0]['amount'] + $payments[1]['amount'] + $payments[2]['amount']);
    }

    public function test_a_short_stay_payment_whose_date_has_passed_is_added_to_the_first(): void
    {
        $this->settings(['payment_terms' => [
            ['percent' => 40, 'days_before_check_in' => null],
            ['percent' => 40, 'days_before_check_in' => 60],
            ['percent' => 20, 'days_before_check_in' => 30],
        ]]);

        // Check-in in 40 days: the 60-day payment's date is already behind us.
        $quote = $this->quote('2026-11-10', '2026-11-20');

        $this->assertCount(2, $quote['payments']);
        $this->assertSame(80000, $quote['payments'][0]['amount']); // 80% of $1,000
        $this->assertSame('2026-10-11', $quote['payments'][1]['due_date']);
        $this->assertSame(20000, $quote['payments'][1]['amount']);
    }

    public function test_a_short_stay_without_terms_is_paid_in_full_at_booking(): void
    {
        $quote = $this->quote('2027-02-01', '2027-02-21');

        $this->assertCount(1, $quote['payments']);
        $this->assertSame(200000, $quote['payments'][0]['amount']);
    }

    public function test_a_long_stay_checking_in_on_the_15th_pays_that_month_and_the_next_at_booking(): void
    {
        $this->settings(['security_deposit' => 150000, 'moving_costs' => 9000, 'application_fee' => 5000]);

        // 15 Oct 2026 to 1 Feb 2027, rented by the month.
        $quote = $this->quote('2026-10-15', '2027-02-01');
        $payments = $quote['payments'];

        $this->assertSame('monthly', $quote['stay_type']);
        $this->assertSame('manual', $quote['acceptance']);
        // Nothing at booking.
        $this->assertSame(0, $quote['due_now']);
        // Once approved: Oct 15-31 (17 nights) + all of November (30), moving costs, deposit and the application fee.
        $this->assertSame(['move_in', null], [$payments[0]['kind'], $payments[0]['due_date']]);
        $this->assertSame(170000 + 300000 + 9000 + 150000 + 5000, $payments[0]['amount']);
        $this->assertSame($payments[0]['amount'], $quote['due_on_approval']);
        $this->assertSame(['2026-12-01', '2027-01-01'], [$payments[1]['due_date'], $payments[2]['due_date']]);
        $this->assertSame([310000, 310000], [$payments[1]['amount'], $payments[2]['amount']]);

        // Moving costs are inside the first month's rent, for the guest.
        $this->assertSame(['2026-10-15', '2026-10-31', 17, 179000], [
            $quote['rent_months'][0]['first_night'], $quote['rent_months'][0]['last_night'],
            $quote['rent_months'][0]['nights'], $quote['rent_months'][0]['amount'],
        ]);
        $this->assertSame(300000, $quote['rent_months'][1]['amount']);
        $this->assertSame($quote['total'], array_sum(array_column($payments, 'amount')));
    }

    public function test_a_long_stay_checking_in_before_the_15th_pays_only_that_month_at_booking(): void
    {
        // 10 Oct to 20 Dec: Oct 10-31 now, November on 1 Nov, Dec 1-19 on 1 Dec.
        $quote = $this->quote('2026-10-10', '2026-12-20');

        $this->assertSame(220000, $quote['payments'][0]['amount']);
        $this->assertSame(['2026-11-01', 300000], [$quote['payments'][1]['due_date'], $quote['payments'][1]['amount']]);
        $this->assertSame(['2026-12-01', 190000], [$quote['payments'][2]['due_date'], $quote['payments'][2]['amount']]);
    }

    public function test_a_long_stay_starting_on_the_first_pays_only_that_month_at_booking(): void
    {
        $quote = $this->quote('2026-11-01', '2027-02-01');

        $this->assertSame(300000, $quote['payments'][0]['amount']);
        $this->assertSame('2026-12-01', $quote['payments'][1]['due_date']);
    }

    public function test_a_long_stay_ending_in_its_second_month_is_all_paid_at_booking(): void
    {
        // 15 Mar to 20 Apr 2027: March 15-31 and April 1-19, both at booking.
        $quote = $this->quote('2027-03-15', '2027-04-20');

        $this->assertSame(['move_in'], array_column($quote['payments'], 'kind'));
        $this->assertSame(170000 + 190000, $quote['payments'][0]['amount']);
    }

    public function test_long_stay_fees_are_charged_once_or_with_every_month_they_touch(): void
    {
        $this->settings([
            'long_cleaning_fee' => 20000, 'long_cleaning_fee_mode' => 'per_stay',
            'long_pet_fee' => 5000, 'long_pet_fee_mode' => 'per_pet_per_month',
            'long_extra_guest_fee' => 3000, 'long_extra_guest_fee_mode' => 'per_guest_per_month', 'long_extra_guest_threshold' => 2,
        ]);

        // 15 Mar to 15 Jun 2027 touches 4 months. 2 pets, 1 guest over the 2 the rent covers.
        $quote = $this->quote('2027-03-15', '2027-06-15', ['adults' => 3, 'pets' => 2]);
        $payments = $quote['payments'];

        $this->assertSame(['cleaning_fee' => 20000, 'pet_fee' => 40000, 'extra_guest_fee' => 12000], array_intersect_key($this->amounts($quote), array_flip(['cleaning_fee', 'pet_fee', 'extra_guest_fee'])));
        // March + April rent, cleaning once, pets and extra guest for two months.
        $this->assertSame(470000 + 20000 + 20000 + 6000, $payments[0]['amount']);
        $this->assertSame(['2027-05-01', 310000 + 10000 + 3000], [$payments[1]['due_date'], $payments[1]['amount']]);
        // June 1-14 is a part month, but monthly fees are charged in full.
        $this->assertSame(['2027-06-01', 140000 + 10000 + 3000], [$payments[2]['due_date'], $payments[2]['amount']]);

        PropertyBookingSettings::where('property_id', $this->property->id)->update(['long_pet_fee_mode' => 'per_pet_per_stay', 'long_cleaning_fee_mode' => 'per_month']);
        $perStay = $this->quote('2027-03-15', '2027-06-15', ['adults' => 3, 'pets' => 2]);
        $this->assertSame(10000, $this->amounts($perStay)['pet_fee']); // $50 x 2 pets, once
        $this->assertSame(80000, $this->amounts($perStay)['cleaning_fee']); // $200 x 4 months
    }

    public function test_a_long_stay_never_charges_short_stay_fees(): void
    {
        $this->settings(['cleaning_fee' => 9500, 'pet_fee' => 1500, 'extra_guest_fee' => 2000, 'extra_guest_threshold' => 1]);

        $amounts = $this->amounts($this->quote('2026-11-01', '2026-12-15', ['adults' => 3, 'pets' => 1]));

        $this->assertArrayNotHasKey('cleaning_fee', $amounts);
        $this->assertArrayNotHasKey('pet_fee', $amounts);
        $this->assertArrayNotHasKey('extra_guest_fee', $amounts);
    }

    private function otherFee(string $id, string $name, int $amount, string $mode): array
    {
        return ['id' => $id, 'name' => ['en' => $name, 'es' => '', 'fr' => ''], 'amount' => $amount, 'mode' => $mode];
    }

    /** Other fee amounts by fee id, from a list of lines or payment items. */
    private function otherFeeAmounts(array $items): array
    {
        $amounts = [];
        foreach ($items as $item) {
            if ($item['key'] === 'other_fee') {
                $amounts[$item['fee_id']] = $item['amount'];
            }
        }

        return $amounts;
    }

    public function test_short_stay_other_fees_are_a_line_each_and_paid_in_the_first_payment(): void
    {
        $this->settings([
            'other_fees' => [
                $this->otherFee('linens', 'Linens', 3000, 'per_stay'),
                $this->otherFee('resort', 'Resort fee', 1000, 'per_night'),
                $this->otherFee('towels', 'Towels', 500, 'per_guest_per_stay'),
                $this->otherFee('wifi', 'Wifi', 100, 'per_guest_per_night'),
                $this->otherFee('pet_bed', 'Pet bed', 2000, 'per_pet_per_stay'),
                $this->otherFee('pet_walk', 'Pet walking', 300, 'per_pet_per_night'),
            ],
            'payment_terms' => [['percent' => 50, 'days_before_check_in' => null], ['percent' => 50, 'days_before_check_in' => 14]],
        ]);
        $this->addPromotion('SAVE10', ['percent_off' => 10]);

        // 3 nights, 2 adults and a child (infants never count), 2 pets.
        $quote = $this->quote('2026-12-10', '2026-12-13', ['adults' => 2, 'children' => 1, 'infants' => 1, 'pets' => 2], 'SAVE10');

        $fees = [
            'linens' => 3000,
            'resort' => 3000,    // $10 x 3 nights
            'towels' => 1500,    // $5 x 3 guests
            'wifi' => 900,       // $1 x 3 guests x 3 nights
            'pet_bed' => 4000,   // $20 x 2 pets
            'pet_walk' => 1800,  // $3 x 2 pets x 3 nights
        ];
        $this->assertSame($fees, $this->otherFeeAmounts($quote['lines']));
        $this->assertSame('Linens', $quote['lines'][1]['name']['en']);
        // All of them in the first payment, none in the second.
        $this->assertSame($fees, $this->otherFeeAmounts($quote['payments'][0]['items']));
        $this->assertSame([], $this->otherFeeAmounts($quote['payments'][1]['items']));
        // The discount only comes off the rent, $150 each payment.
        $this->assertSame(1500, $quote['payments'][0]['discount']);
        $this->assertSame(15000 - 1500 + array_sum($fees), $quote['payments'][0]['amount']);
    }

    public function test_pet_other_fees_are_never_charged_where_pets_are_not_allowed(): void
    {
        $this->settings(['other_fees' => [$this->otherFee('pet_bed', 'Pet bed', 2000, 'per_pet_per_stay')]]);
        $this->property->houseRules->update(['pets_allowed' => false]);

        $this->assertSame([], $this->otherFeeAmounts($this->quote('2026-12-10', '2026-12-13')['lines']));
    }

    public function test_long_stay_other_fees_are_charged_once_or_with_the_month_they_belong_to(): void
    {
        $this->settings([
            'other_fees' => [$this->otherFee('short_only', 'Short only', 9900, 'per_stay')],
            'long_other_fees' => [
                $this->otherFee('admin', 'Admin fee', 15000, 'per_stay'),
                $this->otherFee('parking', 'Parking', 5000, 'per_month'),
                $this->otherFee('utilities', 'Utilities', 200, 'per_night'),
                $this->otherFee('keys', 'Keys', 1000, 'per_guest_per_stay'),
                $this->otherFee('internet', 'Internet', 500, 'per_guest_per_month'),
                $this->otherFee('pet_clean', 'Pet cleaning', 4000, 'per_pet_per_stay'),
                $this->otherFee('pet_rent', 'Pet rent', 2500, 'per_pet_per_month'),
            ],
        ]);
        $this->addPromotion('SAVE10', ['percent_off' => 10]);

        // 15 Mar to 15 Jun 2027: 17 + 30 nights at booking, 31 in May, 14 in June. 2 guests, 1 pet.
        $quote = $this->quote('2027-03-15', '2027-06-15', ['pets' => 1], 'SAVE10');
        $payments = $quote['payments'];

        $this->assertSame([
            'admin' => 15000,
            'parking' => 20000,     // $50 x 4 months
            'utilities' => 18400,   // $2 x 92 nights
            'keys' => 2000,         // $10 x 2 guests
            'internet' => 4000,     // $5 x 2 guests x 4 months
            'pet_clean' => 4000,
            'pet_rent' => 10000,    // $25 x 4 months
        ], $this->otherFeeAmounts($quote['lines']));

        // At booking: March and April's share of the monthly ones, plus the once-only ones.
        $this->assertEquals([
            'admin' => 15000,
            'parking' => 10000,
            'utilities' => 9400,
            'keys' => 2000,
            'internet' => 2000,
            'pet_clean' => 4000,
            'pet_rent' => 5000,
        ], $this->otherFeeAmounts($payments[0]['items']));
        $this->assertSame(['parking' => 5000, 'utilities' => 6200, 'internet' => 1000, 'pet_rent' => 2500], $this->otherFeeAmounts($payments[1]['items']));
        $this->assertSame(['parking' => 5000, 'utilities' => 2800, 'internet' => 1000, 'pet_rent' => 2500], $this->otherFeeAmounts($payments[2]['items']));

        // Never discounted: 10% of May's rent only.
        $this->assertSame(31000, $payments[1]['discount']);
    }

    private function tax(string $id, string $name, float $rate, array $subjects, ?int $maxNights = null, string $jurisdictionalName = ''): void
    {
        PropertyTax::create([
            'property_id' => $this->property->id,
            'hospitable_id' => $id,
            'name' => $name,
            'jurisdictional_name' => $jurisdictionalName ?: $name,
            'tax_type' => str_contains($name, 'sales') ? 'sales' : 'lodging',
            'jurisdiction_type' => strtok($name, ' '),
            'rate' => $rate,
            'subjects' => $subjects,
            'max_nights' => $maxNights,
        ]);
    }

    /** Tax amounts by tax id, from a payment's items. */
    private function taxAmounts(array $items): array
    {
        $amounts = [];
        foreach ($items as $item) {
            if ($item['key'] === 'tax') {
                $amounts[$item['tax_id']] = $item['amount'];
            }
        }

        return $amounts;
    }

    private function inState(string $state): void
    {
        $this->property->update(['address_state' => $state]);
    }

    public function test_short_stay_taxes_come_after_the_discount_on_each_payment(): void
    {
        $this->inState('MA');
        $lodging = ['nightly-rate', 'cleaning-fees', 'linen-fees'];
        $this->tax('state', 'State lodging tax', 0.057, $lodging, 30, 'State lodging tax (MA/MASSACHUSETTS)');
        $this->tax('city', 'City lodging tax', 0.065, $lodging, 30, 'City lodging tax (MA/BOSTON)');
        $this->tax('sales', 'State sales tax', 0.0625, ['misc-fees'], null, 'State sales tax (MA/MASSACHUSETTS)');
        $this->settings([
            'cleaning_fee' => 9500,
            'other_fees' => [
                $this->otherFee('hospitable_linens_fee', 'Linens fee', 3000, 'per_stay'),
                $this->otherFee('towels', 'Towels', 500, 'per_stay'),
            ],
            'payment_terms' => [['percent' => 50, 'days_before_check_in' => null], ['percent' => 50, 'days_before_check_in' => 14]],
        ]);
        $this->addPromotion('SAVE10', ['percent_off' => 10]);

        $quote = $this->quote('2026-12-10', '2026-12-13', [], 'SAVE10');
        [$first, $second] = $quote['payments'];

        // First payment: rent $150 and cleaning $95 less 10%, plus the copied
        // linens fee: $250.50 taxed. The towels fee was typed in, so it isn't.
        $this->assertSame(['state' => 1428, 'city' => 1628], $this->taxAmounts($first['items']));
        $this->assertSame(15000 + 9500 + 3000 + 500 - 2450 + 1428 + 1628, $first['amount']);
        // Second payment: the other $150 of rent less 10%.
        $this->assertSame(['state' => 770, 'city' => 878], $this->taxAmounts($second['items']));

        $this->assertSame([
            ['id' => 'accommodations:Massachusetts', 'kind' => 'accommodations', 'place' => 'Massachusetts', 'amount' => 2198],
            ['id' => 'accommodations:Boston', 'kind' => 'accommodations', 'place' => 'Boston', 'amount' => 2506],
        ], $quote['taxes']);
        $this->assertSame(4704, $quote['tax_total']);
        $this->assertSame($quote['subtotal'] - $quote['discount']['amount'] + 4704, $quote['total']);
        $this->assertSame($first['amount'], $quote['due_now']);
    }

    public function test_a_citys_taxes_are_one_line_and_the_convention_area_tax_is_named_after_the_city(): void
    {
        $this->inState('MA');
        $this->tax('city_3', 'City lodging tax', 0.03, ['nightly-rate'], 30, 'City lodging tax (MA/BOSTON)');
        $this->tax('city_65', 'City lodging tax', 0.065, ['nightly-rate'], 30, 'City lodging tax (MA/BOSTON)');
        $this->tax('special', 'Special lodging tax', 0.0275, ['nightly-rate'], 30, 'Special lodging tax (MA/CONVENTION CENTER FINANCING FEE AREA)');
        $this->tax('state', 'State lodging tax', 0.057, ['nightly-rate'], 30, 'State lodging tax (MA/MASSACHUSETTS)');

        $quote = $this->quote('2026-12-10', '2026-12-13'); // $300

        $this->assertSame([
            ['id' => 'accommodations:Boston', 'kind' => 'accommodations', 'place' => 'Boston', 'amount' => 900 + 1950],
            ['id' => 'lodging:Boston', 'kind' => 'lodging', 'place' => 'Boston', 'amount' => 825],
            ['id' => 'accommodations:Massachusetts', 'kind' => 'accommodations', 'place' => 'Massachusetts', 'amount' => 1710],
        ], $quote['taxes']);
        // Stripe and the booking keep each tax on its own.
        $this->assertSame(['city_3' => 900, 'city_65' => 1950, 'special' => 825, 'state' => 1710], $this->taxAmounts($quote['payments'][0]['items']));
    }

    public function test_massachusetts_taxes_stays_up_to_31_nights_in_full_and_longer_ones_not_at_all(): void
    {
        $this->inState('MA');
        // Hospitable says 30 nights; the state's rule for short-term rentals is 31.
        $this->tax('state', 'State lodging tax', 0.057, ['nightly-rate', 'cleaning-fees'], 30);
        $this->settings(['long_cleaning_fee' => 20000, 'moving_costs' => 9000, 'application_fee' => 5000, 'security_deposit' => 100000]);

        // 31 nights: rent and cleaning, never moving costs, the application fee or the deposit.
        $taxed = $this->quote('2027-03-01', '2027-04-01');
        $this->assertSame('monthly', $taxed['stay_type']);
        $this->assertSame(18810, $taxed['tax_total']); // 5.7% of $3,100 + $200

        $this->assertSame([], $this->quote('2027-03-01', '2027-04-02')['taxes']);
    }

    public function test_connecticut_taxes_only_the_first_30_nights_rent_and_nothing_from_90_nights(): void
    {
        $this->inState('CT');
        $this->tax('state', 'State lodging tax', 0.15, ['nightly-rate', 'cleaning-fees']);
        $this->settings(['cleaning_fee' => 9500, 'long_cleaning_fee' => 20000]);

        // 29 nights: everything, cleaning included.
        $this->assertSame(44925, $this->quote('2027-03-01', '2027-03-30')['tax_total']); // 15% of $2,900 + $95

        // 45 nights from 10 March: 22 nights in March, then 8 of April's 23 are
        // within the first 30. No tax on the cleaning fee.
        $quote = $this->quote('2027-03-10', '2027-04-24');
        $this->assertSame(['state' => 33000], $this->taxAmounts($quote['payments'][0]['items']));
        $this->assertSame(['state' => 12000], $this->taxAmounts($quote['payments'][1]['items']));
        $this->assertSame(45000, $quote['tax_total']);

        $this->assertSame([], $this->quote('2027-03-01', '2027-05-30')['taxes']); // 90 nights
    }

    public function test_elsewhere_each_tax_follows_hospitables_night_limit(): void
    {
        $this->inState('NH');
        $this->tax('limited', 'State lodging tax', 0.085, ['nightly-rate'], 30);
        $this->tax('always', 'City lodging tax', 0.01, ['nightly-rate']);

        // 30 nights, $3,000: both taxes. 31 nights: only the one without a limit.
        $this->assertSame(25500 + 3000, $this->quote('2026-12-01', '2026-12-31')['tax_total']);
        $this->assertSame(3100, $this->quote('2026-12-01', '2027-01-01')['tax_total']);
    }

    public function test_on_a_long_stay_a_percentage_code_comes_off_the_rent_only(): void
    {
        $this->settings(['moving_costs' => 9000, 'application_fee' => 5000, 'long_cleaning_fee' => 20000, 'security_deposit' => 100000]);
        $this->addPromotion('SAVE10', ['percent_off' => 10]);

        $quote = $this->quote('2027-03-15', '2027-06-15', [], 'SAVE10');

        $this->assertSame(47000, $quote['payments'][0]['discount']); // 10% of March + April rent only
        $this->assertSame(31000, $quote['payments'][1]['discount']);
        $this->assertSame(14000, $quote['payments'][2]['discount']);
        foreach (['moving_costs', 'application_fee'] as $key) {
            $this->assertFalse(collect($quote['payments'][0]['items'])->firstWhere('key', $key)['discountable']);
        }
    }

    public function test_on_a_short_stay_a_percentage_code_comes_off_every_payment(): void
    {
        $this->settings(['payment_terms' => [['percent' => 50, 'days_before_check_in' => null], ['percent' => 50, 'days_before_check_in' => 30]]]);
        $this->addPromotion('SAVE10', ['percent_off' => 10]);

        $quote = $this->quote('2027-02-01', '2027-02-21', [], 'save10');

        $this->assertNull($quote['discount_error']);
        $this->assertSame('SAVE10', $quote['discount']['code']);
        $this->assertSame(10000, $quote['payments'][0]['discount']);
        $this->assertSame(10000, $quote['payments'][1]['discount']);
        $this->assertSame(200000 - 20000, $quote['total']);
    }

    public function test_a_fixed_amount_code_comes_off_the_first_payment_only(): void
    {
        $this->settings(['payment_terms' => [['percent' => 50, 'days_before_check_in' => null], ['percent' => 50, 'days_before_check_in' => 30]]]);
        $this->addPromotion('FIFTY', ['amount_off' => 5000, 'currency' => 'usd']);

        $quote = $this->quote('2027-02-01', '2027-02-21', [], 'FIFTY');

        $this->assertSame(5000, $quote['payments'][0]['discount']);
        $this->assertSame(0, $quote['payments'][1]['discount']);
        $this->assertSame(200000 - 5000, $quote['total']);
    }

    public function test_codes_that_cannot_be_used_explain_why_and_change_nothing(): void
    {
        $this->addPromotion('OLD', ['percent_off' => 10], ['expires_at' => now()->subDay()->timestamp]);
        $this->addPromotion('GONE', ['percent_off' => 10], ['max_redemptions' => 5, 'times_redeemed' => 5]);
        $this->addPromotion('ELSEWHERE', ['percent_off' => 10, 'metadata' => ['property_ids' => 'some-other-listing']]);
        $this->addPromotion('BIGSPEND', ['percent_off' => 10], ['restrictions' => ['minimum_amount' => 1000000, 'minimum_amount_currency' => 'usd']]);
        $this->addPromotion('EUROS', ['amount_off' => 1000, 'currency' => 'eur']);

        $cases = ['NOPE' => 'not_found', 'OLD' => 'expired', 'GONE' => 'used_up', 'ELSEWHERE' => 'not_for_listing', 'BIGSPEND' => 'minimum_amount', 'EUROS' => 'wrong_currency'];

        foreach ($cases as $code => $reason) {
            $quote = $this->quote('2026-10-10', '2026-10-12', [], $code);
            $this->assertSame($reason, $quote['discount_error'], $code);
            $this->assertNull($quote['discount']);
            $this->assertSame(20000, $quote['total']);
        }
    }

    public function test_stripe_being_unreachable_says_so_and_still_prices_the_stay(): void
    {
        $quote = $this->quote('2026-10-10', '2026-10-12', [], 'STRIPE_DOWN');

        $this->assertTrue($quote['available']);
        $this->assertSame('check_failed', $quote['discount_error']);
        $this->assertSame(20000, $quote['total']);
    }

    public function test_a_listing_restricted_code_works_on_its_own_listing(): void
    {
        $this->addPromotion('HERE', ['percent_off' => 25, 'metadata' => ['property_ids' => 'x, '.$this->property->id]]);

        $this->assertSame(5000, $this->quote('2026-10-10', '2026-10-12', [], 'HERE')['discount']['amount']);
    }

    public function test_the_endpoint_validates_and_hides_unlisted_listings(): void
    {
        $this->postJson("/api/properties/{$this->property->id}/quote", ['check_in' => '2026-10-10', 'check_out' => '2026-10-12', 'adults' => 2])
            ->assertOk()
            ->assertJsonPath('total', 20000)
            ->assertJsonPath('payments.0.due_date', null);

        $this->postJson("/api/properties/{$this->property->id}/quote", ['check_in' => '2026-10-10', 'check_out' => '2026-10-09', 'adults' => 2])
            ->assertStatus(422);

        $hidden = Property::factory()->unlisted()->create();
        $this->postJson("/api/properties/{$hidden->id}/quote", ['check_in' => '2026-10-10', 'check_out' => '2026-10-12', 'adults' => 2])
            ->assertNotFound();
    }

    public function test_the_markup_raises_the_nightly_price_and_everything_worked_out_from_it(): void
    {
        $this->settings(['markup_percent' => 12.5, 'cleaning_fee' => 9500]);
        $this->tax('state', 'State lodging tax', 0.1, ['nightly-rate', 'cleaning-fees']);
        $this->addPromotion('SAVE10', ['percent_off' => 10]);

        $quote = $this->quote('2026-12-10', '2026-12-13', [], 'SAVE10');

        // $100 nights become $112.50; the cleaning fee isn't raised.
        $this->assertSame(['accommodation' => 33750, 'cleaning_fee' => 9500], $this->amounts($quote));
        $this->assertSame(11250, $quote['lines'][0]['average']);
        $this->assertSame(12.5, $quote['markup_percent']);
        $this->assertSame(3750, $quote['markup_amount']);
        // The discount and the tax work on the raised price.
        $this->assertSame(4325, $quote['discount']['amount']); // 10% of $337.50 + $95
        $this->assertSame(3893, $quote['tax_total']); // 10% of ($432.50 - $43.25)
    }

    public function test_long_stay_rent_includes_the_markup(): void
    {
        $this->settings(['markup_percent' => 10]);

        $quote = $this->quote('2027-03-01', '2027-04-01');

        $this->assertSame(341000, $quote['rent_months'][0]['amount']); // 31 nights at $110
        $this->assertSame(31000, $quote['markup_amount']);
    }

    public function test_guests_see_the_raised_price_but_never_the_markup(): void
    {
        $this->settings(['markup_percent' => 10]);

        $this->postJson("/api/properties/{$this->property->id}/quote", ['check_in' => '2026-10-10', 'check_out' => '2026-10-12', 'adults' => 2])
            ->assertOk()
            ->assertJsonPath('total', 22000)
            ->assertJsonMissingPath('markup_percent')
            ->assertJsonMissingPath('markup_amount');

        $this->getJson("/api/properties/{$this->property->id}/availability?from=2026-10-10&to=2026-10-12")
            ->assertOk()
            ->assertJsonPath('days.0.price', 11000)
            ->assertJsonPath('from_price', 11000);
    }

    // Staff's cost breakdown lists every line, the discount and the taxes, and
    // reads them as adding up to the total.
    public function test_the_lines_less_the_discount_plus_taxes_make_the_total(): void
    {
        $this->settings([
            'markup_percent' => 10, 'cleaning_fee' => 9500, 'security_deposit' => 50000,
            'application_fee' => 5000, 'moving_costs' => 20000, 'long_cleaning_fee' => 15000, 'long_cleaning_fee_mode' => 'per_stay',
        ]);
        $this->tax('state', 'State lodging tax', 0.1, ['nightly-rate', 'cleaning-fees']);
        $this->addPromotion('SAVE10', ['percent_off' => 10]);

        foreach ([['2026-12-10', '2026-12-13'], ['2027-03-15', '2027-05-20']] as [$checkIn, $checkOut]) {
            $quote = $this->quote($checkIn, $checkOut, [], 'SAVE10');

            $sum = array_sum(array_column($quote['lines'], 'amount')) - ($quote['discount']['amount'] ?? 0) + $quote['tax_total'];
            $this->assertSame($quote['total'], $sum, "{$checkIn} to {$checkOut}");
        }
    }
}
