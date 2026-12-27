<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEC27_TRIP_NOTES = 'Dec 27 Albay delivery (Jason Oraa)';

    public function up(): void
    {
        foreach (['deliveries', 'orders', 'order_items', 'delivery_order_items', 'plants'] as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        if (! Schema::hasColumn('order_items', 'is_freebie')) {
            return;
        }

        if (! DB::table('deliveries')->exists() || ! DB::table('plants')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $delivery = DB::table('deliveries')
                ->where('delivery_date', '2026-12-27')
                ->where('notes', self::DEC27_TRIP_NOTES)
                ->first();

            if ($delivery === null) {
                return;
            }

            $order = DB::table('orders')
                ->where('delivery_id', $delivery->id)
                ->orderBy('id')
                ->first();

            if ($order === null) {
                return;
            }

            $norm = static fn (?string $v): string => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)) ?? '');

            $paminta = null;
            foreach (DB::table('plants')->get() as $plant) {
                if ($norm($plant->name) === 'paminta') {
                    $paminta = $plant;
                    break;
                }
            }

            if ($paminta === null) {
                return;
            }

            $alreadyAdded = DB::table('order_items')
                ->where('order_id', $order->id)
                ->where('plant_id', $paminta->id)
                ->exists();

            if ($alreadyAdded) {
                return;
            }

            $now = now()->toDateTimeString();
            $pamintaCost = round((float) ($paminta->cost_price ?? 60.00), 2);
            $pamintaPrice = 100.00;
            $pamintaQty = 5;

            $orderItemId = (int) DB::table('order_items')->insertGetId([
                'order_id' => $order->id,
                'plant_id' => (int) $paminta->id,
                'quantity' => $pamintaQty,
                'delivered_quantity' => $pamintaQty,
                'stock_deducted_qty' => 0,
                'unit_price' => $pamintaPrice,
                'item_discount' => 0.00,
                'is_freebie' => false,
                'cost_price' => $pamintaCost,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('delivery_order_items')->insert([
                'delivery_id' => $delivery->id,
                'order_id' => $order->id,
                'order_item_id' => $orderItemId,
                'plant_id' => (int) $paminta->id,
                'quantity' => $pamintaQty,
                'unit_price' => $pamintaPrice,
                'cost_price' => $pamintaCost,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $items = DB::table('order_items')->where('order_id', $order->id)->get();
            $gross = 0.0;
            $cost = 0.0;

            foreach ($items as $item) {
                $qty = (int) $item->quantity;
                $gross += (float) ($item->unit_price ?? 0.0) * $qty;
                $cost += (float) ($item->cost_price ?? 0.0) * $qty;
            }

            $discount = (float) ($order->order_discount ?? 0.0);
            $shipping = max(0.0, (float) ($order->shipping_fee ?? 0.0));
            $netTotal = max(0.0, $gross - $discount) + $shipping;
            $profit = max(0.0, $netTotal - $cost);

            $commRate = $order->commission_rate !== null ? (float) $order->commission_rate : 0.10;
            $commissionAmount = $order->personnel_id ? round($profit * $commRate, 2) : 0.00;
            $secCommRate = $order->secondary_personnel_id ? (float) ($order->secondary_commission_rate ?? 0.0) : 0.0;
            $secCommissionAmount = $order->secondary_personnel_id ? round($profit * $secCommRate, 2) : 0.00;

            DB::table('orders')
                ->where('id', $order->id)
                ->update([
                    'commission_amount' => $commissionAmount,
                    'secondary_commission_amount' => $secCommissionAmount,
                    'updated_at' => $now,
                ]);
        });
    }

    public function down(): void
    {
        // Data migration — intentionally left non-destructive.
    }
};
