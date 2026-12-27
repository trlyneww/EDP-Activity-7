<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEC26_TRIP_NOTES = 'Dec 26 Camarines Sur delivery (Nabua, Buhi, Naga, Pasacao)';

    private const DEC27_TRIP_NOTES = 'Dec 27 Albay delivery (Jason Oraa)';

    private const DEC27_LOT_LABEL = 'Physical Count (Dec 27)';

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
            'plants',
            'customers',
            'orders',
            'order_items',
            'deliveries',
            'delivery_order_items',
            'delivery_sourcing_items',
            'expenses',
            'expense_categories',
            'inventory_stock_lots',
            'suppliers',
            'personnel',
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

            $plants = DB::table('plants')->get();
            $plantsByNorm = [];
            $plantsById = [];
            foreach ($plants as $plant) {
                $plantsByNorm[$norm($plant->name)] = $plant;
                $plantsById[(int) $plant->id] = $plant;
            }

            $findPlant = static fn (string $name): ?object => $plantsByNorm[$norm($name)] ?? null;

            $ensureSupplier = static function (string $name) use ($norm, $now): int {
                $target = $norm($name);
                foreach (DB::table('suppliers')->select(['id', 'name'])->get() as $row) {
                    if ($norm($row->name) === $target) {
                        return (int) $row->id;
                    }
                }

                return (int) DB::table('suppliers')->insertGetId([
                    'name' => $name,
                    'status' => 'active',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            };

            $findPersonnelId = static function (string $fullName) use ($norm): ?int {
                $target = $norm($fullName);
                foreach (DB::table('personnel')->select(['id', 'first_name', 'last_name'])->get() as $row) {
                    $name = $norm(trim(($row->first_name ?? '').' '.($row->last_name ?? '')));
                    if ($name === $target) {
                        return (int) $row->id;
                    }
                }

                return null;
            };

            $ensureExpenseCategory = static function (string $name) use ($norm, $now): int {
                $target = $norm($name);
                foreach (DB::table('expense_categories')->select(['id', 'name'])->get() as $row) {
                    if ($norm($row->name) === $target) {
                        return (int) $row->id;
                    }
                }

                return (int) DB::table('expense_categories')->insertGetId([
                    'name' => $name,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            };

            $findCustomerIds = static function (array $aliases) use ($norm): array {
                $targets = array_flip(array_map($norm, $aliases));
                $ids = [];
                foreach (DB::table('customers')->select(['id', 'first_name', 'last_name', 'fb_name'])->get() as $row) {
                    $fullName = $norm(trim(($row->first_name ?? '').' '.($row->last_name ?? '')));
                    $fbName = $norm($row->fb_name ?? '');
                    if (isset($targets[$fullName]) || ($fbName !== '' && isset($targets[$fbName]))) {
                        $ids[] = (int) $row->id;
                    }
                }

                return $ids;
            };

            $findPendingOrderForCustomer = static function (array $customerIds, ?string $preferredStatus = null): ?object {
                if ($customerIds === []) {
                    return null;
                }

                $orders = DB::table('orders')
                    ->whereIn('customer_id', $customerIds)
                    ->whereNotIn('status', ['delivered', 'cancelled'])
                    ->orderByDesc('id')
                    ->get();

                $best = null;
                foreach ($orders as $order) {
                    $hasItems = DB::table('order_items')->where('order_id', $order->id)->exists();
                    if (! $hasItems) {
                        continue;
                    }
                    if ($preferredStatus !== null && $order->status === $preferredStatus) {
                        return $order;
                    }
                    if ($best === null) {
                        $best = $order;
                    }
                }

                return $best;
            };

            $adminUserId = DB::table('users')->orderBy('id')->value('id');
            $kuyaOrgoId = $findPersonnelId('Kuya Orgo');
            $cjId = $findPersonnelId('CJ Tuazon');
            $blanidelId = $findPersonnelId('Blanidel Tuazon');

            // -----------------------------------------------------------------
            // Part A: Dec 26 Camarines Sur Delivery Trip
            // -----------------------------------------------------------------
            $dec26Exists = DB::table('deliveries')
                ->where('delivery_date', '2026-12-26')
                ->where('notes', self::DEC26_TRIP_NOTES)
                ->exists();

            if (! $dec26Exists) {
                $dec26Specs = [
                    [
                        'aliases' => ['Dekx Nolyab', 'Dekx Balyon'],
                        'partial_by_plant' => null,
                    ],
                    [
                        'aliases' => ['Gerry Abaluna'],
                        'partial_by_plant' => [
                            $norm('Avocado Cardinal') => 2,
                            $norm('Apple Mango') => 6,
                            $norm('Eviarc Langka') => 2,
                            $norm('Avocado Seedless XL') => 0,
                            $norm('King Mango') => 1,
                        ],
                    ],
                    [
                        'aliases' => ['Papachit Celorico'],
                        'partial_by_plant' => null,
                    ],
                    [
                        'aliases' => ['Magnolia Alice Carr'],
                        'partial_by_plant' => null,
                    ],
                    [
                        'aliases' => ['Er Ks'],
                        'partial_by_plant' => null,
                    ],
                ];

                $selectedOrders = [];
                foreach ($dec26Specs as $spec) {
                    $cIds = $findCustomerIds($spec['aliases']);
                    $order = $findPendingOrderForCustomer($cIds, 'waiting_delivery');
                    if ($order !== null) {
                        $selectedOrders[] = [
                            'order' => $order,
                            'partial_by_plant' => $spec['partial_by_plant'],
                        ];
                    }
                }

                if ($selectedOrders !== []) {
                    $dec26DeliveryId = (int) DB::table('deliveries')->insertGetId([
                        'delivery_date' => '2026-12-26',
                        'area' => 'Camarines Sur',
                        'personnel_id' => $kuyaOrgoId,
                        'driver_fee' => 1200.00,
                        'other_expenses' => 3863.00,
                        'status' => 'completed',
                        'notes' => self::DEC26_TRIP_NOTES,
                        'completed_at' => '2026-12-26 18:00:00',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $fuelCatId = $ensureExpenseCategory('Fuel / Gas');
                    $mealsCatId = $ensureExpenseCategory('Meals');
                    $vehicleCatId = $ensureExpenseCategory('Vehicle / Repair');
                    $helperCatId = $ensureExpenseCategory('Helper / Labor');

                    $expenseRows = [
                        ['cat' => $fuelCatId, 'amount' => 399.00, 'desc' => 'Gas'],
                        ['cat' => $mealsCatId, 'amount' => 328.00, 'desc' => 'Lunch'],
                        ['cat' => $fuelCatId, 'amount' => 1031.00, 'desc' => 'Gas'],
                        ['cat' => $mealsCatId, 'amount' => 255.00, 'desc' => 'Dinner'],
                        ['cat' => $mealsCatId, 'amount' => 50.00, 'desc' => 'Drinks'],
                        ['cat' => $vehicleCatId, 'amount' => 1000.00, 'desc' => 'Chariot'],
                        ['cat' => $helperCatId, 'amount' => 400.00, 'desc' => 'Ate Per (helper)'],
                        ['cat' => $helperCatId, 'amount' => 400.00, 'desc' => 'Ate BB (helper)'],
                    ];

                    foreach ($expenseRows as $exp) {
                        DB::table('expenses')->insert([
                            'expense_date' => '2026-12-26',
                            'expense_category_id' => $exp['cat'],
                            'delivery_id' => $dec26DeliveryId,
                            'user_id' => $adminUserId,
                            'amount' => $exp['amount'],
                            'description' => $exp['desc'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }

                    $ateBbId = $ensureSupplier('Ate BB');
                    $mamaId = $ensureSupplier('Mama');

                    $sourcingSpecs = [
                        ['supplier_id' => $ateBbId, 'plant' => 'Avocado Cardinal', 'qty' => 5, 'cost' => 160.00, 'notes' => null],
                        ['supplier_id' => $ateBbId, 'plant' => 'Apple Mango', 'qty' => 6, 'cost' => 180.00, 'notes' => null],
                        ['supplier_id' => $ateBbId, 'plant' => 'King Mango', 'qty' => 4, 'cost' => 180.00, 'notes' => null],
                        ['supplier_id' => $ateBbId, 'plant' => 'Eviarc Langka', 'qty' => 2, 'cost' => 250.00, 'notes' => null],
                        ['supplier_id' => $ateBbId, 'plant' => 'Tacunan', 'qty' => 3, 'cost' => 120.00, 'notes' => null],
                        ['supplier_id' => $ateBbId, 'plant' => 'Chico', 'qty' => 2, 'cost' => 120.00, 'notes' => null],
                        ['supplier_id' => $ateBbId, 'plant' => 'Calamansi M', 'qty' => 15, 'cost' => 50.00, 'notes' => null],
                        ['supplier_id' => $mamaId, 'plant' => 'Rambutan', 'qty' => 3, 'cost' => 100.00, 'notes' => null],
                        ['supplier_id' => $mamaId, 'plant' => 'Rooted Mulberry', 'qty' => 2, 'cost' => 50.00, 'notes' => null],
                        ['supplier_id' => $mamaId, 'plant' => 'Guyabano', 'qty' => 2, 'cost' => 5.00, 'notes' => '3 bought from Mama @ ₱5; 2 delivered'],
                        ['supplier_id' => $mamaId, 'plant' => 'Calamansi M', 'qty' => 15, 'cost' => 50.00, 'notes' => null],
                    ];

                    $sourcedQtyByPlant = [];
                    $sourcedCostByPlant = [];

                    foreach ($sourcingSpecs as $sRow) {
                        $plant = $findPlant($sRow['plant']);
                        if ($plant === null) {
                            continue;
                        }
                        $pid = (int) $plant->id;
                        $lineTotal = round($sRow['qty'] * $sRow['cost'], 2);

                        DB::table('delivery_sourcing_items')->insert([
                            'delivery_id' => $dec26DeliveryId,
                            'plant_id' => $pid,
                            'supplier_id' => $sRow['supplier_id'],
                            'quantity' => $sRow['qty'],
                            'unit_cost' => $sRow['cost'],
                            'line_total' => $lineTotal,
                            'notes' => $sRow['notes'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        $sourcedQtyByPlant[$pid] = ($sourcedQtyByPlant[$pid] ?? 0) + $sRow['qty'];
                        $sourcedCostByPlant[$pid] = round(($sourcedCostByPlant[$pid] ?? 0.0) + $lineTotal, 2);
                    }

                    // Determine per-item delivery qty and total trip qty per plant for blended costing
                    $orderItemsCache = [];
                    $qtyDeliveredByItemId = [];
                    $totalTripQtyByPlant = [];

                    foreach ($selectedOrders as $entry) {
                        $order = $entry['order'];
                        $partialMap = $entry['partial_by_plant'];
                        $items = DB::table('order_items')->where('order_id', $order->id)->orderBy('id')->get();
                        $orderItemsCache[(int) $order->id] = $items;

                        foreach ($items as $item) {
                            $pid = (int) $item->plant_id;
                            $orderedQty = (int) $item->quantity;
                            $plantNameNorm = isset($plantsById[$pid]) ? $norm($plantsById[$pid]->name) : '';

                            if (is_array($partialMap) && array_key_exists($plantNameNorm, $partialMap)) {
                                $delivQty = max(0, min($orderedQty, (int) $partialMap[$plantNameNorm]));
                            } else {
                                $delivQty = $orderedQty;
                            }

                            $qtyDeliveredByItemId[(int) $item->id] = $delivQty;
                            if ($delivQty > 0) {
                                $totalTripQtyByPlant[$pid] = ($totalTripQtyByPlant[$pid] ?? 0) + $delivQty;
                            }
                        }
                    }

                    $blendedCostByPlant = [];
                    foreach ($totalTripQtyByPlant as $pid => $totalTripQty) {
                        $ownCost = isset($plantsById[$pid]) ? (float) ($plantsById[$pid]->cost_price ?? 0.0) : 0.0;
                        $sourcedQty = min($totalTripQty, (int) ($sourcedQtyByPlant[$pid] ?? 0));
                        $sourcedCostTotal = (float) ($sourcedCostByPlant[$pid] ?? 0.0);
                        $ownQty = max(0, $totalTripQty - $sourcedQty);

                        $blendedCostByPlant[$pid] = $totalTripQty > 0
                            ? round((($ownQty * $ownCost) + $sourcedCostTotal) / $totalTripQty, 2)
                            : $ownCost;
                    }

                    foreach ($selectedOrders as $entry) {
                        $order = $entry['order'];
                        $items = $orderItemsCache[(int) $order->id];

                        $fullGross = 0.0;
                        $deliveredGross = 0.0;
                        $deliveredCost = 0.0;
                        $allFulfilled = true;

                        foreach ($items as $item) {
                            $pid = (int) $item->plant_id;
                            $orderedQty = (int) $item->quantity;
                            $delivQty = (int) ($qtyDeliveredByItemId[(int) $item->id] ?? 0);
                            $unitPrice = (float) ($item->unit_price ?? ($plantsById[$pid]->price ?? 0.0));
                            $fullGross += $unitPrice * $orderedQty;

                            if ($delivQty < $orderedQty) {
                                $allFulfilled = false;
                            }

                            if ($delivQty > 0) {
                                $unitCost = $blendedCostByPlant[$pid] ?? (float) ($item->cost_price ?? ($plantsById[$pid]->cost_price ?? 0.0));

                                DB::table('order_items')
                                    ->where('id', $item->id)
                                    ->update([
                                        'delivered_quantity' => $delivQty,
                                        'cost_price' => $unitCost,
                                        'updated_at' => $now,
                                    ]);

                                DB::table('delivery_order_items')->insert([
                                    'delivery_id' => $dec26DeliveryId,
                                    'order_id' => $order->id,
                                    'order_item_id' => $item->id,
                                    'plant_id' => $pid,
                                    'quantity' => $delivQty,
                                    'unit_price' => $unitPrice,
                                    'cost_price' => $unitCost,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ]);

                                $deliveredGross += $unitPrice * $delivQty;
                                $deliveredCost += $unitCost * $delivQty;
                            }
                        }

                        $orderDiscount = (float) ($order->order_discount ?? 0.0);
                        $shippingFee = max(0.0, (float) ($order->shipping_fee ?? 0.0));
                        $appliedDiscount = $fullGross > 0 ? $orderDiscount * ($deliveredGross / $fullGross) : 0.0;
                        $appliedShipping = $fullGross > 0 ? $shippingFee * ($deliveredGross / $fullGross) : 0.0;
                        $netTotal = max(0.0, $deliveredGross - $appliedDiscount) + $appliedShipping;
                        $profit = max(0.0, $netTotal - $deliveredCost);

                        $commRate = $order->commission_rate !== null ? (float) $order->commission_rate : 0.10;
                        $commissionAmount = $order->personnel_id ? round($profit * $commRate, 2) : 0.0;
                        $secCommRate = $order->secondary_personnel_id ? (float) ($order->secondary_commission_rate ?? 0.0) : 0.0;
                        $secCommissionAmount = $order->secondary_personnel_id ? round($profit * $secCommRate, 2) : 0.0;

                        $orderUpdates = [
                            'status' => $allFulfilled ? 'delivered' : 'partially_delivered',
                            'delivery_id' => $allFulfilled ? $dec26DeliveryId : null,
                            'delivered_at' => $allFulfilled ? '2026-12-26' : null,
                            'stock_deducted' => true,
                            'commission_amount' => $commissionAmount,
                            'secondary_commission_amount' => $secCommissionAmount,
                            'updated_at' => $now,
                        ];

                        DB::table('orders')->where('id', $order->id)->update($orderUpdates);
                    }
                }
            }

            // -----------------------------------------------------------------
            // Part B: Dec 27 Pick-up — Maureen Delustre
            // -----------------------------------------------------------------
            $maureenIds = $findCustomerIds(['Maureen Delustre']);
            $maureenAlreadyDelivered = $maureenIds !== [] && DB::table('orders')
                ->whereIn('customer_id', $maureenIds)
                ->where('status', 'delivered')
                ->where('delivered_at', '2026-12-27')
                ->exists();

            if (! $maureenAlreadyDelivered) {
                $maureenOrder = $findPendingOrderForCustomer($maureenIds, 'will_pickup');

                if ($maureenOrder !== null) {
                    $items = DB::table('order_items')->where('order_id', $maureenOrder->id)->get();
                    $fullGross = 0.0;
                    $fullCost = 0.0;

                    foreach ($items as $item) {
                        $pid = (int) $item->plant_id;
                        $qty = (int) $item->quantity;
                        $unitPrice = (float) ($item->unit_price ?? ($plantsById[$pid]->price ?? 0.0));
                        $unitCost = $item->cost_price !== null
                            ? (float) $item->cost_price
                            : (float) ($plantsById[$pid]->cost_price ?? 0.0);

                        DB::table('order_items')
                            ->where('id', $item->id)
                            ->update([
                                'delivered_quantity' => $qty,
                                'cost_price' => $unitCost,
                                'updated_at' => $now,
                            ]);

                        $fullGross += $unitPrice * $qty;
                        $fullCost += $unitCost * $qty;
                    }

                    $orderDiscount = (float) ($maureenOrder->order_discount ?? 0.0);
                    $shippingFee = max(0.0, (float) ($maureenOrder->shipping_fee ?? 0.0));
                    $netTotal = max(0.0, $fullGross - $orderDiscount) + $shippingFee;
                    $profit = max(0.0, $netTotal - $fullCost);

                    $commRate = $maureenOrder->commission_rate !== null ? (float) $maureenOrder->commission_rate : 0.10;
                    $commissionAmount = $maureenOrder->personnel_id ? round($profit * $commRate, 2) : 0.0;
                    $secCommRate = $maureenOrder->secondary_personnel_id ? (float) ($maureenOrder->secondary_commission_rate ?? 0.0) : 0.0;
                    $secCommissionAmount = $maureenOrder->secondary_personnel_id ? round($profit * $secCommRate, 2) : 0.0;

                    DB::table('orders')
                        ->where('id', $maureenOrder->id)
                        ->update([
                            'status' => 'delivered',
                            'delivered_at' => '2026-12-27',
                            'stock_deducted' => true,
                            'commission_amount' => $commissionAmount,
                            'secondary_commission_amount' => $secCommissionAmount,
                            'updated_at' => $now,
                        ]);
                } elseif ($maureenIds !== []) {
                    $maureenSpecs = [
                        ['plant' => 'Longgan', 'qty' => 1, 'price' => 300.00],
                        ['plant' => 'Pomegranate (XL)', 'qty' => 1, 'price' => 250.00],
                        ['plant' => 'Paminta', 'qty' => 1, 'price' => 80.00],
                    ];

                    $gross = 0.0;
                    $cost = 0.0;
                    $prepared = [];
                    foreach ($maureenSpecs as $spec) {
                        $plant = $findPlant($spec['plant']);
                        if ($plant === null) {
                            continue;
                        }
                        $uCost = round((float) ($plant->cost_price ?? 0.0), 2);
                        $gross += $spec['qty'] * $spec['price'];
                        $cost += $spec['qty'] * $uCost;
                        $prepared[] = [
                            'plant_id' => (int) $plant->id,
                            'qty' => $spec['qty'],
                            'unit_price' => $spec['price'],
                            'cost_price' => $uCost,
                        ];
                    }

                    if ($prepared !== []) {
                        $profit = max(0.0, $gross - $cost);
                        $orderId = (int) DB::table('orders')->insertGetId([
                            'customer_id' => $maureenIds[0],
                            'personnel_id' => $cjId,
                            'secondary_personnel_id' => $blanidelId,
                            'ordered_at' => '2026-12-27',
                            'delivered_at' => '2026-12-27',
                            'status' => 'delivered',
                            'stock_deducted' => true,
                            'order_discount' => 0.00,
                            'shipping_fee' => 0.00,
                            'price_type' => 'pickup',
                            'commission_rate' => 0.10,
                            'commission_amount' => $cjId ? round($profit * 0.10, 2) : 0.00,
                            'secondary_commission_rate' => $blanidelId ? 0.10 : 0.00,
                            'secondary_commission_amount' => $blanidelId ? round($profit * 0.10, 2) : 0.00,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);

                        foreach ($prepared as $item) {
                            DB::table('order_items')->insert([
                                'order_id' => $orderId,
                                'plant_id' => $item['plant_id'],
                                'quantity' => $item['qty'],
                                'delivered_quantity' => $item['qty'],
                                'stock_deducted_qty' => 0,
                                'unit_price' => $item['unit_price'],
                                'item_discount' => 0.00,
                                'is_freebie' => false,
                                'cost_price' => $item['cost_price'],
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
            }

            // -----------------------------------------------------------------
            // Part C: Dec 27 Pick-up — Unnamed Person 1
            // -----------------------------------------------------------------
            $unnamedIds = $findCustomerIds(['Unnamed Person 1']);
            if ($unnamedIds === []) {
                $unnamedCustomerId = (int) DB::table('customers')->insertGetId([
                    'first_name' => 'Unnamed Person 1',
                    'last_name' => '',
                    'contact_no' => 'N/A',
                    'address' => 'N/A',
                    'lead_status' => 'new',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $unnamedCustomerId = $unnamedIds[0];
            }

            $unnamedOrderExists = DB::table('orders')
                ->where('customer_id', $unnamedCustomerId)
                ->where('status', 'delivered')
                ->where('ordered_at', '2026-12-27')
                ->where('delivered_at', '2026-12-27')
                ->exists();

            if (! $unnamedOrderExists) {
                $unnamedSpecs = [
                    ['plant' => 'Pomegranate', 'qty' => 3, 'price' => 200.00],
                    ['plant' => 'Giant Duhat', 'qty' => 2, 'price' => 200.00],
                    ['plant' => 'Chico XL', 'qty' => 2, 'price' => 200.00],
                ];

                $gross = 0.0;
                $cost = 0.0;
                $prepared = [];
                foreach ($unnamedSpecs as $spec) {
                    $plant = $findPlant($spec['plant']);
                    if ($plant === null) {
                        continue;
                    }
                    $uCost = round((float) ($plant->cost_price ?? 0.0), 2);
                    $gross += $spec['qty'] * $spec['price'];
                    $cost += $spec['qty'] * $uCost;
                    $prepared[] = [
                        'plant_id' => (int) $plant->id,
                        'qty' => $spec['qty'],
                        'unit_price' => $spec['price'],
                        'cost_price' => $uCost,
                    ];
                }

                if ($prepared !== []) {
                    $profit = max(0.0, $gross - $cost);
                    $unnamedOrderId = (int) DB::table('orders')->insertGetId([
                        'customer_id' => $unnamedCustomerId,
                        'personnel_id' => $cjId,
                        'ordered_at' => '2026-12-27',
                        'delivered_at' => '2026-12-27',
                        'status' => 'delivered',
                        'stock_deducted' => true,
                        'order_discount' => 0.00,
                        'shipping_fee' => 0.00,
                        'price_type' => 'pickup',
                        'commission_rate' => 0.10,
                        'commission_amount' => $cjId ? round($profit * 0.10, 2) : 0.00,
                        'secondary_commission_rate' => 0.00,
                        'secondary_commission_amount' => 0.00,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    foreach ($prepared as $item) {
                        DB::table('order_items')->insert([
                            'order_id' => $unnamedOrderId,
                            'plant_id' => $item['plant_id'],
                            'quantity' => $item['qty'],
                            'delivered_quantity' => $item['qty'],
                            'stock_deducted_qty' => 0,
                            'unit_price' => $item['unit_price'],
                            'item_discount' => 0.00,
                            'is_freebie' => false,
                            'cost_price' => $item['cost_price'],
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }

            // -----------------------------------------------------------------
            // Part D: Dec 27 Delivery — Jason Oraa (Albay)
            // -----------------------------------------------------------------
            $jasonIds = $findCustomerIds(['Jason Oraa']);
            $dec27Exists = DB::table('deliveries')
                ->where('delivery_date', '2026-12-27')
                ->where('notes', self::DEC27_TRIP_NOTES)
                ->exists();
            $jasonOrderExists = $jasonIds !== [] && DB::table('orders')
                ->whereIn('customer_id', $jasonIds)
                ->where('status', 'delivered')
                ->where('delivered_at', '2026-12-27')
                ->exists();

            if (! $dec27Exists && ! $jasonOrderExists && $jasonIds !== []) {
                $calamansiXl = $findPlant('Calamansi XL Fruiting');
                $rambutan = $findPlant('Rambutan');

                if ($calamansiXl !== null && $rambutan !== null) {
                    $alexiSupplierId = $ensureSupplier("Alexi's Plant Nursery");
                    $calamansiXlCost = round((float) ($calamansiXl->cost_price ?? 0.0), 2);
                    $rambutanCost = 90.00;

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

                    $gross = (30 * 200.00) + (23 * 200.00);
                    $cost = (31 * $calamansiXlCost) + (23 * $rambutanCost);
                    $profit = max(0.0, $gross - $cost);

                    $jasonOrderId = (int) DB::table('orders')->insertGetId([
                        'customer_id' => $jasonIds[0],
                        'delivery_id' => $dec27DeliveryId,
                        'personnel_id' => $cjId,
                        'ordered_at' => '2026-12-27',
                        'delivered_at' => '2026-12-27',
                        'status' => 'delivered',
                        'stock_deducted' => true,
                        'order_discount' => 0.00,
                        'shipping_fee' => 0.00,
                        'price_type' => 'retail',
                        'commission_rate' => 0.10,
                        'commission_amount' => $cjId ? round($profit * 0.10, 2) : 0.00,
                        'secondary_commission_rate' => 0.00,
                        'secondary_commission_amount' => 0.00,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    $jasonLines = [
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
                    ];

                    foreach ($jasonLines as $line) {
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
            }

            // -----------------------------------------------------------------
            // Part E: Reset All Plant Stocks & FIFO Stock Lots to Dec 27 Count
            // -----------------------------------------------------------------
            $alreadyReset = DB::table('inventory_stock_lots')
                ->where('source_label', self::DEC27_LOT_LABEL)
                ->exists();

            if (! $alreadyReset) {
                DB::table('inventory_stock_lots')->update([
                    'remaining_qty' => 0,
                    'updated_at' => $now,
                ]);

                DB::table('plants')->update([
                    'stock_quantity' => 0,
                    'updated_at' => $now,
                ]);

                foreach (self::PHYSICAL_COUNT_DEC27 as $plantName => $qty) {
                    $plant = $findPlant($plantName);
                    if ($plant === null) {
                        continue;
                    }

                    DB::table('plants')
                        ->where('id', $plant->id)
                        ->update([
                            'stock_quantity' => $qty,
                            'updated_at' => $now,
                        ]);

                    DB::table('inventory_stock_lots')->insert([
                        'plant_id' => (int) $plant->id,
                        'supplier_id' => null,
                        'restock_item_id' => null,
                        'source_label' => self::DEC27_LOT_LABEL,
                        'received_at' => '2026-12-27',
                        'initial_qty' => $qty,
                        'remaining_qty' => $qty,
                        'unit_cost' => round((float) ($plant->cost_price ?? 0.0), 2),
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
