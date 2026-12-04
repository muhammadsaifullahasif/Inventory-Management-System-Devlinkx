<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The SKU mapper table (SKU-mapper-table.pdf): what each code inside a SKU stands for.
 * SKU layout: BRAND-MODEL-YEARS-PART-SIDE, e.g. AD-Q3-1923-L-FL.
 * Where one code has several names, the first row inserted is the one used.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sku_mappings', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10);                 // brand | model | part | side
            $table->string('code', 20);
            $table->string('name', 100);                // comma separated when one code covers several variants
            $table->string('brand_code', 20)->nullable(); // only for model codes shared by two brands
            $table->timestamps();
            $table->index(['type', 'code']);
        });

        $now = now();
        $rows = [];
        foreach (require database_path('data/sku_mappings.php') as $type => $entries) {
            foreach ($entries as $entry) {
                $rows[] = [
                    'type' => $type,
                    'code' => $entry[0],
                    'name' => $entry[1],
                    'brand_code' => $entry[2] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('sku_mappings')->insert($rows);
    }

    public function down(): void
    {
        Schema::dropIfExists('sku_mappings');
    }
};
