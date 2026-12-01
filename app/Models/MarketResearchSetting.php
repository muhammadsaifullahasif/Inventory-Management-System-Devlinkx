<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Single-row settings table for Market Research profit estimates. Read via
 * MarketResearchSetting::current(); degrades to defaults if the row or table is missing
 * (same approach as ShippingSetting / MessageSetting).
 *
 * The app holds no per-channel fee rates (only actual fees on synced orders), so these are global.
 */
class MarketResearchSetting extends Model
{
    protected $fillable = [
        'final_value_fee_pct',
        'ad_rate_pct',
        'fixed_fee_per_order',
        'default_shipping_cost',
        'tax_pct',
    ];

    protected $casts = [
        'final_value_fee_pct' => 'decimal:2',
        'ad_rate_pct' => 'decimal:2',
        'fixed_fee_per_order' => 'decimal:2',
        'default_shipping_cost' => 'decimal:2',
        'tax_pct' => 'decimal:2',
    ];

    public static function current(): self
    {
        try {
            return static::query()->first() ?? static::defaults();
        } catch (\Throwable $e) {
            return static::defaults();
        }
    }

    public static function defaults(): self
    {
        return new static([
            'final_value_fee_pct' => '13.25',
            'ad_rate_pct' => '2.00',
            'fixed_fee_per_order' => '0.30',
            'default_shipping_cost' => '0.00',
            'tax_pct' => '0.00',
        ]);
    }

    /** The plain numbers ProfitCalculator works with. */
    public function toCalculatorSettings(): array
    {
        return [
            'final_value_fee_pct' => (float) $this->final_value_fee_pct,
            'ad_rate_pct' => (float) $this->ad_rate_pct,
            'fixed_fee_per_order' => (float) $this->fixed_fee_per_order,
            'default_shipping_cost' => (float) $this->default_shipping_cost,
            'tax_pct' => (float) $this->tax_pct,
        ];
    }
}
