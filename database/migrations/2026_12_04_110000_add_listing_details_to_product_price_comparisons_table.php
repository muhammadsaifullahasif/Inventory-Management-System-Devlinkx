<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'listing_title', 'image_url', 'item_condition', 'shipping_cost', 'seller_feedback_pct',
        'seller_feedback_score', 'item_location', 'available_quantity',
    ];

    public function up(): void
    {
        Schema::table('product_price_comparisons', function (Blueprint $table) {
            // All nullable: eBay does not send every detail for every listing.
            $table->string('listing_title')->nullable();
            $table->text('image_url')->nullable();
            $table->string('item_condition', 100)->nullable();
            $table->decimal('shipping_cost', 10, 2)->nullable();
            $table->decimal('seller_feedback_pct', 5, 2)->nullable();
            $table->unsignedInteger('seller_feedback_score')->nullable();
            $table->string('item_location', 100)->nullable();
            $table->unsignedInteger('available_quantity')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('product_price_comparisons', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
