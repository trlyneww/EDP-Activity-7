<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plant_losses', function (Blueprint $table): void {
            $table->id();
            $table->string('lost_at', 20)->index();
            $table->string('location', 20)->default('nursery')->index();
            $table->foreignId('delivery_id')->nullable()->constrained('deliveries')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('stock_applied')->default(true);
            $table->integer('total_units')->default(0);
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('plant_loss_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plant_loss_id')->constrained('plant_losses')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('plants')->cascadeOnDelete();
            $table->integer('quantity');
            $table->decimal('unit_cost', 10, 2)->default(0);
            $table->decimal('line_total', 12, 2)->default(0);
            $table->integer('previous_stock')->nullable();
            $table->integer('new_stock')->nullable();
            $table->timestamps();
        });

        Schema::create('plant_loss_lot_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plant_loss_item_id')->constrained('plant_loss_items')->cascadeOnDelete();
            $table->foreignId('stock_lot_id')->nullable()->constrained('inventory_stock_lots')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('source_label')->nullable();
            $table->integer('quantity');
            $table->decimal('unit_cost', 10, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plant_loss_lot_allocations');
        Schema::dropIfExists('plant_loss_items');
        Schema::dropIfExists('plant_losses');
    }
};
