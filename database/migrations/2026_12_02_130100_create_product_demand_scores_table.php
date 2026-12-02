<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One demand score per product per day. product_market_metrics only holds the latest score,
     * and the "score fell week over week" alert needs the earlier one.
     */
    public function up(): void
    {
        Schema::create('product_demand_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->date('recorded_on');
            $table->unsignedTinyInteger('score'); // 0-100

            $table->unique(['product_id', 'recorded_on']);
            $table->index('recorded_on'); // used by the pruning command
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_demand_scores');
    }
};
