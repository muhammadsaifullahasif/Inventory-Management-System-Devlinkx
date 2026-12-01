<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Single-row settings table (read via MarketResearchSetting::current()).
        Schema::create('market_research_settings', function (Blueprint $table) {
            $table->id();
            $table->decimal('final_value_fee_pct', 5, 2)->default('13.25');
            $table->decimal('ad_rate_pct', 5, 2)->default('2.00');
            $table->decimal('fixed_fee_per_order', 8, 2)->default('0.30');
            $table->decimal('default_shipping_cost', 8, 2)->default('0.00');
            $table->decimal('tax_pct', 5, 2)->default('0.00');
            $table->timestamps();
        });

        // Seed the defaults (the column defaults above) so the settings page has a row to edit.
        if (DB::table('market_research_settings')->count() === 0) {
            DB::table('market_research_settings')->insert(['created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('market_research_settings');
    }
};
