<?php

namespace App\Services\MarketResearch;

/**
 * Per-unit profit estimate for selling at a given price. Pure: no DB, no framework.
 *
 *   fees   = price x final_value_fee_pct / 100 + fixed_fee_per_order
 *   ad     = price x ad_rate_pct / 100
 *   tax    = price x tax_pct / 100          (a percentage of the sell price)
 *   profit = price - cost - fees - ad - tax - shipping
 *   margin = profit / price x 100
 *
 * max_purchase_price is the highest unit cost at which profit is zero (never below 0).
 * A missing or zero cost means "cost unknown": profit and margin are null, never a division by zero.
 */
class ProfitCalculator
{
    /**
     * @param  array{final_value_fee_pct?:float|int, ad_rate_pct?:float|int, fixed_fee_per_order?:float|int, default_shipping_cost?:float|int, tax_pct?:float|int}  $settings
     * @return array{sell_price:?float, cost:?float, cost_known:bool, fees:?float, ad_cost:?float, tax:?float, shipping:?float, profit:?float, margin_pct:?float, max_purchase_price:?float}
     */
    public function calculate(?float $sellPrice, ?float $unitCost, array $settings): array
    {
        $costKnown = $unitCost !== null && $unitCost > 0;

        if ($sellPrice === null || $sellPrice <= 0) {
            return [
                'sell_price' => $sellPrice, 'cost' => $costKnown ? round($unitCost, 2) : null, 'cost_known' => $costKnown,
                'fees' => null, 'ad_cost' => null, 'tax' => null, 'shipping' => null,
                'profit' => null, 'margin_pct' => null, 'max_purchase_price' => null,
            ];
        }

        $fees = $sellPrice * (float) ($settings['final_value_fee_pct'] ?? 0) / 100 + (float) ($settings['fixed_fee_per_order'] ?? 0);
        $ad = $sellPrice * (float) ($settings['ad_rate_pct'] ?? 0) / 100;
        $tax = $sellPrice * (float) ($settings['tax_pct'] ?? 0) / 100;
        $shipping = (float) ($settings['default_shipping_cost'] ?? 0);

        $netBeforeCost = $sellPrice - $fees - $ad - $tax - $shipping;
        $profit = $costKnown ? $netBeforeCost - $unitCost : null;

        return [
            'sell_price' => round($sellPrice, 2),
            'cost' => $costKnown ? round($unitCost, 2) : null,
            'cost_known' => $costKnown,
            'fees' => round($fees, 2),
            'ad_cost' => round($ad, 2),
            'tax' => round($tax, 2),
            'shipping' => round($shipping, 2),
            'profit' => $profit === null ? null : round($profit, 2),
            'margin_pct' => $profit === null ? null : round($profit / $sellPrice * 100, 2),
            'max_purchase_price' => round(max(0.0, $netBeforeCost), 2),
        ];
    }
}
