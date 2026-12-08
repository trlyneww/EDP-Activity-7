<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150)->unique();
            $table->string('contact_no', 60)->nullable();
            $table->string('location', 200)->nullable();
            $table->string('status', 20)->default('active')->index();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('supplier_plant_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_id')->constrained('suppliers')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('plants')->cascadeOnDelete();
            $table->decimal('unit_price', 12, 2);
            $table->timestamps();
            $table->unique(['supplier_id', 'plant_id']);
        });

        Schema::create('delivery_sourcing_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_id')->constrained('deliveries')->cascadeOnDelete();
            $table->foreignId('plant_id')->constrained('plants')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_cost', 12, 2);
            $table->decimal('line_total', 12, 2);
            $table->string('notes', 255)->nullable();
            $table->timestamps();
            $table->index(['delivery_id', 'plant_id']);
        });

        Schema::table('restocks', function (Blueprint $table) {
            $table->foreignId('supplier_id')
                ->nullable()
                ->after('restocked_at')
                ->constrained('suppliers')
                ->nullOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('stock_deducted')->default(false)->after('status');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedInteger('stock_deducted_qty')->default(0)->after('quantity');
        });

        // Pre-existing orders deducted stock at creation time.
        DB::table('orders')->update(['stock_deducted' => true]);
        DB::statement('UPDATE order_items SET stock_deducted_qty = quantity');
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('stock_deducted_qty');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('stock_deducted');
        });

        Schema::table('restocks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_id');
        });

        Schema::dropIfExists('delivery_sourcing_items');
        Schema::dropIfExists('supplier_plant_prices');
        Schema::dropIfExists('suppliers');
    }
};
