<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEC26_TRIP_NOTES = 'Dec 26 Camarines Sur delivery (Nabua, Buhi, Naga, Pasacao)';

    /** @var array<string, float> */
    private const UPDATED_PRICES = [
        'avocado cardinal' => 300.00,
        'chico' => 200.00,
        'chico xl' => 350.00,
        'eviarc langka' => 350.00,
        'king mango' => 350.00,
    ];

    public function up(): void
    {
        $requiredTables = [
            'deliveries',
            'orders',
            'order_items',
            'delivery_order_items',
            'delivery_sourcing_items',
            'plants',
            'suppliers',
        ];

        foreach ($requiredTables as $table) {
            if (! Schema::hasTable($table)) {
                return;
            }
        }

        if (! DB::table('deliveries')->exists() || ! DB::table('plants')->exists()) {
            return;
        }

        DB::transaction(function (): void {
            $delivery = DB::table('deliveries')
                ->where('delivery_date', '2026-12-26')
                ->where('notes', self::DEC26_TRIP_NOTES)
                ->first();

            if ($delivery === null) {
                return;
            }

            $now = now()->toDateTimeString();
            $norm = static fn (?string $v): string => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)) ?? '');

            $plantNormById = [];
            $rambutanId = null;
            foreach (DB::table('plants')->select(['id', 'name'])->get() as $plant) {
                $pNorm = $norm($plant->name);
                $plantNormById[(int) $plant->id] = $pNorm;
                if ($pNorm === 'rambutan') {
                    $rambutanId = (int) $plant->id;
                }
            }

            $tripItems = DB::table('delivery_order_items')
                ->where('delivery_id', $delivery->id)
                ->get();

            $affectedOrderIds = [];
            foreach ($tripItems as $di) {
                $affectedOrderIds[(int) $di->order_id] = true;
                $pNorm = $plantNormById[(int) $di->plant_id] ?? '';

                if (array_key_exists($pNorm, self::UPDATED_PRICES)) {
                    $targetPrice = self::UPDATED_PRICES[$pNorm];

                    DB::table('delivery_order_items')
                        ->where('id', $di->id)
                        ->update([
                            'unit_price' => $targetPrice,
                            'updated_at' => $now,
                        ]);

                    DB::table('order_items')
                        ->where('id', $di->order_item_id)
                        ->update([
                            'unit_price' => $targetPrice,
                            'item_discount' => 0.00,
                            'updated_at' => $now,
                        ]);
                }
            }

            // Reassign Rambutan sourcing (3 pcs @ ₱100) from Mama to Ate BB
            if ($rambutanId !== null) {
                $mamaId = null;
                $ateBbId = null;

                foreach (DB::table('suppliers')->select(['id', 'name'])->get() as $supplier) {
                    $sNorm = $norm($supplier->name);
                    if ($sNorm === 'mama') {
                        $mamaId = (int) $supplier->id;
                    } elseif ($sNorm === 'ate bb') {
                        $ateBbId = (int) $supplier->id;
                    }
                }

                if ($ateBbId === null) {
                    $ateBbId = (int) DB::table('suppliers')->insertGetId([
                        'name' => 'Ate BB',
                        'status' => 'active',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }

                if ($mamaId !== null) {
                    $mamaRambutanRows = DB::table('delivery_sourcing_items')
                        ->where('delivery_id', $delivery->id)
                        ->where('plant_id', $rambutanId)
                        ->where('supplier_id', $mamaId)
                        ->get();

                    foreach ($mamaRambutanRows as $row) {
                        $qty = (int) $row->quantity;
                        DB::table('delivery_sourcing_items')
                            ->where('id', $row->id)
                            ->update([
                                'supplier_id' => $ateBbId,
                                'unit_cost' => 100.00,
                                'line_total' => round($qty * 100.00, 2),
                                'updated_at' => $now,
                            ]);
                    }
                }
            }

            // Recalculate commissions on every order in this trip
            foreach (array_keys($affectedOrderIds) as $orderId) {
                $order = DB::table('orders')->where('id', $orderId)->first();
                if ($order === null) {
                    continue;
                }

                $items = DB::table('order_items')->where('order_id', $orderId)->get();
                $fullGross = 0.0;
                $deliveredGross = 0.0;
                $deliveredCost = 0.0;

                foreach ($items as $item) {
                    $orderedQty = (int) $item->quantity;
                    $deliveredQty = (int) ($item->delivered_quantity ?? $orderedQty);
                    $unitPrice = (float) ($item->unit_price ?? 0.0);
                    $unitCost = (float) ($item->cost_price ?? 0.0);

                    $fullGross += $unitPrice * $orderedQty;
                    $deliveredGross += $unitPrice * $deliveredQty;
                    $deliveredCost += $unitCost * $deliveredQty;
                }

                $orderDiscount = (float) ($order->order_discount ?? 0.0);
                $shippingFee = max(0.0, (float) ($order->shipping_fee ?? 0.0));
                $appliedDiscount = $fullGross > 0 ? $orderDiscount * ($deliveredGross / $fullGross) : 0.0;
                $appliedShipping = $fullGross > 0 ? $shippingFee * ($deliveredGross / $fullGross) : 0.0;
                $netTotal = max(0.0, $deliveredGross - $appliedDiscount) + $appliedShipping;
                $profit = max(0.0, $netTotal - $deliveredCost);

                $commRate = $order->commission_rate !== null ? (float) $order->commission_rate : 0.10;
                $commissionAmount = $order->personnel_id ? round($profit * $commRate, 2) : 0.00;
                $secCommRate = $order->secondary_personnel_id ? (float) ($order->secondary_commission_rate ?? 0.0) : 0.0;
                $secCommissionAmount = $order->secondary_personnel_id ? round($profit * $secCommRate, 2) : 0.00;

                DB::table('orders')
                    ->where('id', $orderId)
                    ->update([
                        'commission_amount' => $commissionAmount,
                        'secondary_commission_amount' => $secCommissionAmount,
                        'updated_at' => $now,
                    ]);
            }
        });
    }

    public function down(): void
    {
        // Data migration — intentionally left non-destructive.
    }
};
