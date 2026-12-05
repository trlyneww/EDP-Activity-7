<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('classification_id')
                ->constrained('classifications')
                ->restrictOnDelete()
                ->cascadeOnUpdate();
            $table->string('name')->index();
            $table->decimal('price', 12, 2);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->decimal('pickup_price', 12, 2)->nullable();
            $table->decimal('reseller_price', 12, 2)->nullable();
            $table->decimal('previous_cost_price', 12, 2)->nullable();
            $table->integer('stock_quantity')->default(40);
            $table->timestamp('last_restocked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plants');
    }
};
