<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One competitor reading from one Market Research run. Append-only: rows are never updated,
 * only inserted, and removed by the price-snapshots:prune command.
 */
class ProductPriceSnapshot extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'product_id',
        'competitor_seller',
        'channel_item_id',
        'price',
        'currency',
        'sold_quantity',
        'rank',
        'captured_at',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'sold_quantity' => 'integer', // null stays null: eBay did not report it
        'rank' => 'integer',
        'captured_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
