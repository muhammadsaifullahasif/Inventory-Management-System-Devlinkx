<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Daily history of a product's demand score. recorded_on is deliberately left as a 'Y-m-d' string,
 * so it compares exactly against the stored date on every database driver.
 */
class ProductDemandScore extends Model
{
    public $timestamps = false;

    protected $fillable = ['product_id', 'recorded_on', 'score'];

    protected $casts = ['score' => 'integer'];
}
