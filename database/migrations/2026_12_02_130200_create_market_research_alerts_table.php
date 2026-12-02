<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_research_alerts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('rule', 40);
            $table->text('message');
            // Run the alert was raised from; stops one price drop being reported twice.
            $table->timestamp('data_captured_at')->nullable();
            // useCurrent(): MySQL rejects a NOT NULL timestamp without a default.
            $table->timestamp('triggered_at')->useCurrent();

            $table->index(['product_id', 'rule', 'triggered_at']);
            $table->index('triggered_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_research_alerts');
    }
};
