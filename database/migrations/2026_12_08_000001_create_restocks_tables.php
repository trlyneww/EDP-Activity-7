<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('restocks', function (Blueprint $table) {
            $table->id();
            $table->string('restocked_at', 20)->index();
            $table->string('source', 120)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('stock_applied')->default(true);
            $table->unsignedInteger('total_units')->default(0);
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('restock_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restock_id')->constrained('restocks')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('plants')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 12, 2)->nullable();
            $table->decimal('line_total', 12, 2)->default(0);
            $table->integer('previous_stock')->nullable();
            $table->integer('new_stock')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restock_items');
        Schema::dropIfExists('restocks');
    }
};
