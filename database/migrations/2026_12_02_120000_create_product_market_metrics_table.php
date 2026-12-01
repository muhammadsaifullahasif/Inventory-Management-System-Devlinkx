<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cached per-product demand metrics, refreshed daily by market-metrics:compute.
     * Computed from product_price_snapshots; NULL means "not enough history", never zero.
     */
    public function up(): void
    {
        Schema::create('product_market_metrics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->unique()->constrained()->cascadeOnDelete();
            $table->decimal('units_per_day_7d', 10, 2)->nullable();
            $table->decimal('units_per_day_30d', 10, 2)->nullable();
            $table->decimal('units_30d', 10, 2)->nullable();
            $table->string('trend', 10)->nullable();            // rising | falling | stable
            $table->decimal('trend_recent_units', 10, 2)->nullable();
            $table->decimal('trend_earlier_units', 10, 2)->nullable();
            $table->decimal('price_volatility_pct', 8, 2)->nullable();
            $table->unsignedTinyInteger('demand_score')->nullable(); // 0-100
            $table->timestamp('last_sale_at')->nullable();
            $table->unsignedTinyInteger('listings_tracked')->default(0);
            // useCurrent(): MySQL rejects a NOT NULL timestamp without a default unless it is the table's first timestamp column.
            $table->timestamp('computed_at')->useCurrent();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_market_metrics');
    }
};
