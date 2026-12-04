<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPriceComparison extends Model
{
    protected $fillable = [
        'product_id',
        'competitor_seller',
        'competitor_price',
        'currency',
        'items_sold_last_month',
        'channel_item_id',
        'listing_url',
        'rank',
        'captured_at',
        'listing_title',
        'image_url',
        'item_condition',
        'shipping_cost',
        'seller_feedback_pct',
        'seller_feedback_score',
        'item_location',
        'available_quantity',
    ];

    protected $casts = [
        'competitor_price' => 'decimal:2',
        'items_sold_last_month' => 'integer',
        'rank' => 'integer',
        'captured_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
