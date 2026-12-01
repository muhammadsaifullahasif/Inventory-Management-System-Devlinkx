<?php

namespace App\Services\MarketResearch;

/**
 * Descriptive statistics for a list of competitor prices.
 *
 * Pure: no database, no HTTP, no framework. Standard deviation is the POPULATION standard deviation
 * (we describe the competitors we actually saw, not a sample drawn from a larger group).
 * Results are rounded to 2 decimals (volatility too); count is an int.
 */
class PriceStatistics
{
    /**
     * @param  iterable<int|float|string|null>  $prices  non-numeric, null and negative values are ignored
     * @return array{count:int, min:?float, max:?float, mean:?float, median:?float, std_dev:?float, volatility_pct:?float}
     *         All values except count are null for an empty list; volatility_pct is also null when the mean is 0.
     */
    public function calculate(iterable $prices): array
    {
        $values = [];
        foreach ($prices as $price) {
            if (is_numeric($price) && (float) $price >= 0) {
                $values[] = (float) $price;
            }
        }

        $count = count($values);
        if ($count === 0) {
            return [
                'count' => 0, 'min' => null, 'max' => null, 'mean' => null,
                'median' => null, 'std_dev' => null, 'volatility_pct' => null,
            ];
        }

        sort($values);

        $mean = array_sum($values) / $count;
        $variance = array_sum(array_map(fn (float $v) => ($v - $mean) ** 2, $values)) / $count;
        $stdDev = sqrt($variance);

        $middle = intdiv($count, 2);
        $median = $count % 2 === 1
            ? $values[$middle]
            : ($values[$middle - 1] + $values[$middle]) / 2;

        return [
            'count' => $count,
            'min' => round($values[0], 2),
            'max' => round($values[$count - 1], 2),
            'mean' => round($mean, 2),
            'median' => round($median, 2),
            'std_dev' => round($stdDev, 2),
            'volatility_pct' => $mean > 0 ? round($stdDev / $mean * 100, 2) : null,
        ];
    }
}
