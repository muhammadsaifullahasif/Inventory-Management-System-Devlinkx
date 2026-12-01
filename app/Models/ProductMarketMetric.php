<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cached demand metrics for a product (see DemandMetrics). Null values mean "not enough history".
 */
class ProductMarketMetric extends Model
{
    protected $fillable = [
        'product_id',
        'units_per_day_7d',
        'units_per_day_30d',
        'units_30d',
        'trend',
        'trend_recent_units',
        'trend_earlier_units',
        'price_volatility_pct',
        'demand_score',
        'last_sale_at',
        'listings_tracked',
        'computed_at',
    ];

    protected $casts = [
        'units_per_day_7d' => 'decimal:2',
        'units_per_day_30d' => 'decimal:2',
        'units_30d' => 'decimal:2',
        'trend_recent_units' => 'decimal:2',
        'trend_earlier_units' => 'decimal:2',
        'price_volatility_pct' => 'decimal:2',
        'demand_score' => 'integer',
        'listings_tracked' => 'integer',
        'last_sale_at' => 'datetime',
        'computed_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
