<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MarketResearchAlert extends Model
{
    public const COMPETITOR_CHEAPER = 'competitor_cheaper';
    public const PRICE_DROP = 'price_drop';
    public const DEMAND_DROP = 'demand_drop';
    public const LOW_MARGIN = 'low_margin';

    public const LABELS = [
        self::COMPETITOR_CHEAPER => 'Cheaper competitor',
        self::PRICE_DROP => 'Competitor price drop',
        self::DEMAND_DROP => 'Demand falling',
        self::LOW_MARGIN => 'Low margin',
    ];

    public $timestamps = false;

    protected $fillable = ['product_id', 'rule', 'message', 'data_captured_at', 'triggered_at'];

    protected $casts = [
        'data_captured_at' => 'datetime',
        'triggered_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
