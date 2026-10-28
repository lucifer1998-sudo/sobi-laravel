<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Services\StripeBilling;
use ReflectionMethod;
use Tests\TestCase;

class StripeInvoiceLinesTest extends TestCase
{
    private function lines(array $items, bool $discounted): array
    {
        $method = new ReflectionMethod(StripeBilling::class, 'invoiceLines');

        return $method->invoke(app(StripeBilling::class), $items, $discounted);
    }

    private function firstPayment(): array
    {
        return [
            ['key' => 'rent', 'amount' => 470000, 'discountable' => true],
            ['key' => 'moving_costs', 'amount' => 9000, 'discountable' => false],
            ['key' => 'application_fee', 'amount' => 5000, 'discountable' => false],
            ['key' => 'security_deposit', 'amount' => 100000, 'discountable' => false],
        ];
    }

    public function test_without_a_discount_moving_costs_go_on_the_rent_line(): void
    {
        $lines = $this->lines($this->firstPayment(), false);

        $this->assertSame(['rent', 'application_fee', 'security_deposit'], array_column($lines, 'key'));
        $this->assertSame(479000, $lines[0]['amount']);
    }

    public function test_with_a_discount_moving_costs_stay_apart_and_undiscounted(): void
    {
        $lines = $this->lines($this->firstPayment(), true);

        $this->assertSame(['rent', 'moving_costs', 'application_fee', 'security_deposit'], array_column($lines, 'key'));
        $this->assertSame([true, false, false, false], array_column($lines, 'discountable'));
    }

    public function test_payments_planned_before_flags_were_kept_discount_all_but_the_deposit(): void
    {
        $lines = $this->lines([
            ['key' => 'rent', 'amount' => 100000],
            ['key' => 'cleaning_fee', 'amount' => 9500],
            ['key' => 'security_deposit', 'amount' => 50000],
        ], true);

        $this->assertSame([true, true, false], array_column($lines, 'discountable'));
    }

    public function test_an_other_fee_is_its_own_undiscounted_line_named_in_english(): void
    {
        $items = [
            ['key' => 'rent', 'amount' => 30000, 'discountable' => true],
            ['key' => 'other_fee', 'fee_id' => 'linens', 'name' => ['en' => 'Linens', 'es' => 'Ropa de cama', 'fr' => ''], 'amount' => 3000, 'discountable' => false],
        ];

        $lines = $this->lines($items, true);
        $describe = new ReflectionMethod(StripeBilling::class, 'describe');
        $booking = new Booking(['check_in' => '2026-12-10', 'check_out' => '2026-12-13']);

        $this->assertSame(['other_fee', 3000, false], [$lines[1]['key'], $lines[1]['amount'], $lines[1]['discountable']]);
        $this->assertSame('Linens', $describe->invoke(app(StripeBilling::class), $lines[1], $booking));
    }
}
