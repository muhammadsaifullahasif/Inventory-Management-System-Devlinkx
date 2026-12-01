<?php

namespace Tests\Unit\MarketResearch;

use App\Services\MarketResearch\ProfitCalculator;
use PHPUnit\Framework\TestCase;

class ProfitCalculatorTest extends TestCase
{
    private const SETTINGS = [
        'final_value_fee_pct' => 10,
        'ad_rate_pct' => 2,
        'fixed_fee_per_order' => 0.30,
        'default_shipping_cost' => 5,
        'tax_pct' => 3,
    ];

    public function test_fixed_numbers(): void
    {
        // price 100: fees 10 + 0.30, ad 2, tax 3, shipping 5, cost 40 => profit 39.70
        $r = (new ProfitCalculator())->calculate(100, 40, self::SETTINGS);

        $this->assertSame(10.30, $r['fees']);
        $this->assertSame(2.0, $r['ad_cost']);
        $this->assertSame(3.0, $r['tax']);
        $this->assertSame(5.0, $r['shipping']);
        $this->assertSame(39.70, $r['profit']);
        $this->assertSame(39.7, $r['margin_pct']);
        $this->assertTrue($r['cost_known']);
        $this->assertSame(79.70, $r['max_purchase_price']);
    }

    public function test_selling_at_the_max_purchase_price_gives_zero_profit(): void
    {
        $calc = new ProfitCalculator();
        $max = $calc->calculate(100, 40, self::SETTINGS)['max_purchase_price'];

        $r = $calc->calculate(100, $max, self::SETTINGS);

        $this->assertSame(0.0, $r['profit']);
        $this->assertSame(0.0, $r['margin_pct']);
    }

    public function test_negative_profit(): void
    {
        $r = (new ProfitCalculator())->calculate(100, 90, self::SETTINGS);

        $this->assertSame(-10.3, $r['profit']);
        $this->assertSame(-10.3, $r['margin_pct']);
    }

    public function test_missing_or_zero_cost_is_unknown_and_never_divides_by_zero(): void
    {
        foreach ([null, 0.0] as $cost) {
            $r = (new ProfitCalculator())->calculate(100, $cost, self::SETTINGS);

            $this->assertFalse($r['cost_known']);
            $this->assertNull($r['cost']);
            $this->assertNull($r['profit']);
            $this->assertNull($r['margin_pct']);
            $this->assertSame(79.70, $r['max_purchase_price']);
        }
    }

    public function test_zero_or_missing_price_gives_nulls(): void
    {
        foreach ([null, 0.0, -5.0] as $price) {
            $r = (new ProfitCalculator())->calculate($price, 40, self::SETTINGS);

            $this->assertNull($r['profit']);
            $this->assertNull($r['margin_pct']);
            $this->assertNull($r['max_purchase_price']);
        }
    }

    public function test_max_purchase_price_never_goes_below_zero(): void
    {
        // price 5, shipping 5 and fees leave nothing at all
        $r = (new ProfitCalculator())->calculate(5, 1, self::SETTINGS);

        $this->assertSame(0.0, $r['max_purchase_price']);
        $this->assertLessThan(0, $r['profit']);
    }

    public function test_missing_settings_keys_count_as_zero(): void
    {
        $r = (new ProfitCalculator())->calculate(50, 20, []);

        $this->assertSame(30.0, $r['profit']);
        $this->assertSame(60.0, $r['margin_pct']);
    }
}
