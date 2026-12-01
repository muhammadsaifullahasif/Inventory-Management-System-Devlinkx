<?php

namespace Tests\Unit\MarketResearch;

use App\Models\Product;
use App\Models\ProductPriceComparison;
use App\Services\MarketResearch\PriceStatistics;
use App\Services\MarketResearch\ProductMarketSummary;
use Tests\TestCase;

class PriceStatisticsTest extends TestCase
{
    public function test_empty_list_returns_zero_count_and_nulls(): void
    {
        $r = (new PriceStatistics())->calculate([]);

        $this->assertSame(0, $r['count']);
        foreach (['min', 'max', 'mean', 'median', 'std_dev', 'volatility_pct'] as $key) {
            $this->assertNull($r[$key], $key);
        }
    }

    public function test_single_value(): void
    {
        $r = (new PriceStatistics())->calculate(['12.50']);

        $this->assertSame(1, $r['count']);
        $this->assertSame(12.5, $r['min']);
        $this->assertSame(12.5, $r['max']);
        $this->assertSame(12.5, $r['mean']);
        $this->assertSame(12.5, $r['median']);
        $this->assertSame(0.0, $r['std_dev']);
        $this->assertSame(0.0, $r['volatility_pct']);
    }

    public function test_two_values_median_is_the_midpoint(): void
    {
        $r = (new PriceStatistics())->calculate([10, 20]);

        $this->assertSame(2, $r['count']);
        $this->assertSame(15.0, $r['mean']);
        $this->assertSame(15.0, $r['median']);
        $this->assertSame(5.0, $r['std_dev']);          // population: sqrt(((5)^2 + (5)^2) / 2)
        $this->assertSame(33.33, $r['volatility_pct']); // 5 / 15 * 100
    }

    public function test_known_dataset_unsorted_input(): void
    {
        // classic: mean 5, population variance 4, std dev 2
        $r = (new PriceStatistics())->calculate([9, 4, 5, 2, 7, 4, 5, 4]);

        $this->assertSame(8, $r['count']);
        $this->assertSame(2.0, $r['min']);
        $this->assertSame(9.0, $r['max']);
        $this->assertSame(5.0, $r['mean']);
        $this->assertSame(4.5, $r['median']);
        $this->assertSame(2.0, $r['std_dev']);
        $this->assertSame(40.0, $r['volatility_pct']);
    }

    public function test_odd_count_median_and_invalid_values_are_ignored(): void
    {
        $r = (new PriceStatistics())->calculate([30, null, 'abc', -5, '10', 20]);

        $this->assertSame(3, $r['count']);
        $this->assertSame(20.0, $r['median']);
    }

    public function test_all_zero_prices_give_null_volatility(): void
    {
        $r = (new PriceStatistics())->calculate([0, 0]);

        $this->assertSame(2, $r['count']);
        $this->assertNull($r['volatility_pct']);
    }

    // ------------------------------------------------------------ position

    public function test_position_logic(): void
    {
        $s = new ProductMarketSummary(new PriceStatistics());

        $this->assertSame(['position' => 'below', 'difference_pct' => -20.0], $s->position(80, 100));
        $this->assertSame(['position' => 'above', 'difference_pct' => 12.5], $s->position(112.5, 100));
        $this->assertSame(['position' => 'at', 'difference_pct' => 1.0], $s->position(101, 100));   // boundary is inclusive
        $this->assertSame(['position' => 'at', 'difference_pct' => -0.5], $s->position(99.5, 100));
        $this->assertSame(['position' => 'above', 'difference_pct' => 1.5], $s->position(101.5, 100));
        $this->assertSame(['position' => null, 'difference_pct' => null], $s->position(null, 100));
        $this->assertSame(['position' => null, 'difference_pct' => null], $s->position(50, null));
        $this->assertSame(['position' => null, 'difference_pct' => null], $s->position(50, 0.0));
    }

    public function test_product_summary_uses_latest_competitors_and_finds_the_cheapest(): void
    {
        $product = new Product(['price' => '18.00']);
        $product->setRelation('priceComparisons', collect([
            new ProductPriceComparison(['competitor_seller' => 'a', 'competitor_price' => '25.00', 'currency' => 'USD', 'listing_url' => 'https://x/a']),
            new ProductPriceComparison(['competitor_seller' => 'b', 'competitor_price' => '20.00', 'currency' => 'USD']),
            new ProductPriceComparison(['competitor_seller' => 'c', 'competitor_price' => '30.00', 'currency' => 'USD']),
        ]));

        $r = (new ProductMarketSummary(new PriceStatistics()))->forProduct($product);

        $this->assertSame(25.0, $r['stats']['median']);
        $this->assertSame(18.0, $r['our_price']);
        $this->assertSame('below', $r['position']);
        $this->assertSame(-28.0, $r['difference_pct']);
        $this->assertSame('b', $r['cheapest']['seller']);
        $this->assertSame(20.0, $r['cheapest']['price']);
    }

    public function test_product_summary_without_competitors_or_own_price(): void
    {
        $product = new Product(['price' => null]);
        $product->setRelation('priceComparisons', collect());

        $r = (new ProductMarketSummary(new PriceStatistics()))->forProduct($product);

        $this->assertSame(0, $r['stats']['count']);
        $this->assertNull($r['position']);
        $this->assertNull($r['cheapest']);
        $this->assertNull($r['our_price']);
    }
}
