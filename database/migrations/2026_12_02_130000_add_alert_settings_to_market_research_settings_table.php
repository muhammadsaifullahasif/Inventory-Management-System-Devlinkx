<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COLUMNS = [
        'alert_competitor_cheaper_enabled', 'alert_competitor_cheaper_pct',
        'alert_price_drop_enabled', 'alert_price_drop_pct',
        'alert_demand_drop_enabled', 'alert_demand_drop_points',
        'alert_low_margin_enabled', 'alert_min_margin_pct',
        'alert_cooldown_hours', 'alert_email_enabled',
    ];

    /** Every rule starts switched off: nothing is sent until someone turns a rule on. */
    public function up(): void
    {
        Schema::table('market_research_settings', function (Blueprint $table) {
            $table->boolean('alert_competitor_cheaper_enabled')->default(false);
            $table->decimal('alert_competitor_cheaper_pct', 5, 2)->default('5.00');
            $table->boolean('alert_price_drop_enabled')->default(false);
            $table->decimal('alert_price_drop_pct', 5, 2)->default('10.00');
            $table->boolean('alert_demand_drop_enabled')->default(false);
            $table->unsignedTinyInteger('alert_demand_drop_points')->default(15);
            $table->boolean('alert_low_margin_enabled')->default(false);
            $table->decimal('alert_min_margin_pct', 5, 2)->default('10.00');
            $table->unsignedSmallInteger('alert_cooldown_hours')->default(72);
            $table->boolean('alert_email_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('market_research_settings', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
