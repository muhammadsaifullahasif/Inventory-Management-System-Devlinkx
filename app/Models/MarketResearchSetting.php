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
        'alert_competitor_cheaper_enabled',
        'alert_competitor_cheaper_pct',
        'alert_price_drop_enabled',
        'alert_price_drop_pct',
        'alert_demand_drop_enabled',
        'alert_demand_drop_points',
        'alert_low_margin_enabled',
        'alert_min_margin_pct',
        'alert_cooldown_hours',
        'alert_email_enabled',
    ];

    protected $casts = [
        'final_value_fee_pct' => 'decimal:2',
        'ad_rate_pct' => 'decimal:2',
        'fixed_fee_per_order' => 'decimal:2',
        'default_shipping_cost' => 'decimal:2',
        'tax_pct' => 'decimal:2',
        'alert_competitor_cheaper_enabled' => 'boolean',
        'alert_competitor_cheaper_pct' => 'decimal:2',
        'alert_price_drop_enabled' => 'boolean',
        'alert_price_drop_pct' => 'decimal:2',
        'alert_demand_drop_enabled' => 'boolean',
        'alert_demand_drop_points' => 'integer',
        'alert_low_margin_enabled' => 'boolean',
        'alert_min_margin_pct' => 'decimal:2',
        'alert_cooldown_hours' => 'integer',
        'alert_email_enabled' => 'boolean',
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
            'alert_competitor_cheaper_enabled' => false,
            'alert_competitor_cheaper_pct' => '5.00',
            'alert_price_drop_enabled' => false,
            'alert_price_drop_pct' => '10.00',
            'alert_demand_drop_enabled' => false,
            'alert_demand_drop_points' => 15,
            'alert_low_margin_enabled' => false,
            'alert_min_margin_pct' => '10.00',
            'alert_cooldown_hours' => 72,
            'alert_email_enabled' => false,
        ]);
    }

    public function hasEnabledAlerts(): bool
    {
        return $this->alert_competitor_cheaper_enabled || $this->alert_price_drop_enabled
            || $this->alert_demand_drop_enabled || $this->alert_low_margin_enabled;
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
