<?php

namespace App\Services\MarketResearch;

use App\Models\Product;

/**
 * Read-side summary of where a product's price sits against its latest competitor prices.
 * Uses the product's priceComparisons relation (the latest run), so eager-load it on lists.
 */
class ProductMarketSummary
{
    public const POSITION_BELOW = 'below';
    public const POSITION_AT = 'at';
    public const POSITION_ABOVE = 'above';

    /** Our price within this many percent of the median counts as "at" the market. */
    public const AT_TOLERANCE_PCT = 1.0;

    public function __construct(private PriceStatistics $statistics, private ?ProfitCalculator $profit = null)
    {
        $this->profit ??= new ProfitCalculator();
    }

    /**
     * @return array{
     *   stats: array, our_price: ?float, position: ?string, difference_pct: ?float,
     *   unit_cost: ?float, margin: ?array{current:array, at_median:array},
     *   cheapest: ?array{seller:string, price:float, url:?string, currency:string}
     * }
     */
    public function forProduct(Product $product, ?float $unitCost = null, ?array $profitSettings = null): array
    {
        $comparisons = $product->priceComparisons;

        $stats = $this->statistics->calculate($comparisons->pluck('competitor_price'));

        $ourPrice = is_numeric($product->price) && (float) $product->price > 0 ? round((float) $product->price, 2) : null;

        $position = $this->position($ourPrice, $stats['median']);

        $cheapestRow = $comparisons->sortBy(fn ($c) => (float) $c->competitor_price)->first();

        return [
            'stats' => $stats,
            'our_price' => $ourPrice,
            'position' => $position['position'],
            'difference_pct' => $position['difference_pct'],
            'unit_cost' => $unitCost !== null && $unitCost > 0 ? $unitCost : null,
            // Profit at our current price, and if we matched the median competitor price.
            // null when no profit settings were supplied.
            'margin' => $profitSettings === null ? null : [
                'current' => $this->profit->calculate($ourPrice, $unitCost, $profitSettings),
                'at_median' => $this->profit->calculate($stats['median'], $unitCost, $profitSettings),
            ],
            'cheapest' => $cheapestRow ? [
                'seller' => $cheapestRow->competitor_seller,
                'price' => (float) $cheapestRow->competitor_price,
                'url' => $cheapestRow->listing_url,
                'currency' => $cheapestRow->currency,
            ] : null,
        ];
    }

    /**
     * Pure position logic. difference_pct = (ours - median) / median * 100 (negative = cheaper than the market).
     *
     * @return array{position:?string, difference_pct:?float}
     */
    public function position(?float $ourPrice, ?float $median): array
    {
        if ($ourPrice === null || $median === null || $median <= 0) {
            return ['position' => null, 'difference_pct' => null];
        }

        $diff = round(($ourPrice - $median) / $median * 100, 2);

        $position = match (true) {
            abs($diff) <= self::AT_TOLERANCE_PCT => self::POSITION_AT,
            $diff < 0 => self::POSITION_BELOW,
            default => self::POSITION_ABOVE,
        };

        return ['position' => $position, 'difference_pct' => $diff];
    }
}
