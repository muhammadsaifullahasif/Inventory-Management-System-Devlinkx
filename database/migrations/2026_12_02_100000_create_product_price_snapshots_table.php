<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Append-only history of every competitor price/sold reading taken by Market Research.
     * product_price_comparisons keeps only the latest run; this table keeps all of them.
     */
    public function up(): void
    {
        Schema::create('product_price_snapshots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('competitor_seller');
            $table->string('channel_item_id')->nullable();
            $table->decimal('price', 10, 2);
            $table->string('currency', 10)->default('USD');
            // Estimated cumulative units sold. NULL = eBay did not report a figure (not the same as 0).
            $table->unsignedInteger('sold_quantity')->nullable();
            $table->unsignedTinyInteger('rank');
            $table->timestamp('captured_at');

            $table->index(['product_id', 'captured_at']);
            $table->index(['channel_item_id', 'captured_at']);
            $table->index('captured_at'); // used by the pruning command
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_price_snapshots');
    }
};
