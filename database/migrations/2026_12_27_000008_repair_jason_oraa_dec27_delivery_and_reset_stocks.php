<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEC27_TRIP_NOTES = 'Dec 27 Albay delivery (Jason Oraa)';

    private const RECONCILED_LOT_LABEL = 'Physical Count (Dec 27 - Reconciled)';

    /** @var array<string, int> */
    private const PHYSICAL_COUNT_DEC27 = [
        'Calamansi XL Fruiting' => 61,
        'Grafted Pili XL' => 16,
        'Grafted Pili' => 49,
        'Chico XL' => 16,
        'Kasoy XL' => 10,
        'Macopa XL' => 5,
        'Pomegranate' => 3,
        'Ponkan' => 5,
        'Kiat-kiat XL' => 3,
        'Red Guava' => 17,
        'Giant Duhat' => 5,
        'Atis' => 1,
        'Sampalok' => 7,
        'Dalandan' => 6,
        'Pomelo Davao' => 2,
        'Guapple' => 4,
        'Guimaras Mango XL' => 4,
        'Guimaras Mango' => 2,
        'Lanzones' => 18,
        'Kamias' => 4,
        'Madre de Agua Rooted' => 9,
        'Durian' => 9,
        'Latexless Langka' => 1,
        'Paminta' => 8,
        'Bangkok Santol XL' => 3,
    ];

    public function up(): void
    {
        $requiredTables = [
            'deliveries',
            'orders',
            'order_items',
            'delivery_order_items',
            'delivery_sourcing_items',
            'order_item_lot_allocations',
            'plants',
            'customers',
            'suppliers',
            'personnel',
            'inventory_stock_lots',
        ];

        foreach ($requiredTables as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        if (! Schema::hasColumn('order_items', 'is_freebie')) {
            return;
        }

        if (! DB::table('plants')->exists() || ! DB::table('customers')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $now = now()->toDateTimeString();
            $norm = static fn (?string $v): string => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)) ?? '');

            // Build plant lookup
            $plantsByNorm = [];
            foreach (DB::table('plants')->get() as $plant) {
                $plantsByNorm[$norm($plant->name)] = $plant;
            }

            // Locate Jason Oraa customer
            $jasonId = null;
            foreach (DB::table('customers')->select(['id', 'first_name', 'last_name', 'fb_name'])->get() as $customer) {
                $fullName = $norm(trim(($customer->first_name ?? '').' '.($customer->last_name ?? '')));
                $fbName = $norm($customer->fb_name ?? '');
                if ($fullName === 'jason oraa' || $fbName === 'jason oraa') {
                    $jasonId = (int) $customer->id;
                    break;
                }
            }

            $calamansiXl = $plantsByNorm[$norm('Calamansi XL Fruiting')] ?? null;
            $rambutan = $plantsByNorm[$norm('Rambutan')] ?? null;
            $paminta = $plantsByNorm[$norm('Paminta')] ?? null;

            // -----------------------------------------------------------------
            // Part 1: Repair Jason Oraa Dec 27 Delivery, Order, Items & Sourcing
            // -----------------------------------------------------------------
            if ($jasonId !== null && $calamansiXl !== null && $rambutan !== null && $paminta !== null) {
                // Ensure Alexi's Plant Nursery supplier exists
                $alexiSupplierId = null;
                foreach (DB::table('suppliers')->select(['id', 'name'])->get() as $supplier) {
                    if ($norm($supplier->name) === $norm("Alexi's Plant Nursery")) {
                        $alexiSupplierId = (int) $supplier->id;
                        break;
                    }
                }
                if ($alexiSupplierId === null) {
                    $alexiSupplierId = (int) DB::table('suppliers')->insertGetId([
                        'name' => "Alexi's Plant Nursery",
                        'status' => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                // Locate CJ Tuazon
                $cjId = null;
                foreach (DB::table('personnel')->select(['id', 'first_name', 'last_name'])->get() as $person) {
                    if ($norm(trim(($person->first_name ?? '').' '.($person->last_name ?? ''))) === 'cj tuazon') {
                        $cjId = (int) $person->id;
                        break;
                    }
                }

                // Find all Dec 27 deliveries (never touch unrelated trips)
                $dec27DeliveryIds = DB::table('deliveries')
                    ->where('delivery_date', '2026-12-27')
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $doiOrderIdsOnDec27 = $dec27DeliveryIds !== []
                    ? DB::table('delivery_order_items')
                        ->whereIn('delivery_id', $dec27DeliveryIds)
                        ->pluck('order_id')
                        ->map(fn ($id) => (int) $id)
                        ->all()
                    : [];

                // Find all Dec 26/27 orders for Jason Oraa (leaves legacy 2026-09-24 order untouched)
                $jasonOrders = DB::table('orders')
                    ->where('customer_id', $jasonId)
                    ->where(function ($query) use ($dec27DeliveryIds, $doiOrderIdsOnDec27): void {
                        $query->where('ordered_at', '>=', '2026-12-26')
                            ->orWhere('delivered_at', '>=', '2026-12-26');

                        if ($dec27DeliveryIds !== []) {
                            $query->orWhereIn('delivery_id', $dec27DeliveryIds);
                        }
                        if ($doiOrderIdsOnDec27 !== []) {
                            $query->orWhereIn('id', $doiOrderIdsOnDec27);
                        }
                    })
                    ->orderBy('id')
                    ->get();

                $primaryOrder = $jasonOrders->firstWhere('status', '!=', 'cancelled') ?? $jasonOrders->first();
                $primaryOrderId = $primaryOrder !== null ? (int) $primaryOrder->id : null;

                // Gather linked delivery IDs from Jason's Dec 27 orders
                $linkedDeliveryIds = [];
                foreach ($jasonOrders as $o) {
                    if ($o->delivery_id !== null) {
                        $linkedDeliveryIds[] = (int) $o->delivery_id;
                    }
                }
                if ($jasonOrders->isNotEmpty()) {
                    $doiDelivIds = DB::table('delivery_order_items')
                        ->whereIn('order_id', $jasonOrders->pluck('id')->all())
                        ->pluck('delivery_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                    $linkedDeliveryIds = array_merge($linkedDeliveryIds, $doiDelivIds);
                }

                $candidateDeliveryIds = array_values(array_unique(array_merge($dec27DeliveryIds, $linkedDeliveryIds)));

                // Keep only deliveries on 2026-12-27 that match Jason's trip and have NO other customers' orders
                $jasonOnlyDeliveries = [];
                if ($candidateDeliveryIds !== []) {
                    $jasonOrderIdList = $jasonOrders->pluck('id')->map(fn ($id) => (int) $id)->all();

                    foreach (DB::table('deliveries')->whereIn('id', $candidateDeliveryIds)->orderBy('id')->get() as $deliv) {
                        if ($deliv->delivery_date !== '2026-12-27') {
                            continue;
                        }

                        $matchesTrip = $deliv->notes === self::DEC27_TRIP_NOTES
                            || $norm($deliv->area) === 'albay'
                            || in_array((int) $deliv->id, $linkedDeliveryIds, true);

                        if (! $matchesTrip) {
                            continue;
                        }

                        $hasOtherOrder = DB::table('orders')
                            ->where('delivery_id', $deliv->id)
                            ->when($jasonOrderIdList !== [], fn ($q) => $q->whereNotIn('id', $jasonOrderIdList))
                            ->exists();

                        $hasOtherDoiOrder = DB::table('delivery_order_items')
                            ->where('delivery_id', $deliv->id)
                            ->when($jasonOrderIdList !== [], fn ($q) => $q->whereNotIn('order_id', $jasonOrderIdList))
                            ->exists();

                        if (! $hasOtherOrder && ! $hasOtherDoiOrder) {
                            $jasonOnlyDeliveries[] = $deliv;
                        }
                    }
                }

                // Pick canonical Dec 27 delivery (prefer matching notes, then non-cancelled)
                $dec27Delivery = null;
                foreach ($jasonOnlyDeliveries as $deliv) {
                    if ($deliv->notes === self::DEC27_TRIP_NOTES) {
                        $dec27Delivery = $deliv;
                        break;
                    }
                }
                if ($dec27Delivery === null) {
                    foreach ($jasonOnlyDeliveries as $deliv) {
                        if ($deliv->status !== 'cancelled') {
                            $dec27Delivery = $deliv;
                            break;
                        }
                    }
                }
                if ($dec27Delivery === null && $jasonOnlyDeliveries !== []) {
                    $dec27Delivery = $jasonOnlyDeliveries[0];
                }

                if ($dec27Delivery === null) {
                    $dec27DeliveryId = (int) DB::table('deliveries')->insertGetId([
                        'delivery_date' => '2026-12-27',
                        'area' => 'Albay',
                        'personnel_id' => null,
                        'driver_fee' => 0.00,
                        'other_expenses' => 0.00,
                        'status' => 'completed',
                        'notes' => self::DEC27_TRIP_NOTES,
                        'completed_at' => '2026-12-27 18:00:00',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $dec27DeliveryId = (int) $dec27Delivery->id;
                    DB::table('deliveries')
                        ->where('id', $dec27DeliveryId)
                        ->update([
                            'delivery_date' => '2026-12-27',
                            'area' => 'Albay',
                            'personnel_id' => null,
                            'driver_fee' => 0.00,
                            'other_expenses' => 0.00,
                            'status' => 'completed',
                            'notes' => self::DEC27_TRIP_NOTES,
                            'completed_at' => '2026-12-27 18:00:00',
                            'updated_at' => $now,
                        ]);

                    // Remove any duplicate Jason-only Dec 27 deliveries
                    foreach ($jasonOnlyDeliveries as $extraDeliv) {
                        if ((int) $extraDeliv->id === $dec27DeliveryId) {
                            continue;
                        }
                        DB::table('orders')
                            ->where('delivery_id', $extraDeliv->id)
                            ->update(['delivery_id' => null, 'updated_at' => $now]);
                        DB::table('delivery_order_items')->where('delivery_id', $extraDeliv->id)->delete();
                        DB::table('delivery_sourcing_items')->where('delivery_id', $extraDeliv->id)->delete();
                        DB::table('deliveries')->where('id', $extraDeliv->id)->delete();
                    }
                }

                // Remove any extra duplicate Dec 27 orders for Jason Oraa
                foreach ($jasonOrders as $extraOrder) {
                    if ($primaryOrderId !== null && (int) $extraOrder->id === $primaryOrderId) {
                        continue;
                    }
                    $extraItemIds = DB::table('order_items')
                        ->where('order_id', $extraOrder->id)
                        ->pluck('id')
                        ->all();
                    if ($extraItemIds !== []) {
                        DB::table('order_item_lot_allocations')->whereIn('order_item_id', $extraItemIds)->delete();
                    }
                    DB::table('delivery_order_items')->where('order_id', $extraOrder->id)->delete();
                    DB::table('order_items')->where('order_id', $extraOrder->id)->delete();
                    DB::table('orders')->where('id', $extraOrder->id)->delete();
                }

                $calamansiXlCost = round((float) ($calamansiXl->cost_price ?? 75.00), 2);
                $rambutanCost = 90.00;
                $pamintaCost = round((float) ($paminta->cost_price ?? 60.00), 2);

                $gross = (30 * 200.00) + (23 * 200.00) + (5 * 100.00);
                $totalCost = (31 * $calamansiXlCost) + (23 * $rambutanCost) + (5 * $pamintaCost);
                $profit = max(0.0, $gross - $totalCost);
                $commissionAmount = $cjId !== null ? round($profit * 0.10, 2) : 0.00;

                if ($primaryOrderId === null) {
                    $jasonOrderId = (int) DB::table('orders')->insertGetId([
                        'customer_id' => $jasonId,
                        'delivery_id' => $dec27DeliveryId,
                        'personnel_id' => $cjId,
                        'secondary_personnel_id' => null,
                        'ordered_at' => '2026-12-27',
                        'delivered_at' => '2026-12-27',
                        'status' => 'delivered',
                        'stock_deducted' => true,
                        'order_discount' => 0.00,
                        'shipping_fee' => 0.00,
                        'price_type' => 'retail',
                        'commission_rate' => 0.10,
                        'commission_amount' => $commissionAmount,
                        'secondary_commission_rate' => 0.00,
                        'secondary_commission_amount' => 0.00,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    $jasonOrderId = $primaryOrderId;
                    DB::table('orders')
                        ->where('id', $jasonOrderId)
                        ->update([
                            'customer_id' => $jasonId,
                            'delivery_id' => $dec27DeliveryId,
                            'personnel_id' => $cjId,
                            'secondary_personnel_id' => null,
                            'ordered_at' => '2026-12-27',
                            'delivered_at' => '2026-12-27',
                            'status' => 'delivered',
                            'stock_deducted' => true,
                            'order_discount' => 0.00,
                            'shipping_fee' => 0.00,
                            'price_type' => 'retail',
                            'commission_rate' => 0.10,
                            'commission_amount' => $commissionAmount,
                            'secondary_commission_rate' => 0.00,
                            'secondary_commission_amount' => 0.00,
                            'updated_at' => $now,
                        ]);
                }

                // Rebuild exact order_items, delivery_order_items, and delivery_sourcing_items
                $existingItemIds = DB::table('order_items')
                    ->where('order_id', $jasonOrderId)
                    ->pluck('id')
                    ->all();
                if ($existingItemIds !== []) {
                    DB::table('order_item_lot_allocations')->whereIn('order_item_id', $existingItemIds)->delete();
                }

                DB::table('delivery_order_items')
                    ->where('delivery_id', $dec27DeliveryId)
                    ->orWhere('order_id', $jasonOrderId)
                    ->delete();
                DB::table('order_items')->where('order_id', $jasonOrderId)->delete();
                DB::table('delivery_sourcing_items')->where('delivery_id', $dec27DeliveryId)->delete();

                $lines = [
                    [
                        'plant_id' => (int) $calamansiXl->id,
                        'quantity' => 30,
                        'unit_price' => 200.00,
                        'is_freebie' => false,
                        'cost_price' => $calamansiXlCost,
                    ],
                    [
                        'plant_id' => (int) $calamansiXl->id,
                        'quantity' => 1,
                        'unit_price' => 0.00,
                        'is_freebie' => true,
                        'cost_price' => $calamansiXlCost,
                    ],
                    [
                        'plant_id' => (int) $rambutan->id,
                        'quantity' => 23,
                        'unit_price' => 200.00,
                        'is_freebie' => false,
                        'cost_price' => $rambutanCost,
                    ],
                    [
                        'plant_id' => (int) $paminta->id,
                        'quantity' => 5,
                        'unit_price' => 100.00,
                        'is_freebie' => false,
                        'cost_price' => $pamintaCost,
                    ],
                ];

                foreach ($lines as $line) {
                    $orderItemId = (int) DB::table('order_items')->insertGetId([
                        'order_id' => $jasonOrderId,
                        'plant_id' => $line['plant_id'],
                        'quantity' => $line['quantity'],
                        'delivered_quantity' => $line['quantity'],
                        'stock_deducted_qty' => 0,
                        'unit_price' => $line['unit_price'],
                        'item_discount' => 0.00,
                        'is_freebie' => $line['is_freebie'],
                        'cost_price' => $line['cost_price'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('delivery_order_items')->insert([
                        'delivery_id' => $dec27DeliveryId,
                        'order_id' => $jasonOrderId,
                        'order_item_id' => $orderItemId,
                        'plant_id' => $line['plant_id'],
                        'quantity' => $line['quantity'],
                        'unit_price' => $line['unit_price'],
                        'cost_price' => $line['cost_price'],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                DB::table('delivery_sourcing_items')->insert([
                    'delivery_id' => $dec27DeliveryId,
                    'plant_id' => (int) $rambutan->id,
                    'supplier_id' => $alexiSupplierId,
                    'quantity' => 23,
                    'unit_cost' => $rambutanCost,
                    'line_total' => round(23 * $rambutanCost, 2),
                    'notes' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            // -----------------------------------------------------------------
            // Part 2: Reset All Plant Stocks & Active FIFO Lots to Dec 27 Count
            // -----------------------------------------------------------------
            DB::table('inventory_stock_lots')->update([
                'remaining_qty' => 0,
                'updated_at' => $now,
            ]);

            DB::table('plants')->update([
                'stock_quantity' => 0,
                'updated_at' => $now,
            ]);

            foreach (self::PHYSICAL_COUNT_DEC27 as $plantName => $qty) {
                $plant = $plantsByNorm[$norm($plantName)] ?? null;
                if ($plant === null) {
                    continue;
                }

                $unitCost = round((float) ($plant->cost_price ?? 0.0), 2);

                DB::table('plants')
                    ->where('id', $plant->id)
                    ->update([
                        'stock_quantity' => $qty,
                        'updated_at' => $now,
                    ]);

                $existingLot = DB::table('inventory_stock_lots')
                    ->where('plant_id', $plant->id)
                    ->where('source_label', self::RECONCILED_LOT_LABEL)
                    ->first();

                if ($existingLot !== null) {
                    DB::table('inventory_stock_lots')
                        ->where('id', $existingLot->id)
                        ->update([
                            'initial_qty' => $qty,
                            'remaining_qty' => $qty,
                            'unit_cost' => $unitCost,
                            'received_at' => '2026-12-27',
                            'updated_at' => $now,
                        ]);
                } else {
                    DB::table('inventory_stock_lots')->insert([
                        'plant_id' => (int) $plant->id,
                        'supplier_id' => null,
                        'restock_item_id' => null,
                        'source_label' => self::RECONCILED_LOT_LABEL,
                        'received_at' => '2026-12-27',
                        'initial_qty' => $qty,
                        'remaining_qty' => $qty,
                        'unit_cost' => $unitCost,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        // Data migration — intentionally left non-destructive.
    }
};
