<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table): void {
            $table->unsignedInteger('delivered_quantity')->default(0)->after('quantity');
        });

        Schema::create('delivery_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_id')
                ->constrained('deliveries')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->foreignId('order_id')
                ->constrained('orders')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->foreignId('order_item_id')
                ->constrained('order_items')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->foreignId('plant_id')
                ->constrained('plants')
                ->cascadeOnDelete()
                ->cascadeOnUpdate();
            $table->unsignedInteger('quantity');
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->timestamps();

            $table->index(['delivery_id', 'order_id']);
        });

        // Backfill existing fully delivered orders
        $deliveredOrderIds = DB::table('orders')
            ->where('status', 'delivered')
            ->pluck('id');

        if ($deliveredOrderIds->isNotEmpty()) {
            DB::table('order_items')
                ->whereIn('order_id', $deliveredOrderIds)
                ->update(['delivered_quantity' => DB::raw('quantity')]);
        }

        // Backfill delivery_order_items for any existing completed delivery trips
        $completedDeliveries = DB::table('deliveries')
            ->where('status', 'completed')
            ->pluck('id');

        if ($completedDeliveries->isNotEmpty()) {
            $rows = DB::table('order_items')
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->leftJoin('plants', 'plants.id', '=', 'order_items.plant_id')
                ->whereIn('orders.delivery_id', $completedDeliveries)
                ->select([
                    'orders.delivery_id',
                    'order_items.order_id',
                    'order_items.id as order_item_id',
                    'order_items.plant_id',
                    'order_items.quantity',
                    DB::raw('COALESCE(order_items.unit_price, plants.price, 0) as unit_price'),
                    DB::raw('COALESCE(order_items.cost_price, plants.cost_price) as cost_price'),
                ])
                ->get();

            $now = now()->toDateTimeString();
            $inserts = [];
            foreach ($rows as $row) {
                $inserts[] = [
                    'delivery_id' => $row->delivery_id,
                    'order_id' => $row->order_id,
                    'order_item_id' => $row->order_item_id,
                    'plant_id' => $row->plant_id,
                    'quantity' => (int) $row->quantity,
                    'unit_price' => (float) $row->unit_price,
                    'cost_price' => $row->cost_price !== null ? (float) $row->cost_price : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($inserts !== []) {
                DB::table('delivery_order_items')->insert($inserts);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_order_items');

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('delivered_quantity');
        });
    }
};
