<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('size', 40)->default('');
            $table->decimal('unit_price', 12, 2);
            $table->foreignId('plant_id')->nullable()->constrained('plants')->nullOnDelete();
            $table->timestamps();
            $table->unique(['supplier_id', 'name', 'size']);
        });

        Schema::create('inventory_stock_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plant_id')->constrained('plants')->cascadeOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('restock_item_id')->nullable()->constrained('restock_items')->cascadeOnDelete();
            $table->string('source_label', 120)->nullable();
            $table->string('received_at', 20)->index();
            $table->unsignedInteger('initial_qty');
            $table->unsignedInteger('remaining_qty');
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->timestamps();
            $table->index(['plant_id', 'remaining_qty', 'received_at']);
        });

        Schema::create('order_item_lot_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->foreignId('stock_lot_id')->nullable()->constrained('inventory_stock_lots')->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->string('source_label', 120)->nullable();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->timestamps();
        });

        // Seed opening FIFO stock lots from current on-hand stock in plants table.
        $now = now()->toDateTimeString();
        $plantsWithStock = DB::table('plants')->where('stock_quantity', '>', 0)->get();
        foreach ($plantsWithStock as $plant) {
            $receivedAt = $plant->last_restocked_at
                ? substr((string) $plant->last_restocked_at, 0, 10)
                : '2026-01-01';

            DB::table('inventory_stock_lots')->insert([
                'plant_id' => $plant->id,
                'supplier_id' => null,
                'restock_item_id' => null,
                'source_label' => 'Opening Stock',
                'received_at' => $receivedAt,
                'initial_qty' => (int) $plant->stock_quantity,
                'remaining_qty' => (int) $plant->stock_quantity,
                'unit_cost' => round((float) ($plant->cost_price ?? 0), 2),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('order_item_lot_allocations');
        Schema::dropIfExists('inventory_stock_lots');
        Schema::dropIfExists('supplier_catalog_items');
    }
};
