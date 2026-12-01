<?php

namespace App\Services\MarketResearch;

use Illuminate\Support\Facades\DB;

/**
 * Current average unit cost per product, from product_stocks.avg_cost (the figure the stock
 * valuation reports use; purchases keep it up to date). Quantity-weighted across stock
 * locations; if nothing is in stock, falls back to the plain average of the recorded costs.
 * One grouped query for any number of products.
 */
class ProductCostResolver
{
    /**
     * @param  array<int>  $productIds
     * @return array<int, float>  product id => cost; products with no known (>0) cost are absent
     */
    public function forProducts(array $productIds): array
    {
        if (!$productIds) {
            return [];
        }

        $rows = DB::table('product_stocks')
            ->whereIn('product_id', $productIds)
            ->where('avg_cost', '>', 0)
            ->groupBy('product_id')
            ->selectRaw('product_id,
                SUM(CASE WHEN quantity > 0 THEN quantity * avg_cost ELSE 0 END) AS stock_value,
                SUM(CASE WHEN quantity > 0 THEN quantity ELSE 0 END) AS stock_qty,
                AVG(avg_cost) AS plain_avg')
            ->get();

        $costs = [];
        foreach ($rows as $row) {
            $cost = (float) $row->stock_qty > 0
                ? (float) $row->stock_value / (float) $row->stock_qty
                : (float) $row->plain_avg;

            if ($cost > 0) {
                $costs[(int) $row->product_id] = round($cost, 4);
            }
        }

        return $costs;
    }
}
