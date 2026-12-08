<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\DeliverySourcingItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemLotAllocation;
use App\Models\Plant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryService
{
    private const CAM_NORTE_TOWNS = [
        'daet', 'labo', 'santa elena', 'basud', 'capalonga', 'jose panganiban',
        'mercedes', 'paracale', 'san lorenzo ruiz', 'vinzons',
    ];

    private const PARTIDO_TOWNS = [
        'partido', 'goa', 'tigaon', 'tinambac', 'lagonoy', 'sagnay',
        'presentacion', 'garchitorena', 'caramoan', 'siruma',
    ];

    private const CAM_SUR_TOWNS = [
        'naga', 'iriga', 'pili', 'baao', 'nabua', 'libmanan', 'sipocot',
        'bato', 'milaor', 'bula', 'calabanga', 'buhi', 'canaman',
        'magarao', 'bombon', 'pamplona', 'pasacao', 'ocampo', 'ragay',
        'lupi', 'del gallego', 'cabusao', 'gainza', 'camaligan',
        'minalabac', 'san fernando', 'balatan',
    ];

    private const ALBAY_TOWNS = [
        'legazpi', 'daraga', 'tabaco', 'ligao', 'guinobatan', 'camalig',
        'polangui', 'tiwi', 'bacacay', 'malinao', 'malilipot', 'manito',
        'oas', 'libon', 'jovellar', 'pio duran', 'rapu-rapu', 'santo domingo',
    ];

    private const SORSOGON_TOWNS = [
        'bulan', 'casiguran', 'pilar', 'castilla', 'juban', 'gubat',
        'irosin', 'matnog', 'bulusan', 'donsol', 'magallanes', 'barcelona',
        'prieto diaz', 'santa magdalena',
    ];

    private const CATANDUANES_TOWNS = ['virac'];

    private const MASBATE_TOWNS = ['cataingan'];

    public function __construct(
        private readonly OrderService $orderService,
        private readonly StockLotService $stockLots,
    ) {
    }

    /**
     * Resolve customer address into a primary delivery area, municipality, and N/A flag.
     *
     * @return array{area: string, municipality: string, is_na: bool}
     */
    public function resolveLocation(?string $address): array
    {
        $raw = trim((string) $address);
        if ($raw === '' || strtoupper($raw) === 'N/A') {
            return [
                'area' => 'Other',
                'municipality' => 'Unspecified (N/A)',
                'is_na' => true,
            ];
        }

        $lower = mb_strtolower($raw);
        $area = $this->detectArea($lower);

        $parts = array_values(array_filter(array_map('trim', explode(',', $raw)), fn (string $v) => $v !== ''));
        $municipality = count($parts) >= 2 ? $parts[1] : ($parts[0] ?? 'General');
        if (strtoupper($municipality) === 'N/A') {
            $municipality = 'Unspecified (N/A)';
        }

        return [
            'area' => $area,
            'municipality' => $municipality,
            'is_na' => false,
        ];
    }

    private function detectArea(string $lower): string
    {
        if (
            str_contains($lower, 'camarines norte')
            || str_contains($lower, 'cam norte')
            || str_contains($lower, 'cam. norte')
            || $this->matchesAnyTown($lower, self::CAM_NORTE_TOWNS)
        ) {
            return 'Camarines Norte';
        }

        if (str_contains($lower, 'catanduanes') || $this->matchesAnyTown($lower, self::CATANDUANES_TOWNS)) {
            return 'Catanduanes';
        }

        if (str_contains($lower, 'masbate') || $this->matchesAnyTown($lower, self::MASBATE_TOWNS)) {
            return 'Masbate';
        }

        $isPartidoSanJose = $this->containsTown($lower, 'san jose')
            && ! str_contains($lower, 'albay')
            && ! $this->containsTown($lower, 'malilipot')
            && ! $this->containsTown($lower, 'nabua');

        if ($this->matchesAnyTown($lower, self::PARTIDO_TOWNS) || $isPartidoSanJose) {
            return 'Camarines Sur (Partido)';
        }

        if (str_contains($lower, 'sorsogon') || $this->matchesAnyTown($lower, self::SORSOGON_TOWNS)) {
            return 'Sorsogon';
        }

        if (str_contains($lower, 'albay') || $this->matchesAnyTown($lower, self::ALBAY_TOWNS)) {
            return 'Albay';
        }

        if (
            str_contains($lower, 'camarines sur')
            || str_contains($lower, 'cam sur')
            || str_contains($lower, 'cam. sur')
            || $this->matchesAnyTown($lower, self::CAM_SUR_TOWNS)
        ) {
            return 'Camarines Sur';
        }

        return 'Other';
    }

    private function matchesAnyTown(string $haystack, array $towns): bool
    {
        foreach ($towns as $town) {
            if ($this->containsTown($haystack, $town)) {
                return true;
            }
        }

        return false;
    }

    private function containsTown(string $haystack, string $town): bool
    {
        return (bool) preg_match('/\b'.preg_quote($town, '/').'\b/i', $haystack);
    }

    /**
     * Summarize unbatched orders for the Delivery Scheduler planner.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPlannerOrders(): array
    {
        return Order::query()
            ->whereNull('delivery_id')
            ->with([
                'customer:id,first_name,last_name,contact_no,address',
                'personnel:id,first_name,last_name',
                'items.plant:id,name,price,cost_price,stock_quantity',
            ])
            ->orderByDesc('id')
            ->get()
            ->map(fn (Order $order) => $this->summarizeOrder($order))
            ->values()
            ->all();
    }

    /**
     * List all scheduled and completed delivery trips with aggregated load sheets and order summaries.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDeliveries(): array
    {
        return Delivery::query()
            ->with([
                'personnel:id,first_name,last_name',
                'sourcingItems.supplier:id,name',
                'sourcingItems.plant:id,name',
                'orders.customer:id,first_name,last_name,contact_no,address',
                'orders.personnel:id,first_name,last_name',
                'orders.items.plant:id,name,price,cost_price,stock_quantity',
            ])
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->get()
            ->map(function (Delivery $delivery): array {
                $orders = $delivery->orders->map(fn (Order $order) => $this->summarizeOrder($order))->values()->all();

                $sourcingByPlant = [];
                $sourcingList = [];
                $totalSourcingCost = 0.0;

                foreach ($delivery->sourcingItems as $src) {
                    $totalSourcingCost += (float) $src->line_total;
                    $entry = [
                        'id' => $src->id,
                        'plant_id' => $src->plant_id,
                        'plant_name' => $src->plant?->name ?? "Plant #{$src->plant_id}",
                        'supplier_id' => $src->supplier_id,
                        'supplier_name' => $src->supplier?->name ?? "Supplier #{$src->supplier_id}",
                        'quantity' => (int) $src->quantity,
                        'unit_cost' => round((float) $src->unit_cost, 2),
                        'line_total' => round((float) $src->line_total, 2),
                        'notes' => $src->notes,
                    ];
                    $sourcingList[] = $entry;
                    $sourcingByPlant[(int) $src->plant_id] = $entry;
                }

                $loadMap = [];
                $totalPlants = 0;
                $totalRevenue = 0.0;
                $totalProfit = 0.0;
                $totalCommission = 0.0;

                foreach ($orders as $ord) {
                    $totalRevenue += (float) $ord['net_total'];
                    $totalProfit += (float) $ord['net_profit'];
                    $totalCommission += (float) $ord['commission_amount'];
                    foreach ($ord['items'] as $item) {
                        $totalPlants += (int) $item['quantity'];
                        $pid = (int) $item['plant_id'];
                        if (! isset($loadMap[$pid])) {
                            $currentStock = (int) $item['stock_quantity'];
                            $src = $sourcingByPlant[$pid] ?? null;
                            $loadMap[$pid] = [
                                'plant_id' => $pid,
                                'plant_name' => $item['plant_name'],
                                'needed_qty' => 0,
                                'current_stock' => $currentStock,
                                'shortage_qty' => 0,
                                'own_cost_price' => (float) ($item['own_cost_price'] ?? $item['cost_price'] ?? 0),
                                'sourced_qty' => $src['quantity'] ?? 0,
                                'supplier_id' => $src['supplier_id'] ?? null,
                                'supplier_name' => $src['supplier_name'] ?? null,
                                'sourcing_unit_cost' => $src['unit_cost'] ?? null,
                                'sourcing_line_total' => $src['line_total'] ?? 0.0,
                            ];
                        }
                        $loadMap[$pid]['needed_qty'] += (int) $item['quantity'];
                        $loadMap[$pid]['shortage_qty'] = max(0, $loadMap[$pid]['needed_qty'] - $loadMap[$pid]['current_stock']);
                    }
                }

                $loadSheet = array_values($loadMap);
                usort($loadSheet, fn ($a, $b) => $b['needed_qty'] <=> $a['needed_qty']);

                return [
                    'id' => $delivery->id,
                    'delivery_date' => $delivery->delivery_date,
                    'area' => $delivery->area,
                    'personnel_id' => $delivery->personnel_id,
                    'personnel_name' => $delivery->personnel
                        ? trim($delivery->personnel->first_name.' '.$delivery->personnel->last_name)
                        : null,
                    'status' => $delivery->status,
                    'notes' => $delivery->notes,
                    'completed_at' => $delivery->completed_at?->toDateTimeString(),
                    'orders_count' => count($orders),
                    'total_plants' => $totalPlants,
                    'total_revenue' => round($totalRevenue, 2),
                    'total_profit' => round($totalProfit, 2),
                    'total_commission' => round($totalCommission, 2),
                    'total_sourcing_cost' => round($totalSourcingCost, 2),
                    'sourcing_items' => $sourcingList,
                    'load_sheet' => $loadSheet,
                    'orders' => $orders,
                ];
            })
            ->values()
            ->all();
    }

    public function createDelivery(array $data): Delivery
    {
        return DB::transaction(function () use ($data): Delivery {
            $orderIds = array_values(array_unique(array_map('intval', $data['order_ids'])));
            $orders = Order::query()
                ->with('items.plant')
                ->whereIn('id', $orderIds)
                ->whereNull('delivery_id')
                ->get();

            if ($orders->isEmpty()) {
                throw ValidationException::withMessages([
                    'order_ids' => 'Select at least one unassigned order for this delivery.',
                ]);
            }

            $status = (string) ($data['status'] ?? 'scheduled');
            $personnelId = ! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null;

            $delivery = Delivery::create([
                'delivery_date' => (string) $data['delivery_date'],
                'area' => (string) $data['area'],
                'personnel_id' => $personnelId,
                'status' => $status,
                'notes' => $data['notes'] ?? null,
                'completed_at' => $status === 'completed' ? now() : null,
            ]);

            foreach ($orders as $order) {
                $updates = ['delivery_id' => $delivery->id];
                if ($personnelId !== null) {
                    $updates['personnel_id'] = $personnelId;
                }
                if ($status !== 'completed' && $order->status === 'will_order') {
                    $updates['status'] = 'waiting_delivery';
                }
                $order->update($updates);
            }

            if (! empty($data['sourcing']) && is_array($data['sourcing'])) {
                $this->syncSourcing($delivery, $data['sourcing']);
            }

            if ($status === 'completed') {
                $this->finalizeDeliveryFifoAndSourcing($delivery);

                $delivery->load('orders.items.plant');
                foreach ($delivery->orders as $order) {
                    $this->completeOrderForDelivery($order, $delivery, $personnelId !== null);
                }
            }

            return $delivery->fresh(['personnel', 'orders', 'sourcingItems.supplier']);
        });
    }

    public function updateSourcing(Delivery $delivery, array $sourcingRows): Delivery
    {
        return DB::transaction(function () use ($delivery, $sourcingRows): Delivery {
            if ($delivery->status === 'completed') {
                throw ValidationException::withMessages([
                    'delivery' => 'Cannot modify supplier sourcing on a completed delivery trip.',
                ]);
            }

            $this->syncSourcing($delivery, $sourcingRows);

            return $delivery->fresh(['personnel', 'orders', 'sourcingItems.supplier']);
        });
    }

    public function completeDelivery(
        Delivery $delivery,
        ?int $personnelId = null,
        ?string $deliveryDate = null,
        ?array $sourcingRows = null,
    ): Delivery {
        return DB::transaction(function () use ($delivery, $personnelId, $deliveryDate, $sourcingRows): Delivery {
            $effectivePersonnelId = $personnelId ?? $delivery->personnel_id;
            $personnelChanged = $personnelId !== null && $personnelId !== $delivery->personnel_id;

            $delivery->update([
                'personnel_id' => $effectivePersonnelId,
                'delivery_date' => $deliveryDate ?: $delivery->delivery_date,
                'status' => 'completed',
                'completed_at' => now(),
            ]);

            if ($sourcingRows !== null) {
                $this->syncSourcing($delivery, $sourcingRows);
            }

            $this->finalizeDeliveryFifoAndSourcing($delivery);

            $delivery->load('orders.items.plant');
            foreach ($delivery->orders as $order) {
                $this->completeOrderForDelivery($order, $delivery, $personnelChanged);
            }

            return $delivery->fresh(['personnel', 'orders', 'sourcingItems.supplier']);
        });
    }

    public function deleteDelivery(Delivery $delivery): void
    {
        DB::transaction(function () use ($delivery): void {
            $delivery->load('orders.items.plant', 'sourcingItems');

            if ($delivery->status !== 'completed' && $delivery->sourcingItems->isNotEmpty()) {
                foreach ($delivery->orders as $order) {
                    foreach ($order->items as $item) {
                        $item->update([
                            'cost_price' => $item->plant?->cost_price,
                        ]);
                    }
                }
            }

            Order::query()
                ->where('delivery_id', $delivery->id)
                ->update(['delivery_id' => null]);

            $delivery->delete();
        });
    }

    private function syncSourcing(Delivery $delivery, array $sourcingRows): void
    {
        $delivery->load('orders.items.plant');

        $neededByPlant = [];
        foreach ($delivery->orders as $order) {
            foreach ($order->items as $item) {
                $pid = (int) $item->plant_id;
                $neededByPlant[$pid] = ($neededByPlant[$pid] ?? 0) + (int) $item->quantity;
            }
        }

        $delivery->sourcingItems()->delete();

        foreach ($sourcingRows as $row) {
            $plantId = (int) ($row['plant_id'] ?? 0);
            $supplierId = (int) ($row['supplier_id'] ?? 0);
            $qty = (int) ($row['quantity'] ?? 0);
            $unitCost = round((float) ($row['unit_cost'] ?? 0), 2);
            $notes = isset($row['notes']) && trim((string) $row['notes']) !== ''
                ? trim((string) $row['notes'])
                : null;

            if ($qty <= 0 || $plantId <= 0 || $supplierId <= 0) {
                continue;
            }

            $maxNeeded = $neededByPlant[$plantId] ?? 0;
            if ($maxNeeded <= 0 || $qty > $maxNeeded) {
                throw ValidationException::withMessages([
                    'sourcing' => 'Sourced quantity cannot exceed the total plant quantity needed for this delivery.',
                ]);
            }

            DeliverySourcingItem::create([
                'delivery_id' => $delivery->id,
                'plant_id' => $plantId,
                'supplier_id' => $supplierId,
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'line_total' => round($qty * $unitCost, 2),
                'notes' => $notes,
            ]);
        }

        $this->applyBlendedCostsToDelivery($delivery);
    }

    private function applyBlendedCostsToDelivery(Delivery $delivery): void
    {
        $delivery->load(['orders.items.plant', 'sourcingItems']);

        $neededByPlant = [];
        $plantsById = [];
        foreach ($delivery->orders as $order) {
            foreach ($order->items as $item) {
                $pid = (int) $item->plant_id;
                $neededByPlant[$pid] = ($neededByPlant[$pid] ?? 0) + (int) $item->quantity;
                if ($item->plant) {
                    $plantsById[$pid] = $item->plant;
                }
            }
        }

        $sourcedQtyByPlant = [];
        $sourcedCostByPlant = [];
        foreach ($delivery->sourcingItems as $src) {
            $pid = (int) $src->plant_id;
            $sourcedQtyByPlant[$pid] = ($sourcedQtyByPlant[$pid] ?? 0) + (int) $src->quantity;
            $sourcedCostByPlant[$pid] = ($sourcedCostByPlant[$pid] ?? 0.0) + (float) $src->line_total;
        }

        $blendedCostByPlant = [];
        foreach ($neededByPlant as $pid => $totalNeeded) {
            $plant = $plantsById[$pid] ?? Plant::find($pid);
            $ownCost = (float) ($plant?->cost_price ?? 0.0);
            $sourcedQty = min($totalNeeded, (int) ($sourcedQtyByPlant[$pid] ?? 0));
            $sourcedCost = (float) ($sourcedCostByPlant[$pid] ?? 0.0);
            $ownQty = max(0, $totalNeeded - $sourcedQty);

            $blendedCostByPlant[$pid] = $totalNeeded > 0
                ? round((($ownQty * $ownCost) + $sourcedCost) / $totalNeeded, 2)
                : $ownCost;
        }

        foreach ($delivery->orders as $order) {
            foreach ($order->items as $item) {
                $pid = (int) $item->plant_id;
                if (array_key_exists($pid, $blendedCostByPlant)) {
                    $item->update(['cost_price' => $blendedCostByPlant[$pid]]);
                }
            }

            if ($delivery->status === 'completed' && $order->personnel_id !== null) {
                $order->refresh()->load('items.plant');
                $gross = (float) $order->items->sum(
                    fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
                );
                $totalCost = (float) $order->items->sum(
                    fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity
                );
                $netTotal = max(0.0, $gross - (float) ($order->order_discount ?? 0));
                $order->update([
                    'commission_amount' => $this->orderService->computeCommissionAmount(
                        'delivered',
                        $order->personnel_id,
                        $netTotal,
                        $totalCost,
                        (float) ($order->commission_rate ?? 0.10),
                        null,
                    ),
                ]);
            }
        }
    }

    private function finalizeDeliveryFifoAndSourcing(Delivery $delivery): void
    {
        $delivery->load(['orders.items.plant', 'sourcingItems']);

        $sourcedQtyByPlant = [];
        $sourcedCostByPlant = [];
        foreach ($delivery->sourcingItems as $src) {
            $pid = (int) $src->plant_id;
            $sourcedQtyByPlant[$pid] = ($sourcedQtyByPlant[$pid] ?? 0) + (int) $src->quantity;
            $sourcedCostByPlant[$pid] = ($sourcedCostByPlant[$pid] ?? 0.0) + (float) $src->line_total;
        }

        $totalNeededByPlant = [];
        $undeductedNeededByPlant = [];
        $undeductedItemsByPlant = [];

        foreach ($delivery->orders as $order) {
            foreach ($order->items as $item) {
                $pid = (int) $item->plant_id;
                $totalNeededByPlant[$pid] = ($totalNeededByPlant[$pid] ?? 0) + (int) $item->quantity;
                if (! $order->stock_deducted) {
                    $undeductedNeededByPlant[$pid] = ($undeductedNeededByPlant[$pid] ?? 0) + (int) $item->quantity;
                    $undeductedItemsByPlant[$pid][] = $item;
                }
            }
        }

        foreach ($totalNeededByPlant as $pid => $totalNeeded) {
            $plant = Plant::find($pid);
            $fallbackCost = (float) ($plant?->cost_price ?? 0.0);
            $totalUndeducted = $undeductedNeededByPlant[$pid] ?? 0;

            $sourcedQty = min($totalNeeded, (int) ($sourcedQtyByPlant[$pid] ?? 0));
            $sourcedCostTotal = (float) ($sourcedCostByPlant[$pid] ?? 0.0);

            if ($totalUndeducted > 0) {
                $ownQtyNeeded = max(0, $totalUndeducted - min($totalUndeducted, $sourcedQty));
                $fifo = ($plant && $ownQtyNeeded > 0)
                    ? $this->stockLots->consumeFifo($plant, $ownQtyNeeded)
                    : ['deducted_qty' => 0, 'total_cost' => 0.0, 'allocations' => []];

                $unfulfilledOwn = max(0, $ownQtyNeeded - $fifo['deducted_qty']);
                $ownCostTotal = $fifo['total_cost'] + ($unfulfilledOwn * $fallbackCost);

                $alreadyDeductedOwnQty = max(0, $totalNeeded - $totalUndeducted);
                $combinedCostTotal = $ownCostTotal + ($alreadyDeductedOwnQty * $fallbackCost) + $sourcedCostTotal;
                $blendedCost = $totalNeeded > 0 ? round($combinedCostTotal / $totalNeeded, 2) : $fallbackCost;

                // Distribute consumed FIFO lot allocations sequentially across undeducted order items
                $allocQueue = $fifo['allocations'];
                $allocIdx = 0;
                foreach ($undeductedItemsByPlant[$pid] ?? [] as $orderItem) {
                    $needForItem = (int) $orderItem->quantity;
                    $assignedQty = 0;

                    while ($needForItem > 0 && $allocIdx < count($allocQueue)) {
                        $take = min($needForItem, (int) $allocQueue[$allocIdx]['quantity']);
                        if ($take > 0) {
                            OrderItemLotAllocation::create([
                                'order_item_id' => $orderItem->id,
                                'stock_lot_id' => $allocQueue[$allocIdx]['stock_lot_id'],
                                'supplier_id' => $allocQueue[$allocIdx]['supplier_id'],
                                'source_label' => $allocQueue[$allocIdx]['source_label'],
                                'quantity' => $take,
                                'unit_cost' => $allocQueue[$allocIdx]['unit_cost'],
                            ]);
                            $allocQueue[$allocIdx]['quantity'] -= $take;
                            $needForItem -= $take;
                            $assignedQty += $take;
                        }
                        if ($allocQueue[$allocIdx]['quantity'] <= 0) {
                            $allocIdx++;
                        }
                    }

                    $orderItem->update([
                        'stock_deducted_qty' => $assignedQty,
                        'cost_price' => $blendedCost,
                    ]);
                }
            } else {
                $ownQty = max(0, $totalNeeded - $sourcedQty);
                $blendedCost = $totalNeeded > 0
                    ? round((($ownQty * $fallbackCost) + $sourcedCostTotal) / $totalNeeded, 2)
                    : $fallbackCost;

                foreach ($delivery->orders as $order) {
                    foreach ($order->items as $orderItem) {
                        if ((int) $orderItem->plant_id === $pid) {
                            $orderItem->update(['cost_price' => $blendedCost]);
                        }
                    }
                }
            }
        }
    }

    private function deductOwnStockForDelivery(Delivery $delivery): void
    {
        $delivery->load(['orders.items.plant', 'sourcingItems']);

        $sourcedQtyByPlant = [];
        foreach ($delivery->sourcingItems as $src) {
            $pid = (int) $src->plant_id;
            $sourcedQtyByPlant[$pid] = ($sourcedQtyByPlant[$pid] ?? 0) + (int) $src->quantity;
        }

        $undeductedItemsByPlant = [];
        $undeductedNeededByPlant = [];

        foreach ($delivery->orders as $order) {
            if ($order->stock_deducted) {
                continue;
            }
            foreach ($order->items as $item) {
                $pid = (int) $item->plant_id;
                $undeductedNeededByPlant[$pid] = ($undeductedNeededByPlant[$pid] ?? 0) + (int) $item->quantity;
                $undeductedItemsByPlant[$pid][] = $item;
            }
        }

        foreach ($undeductedNeededByPlant as $pid => $totalUndeducted) {
            $plant = Plant::find($pid);
            $sourcedQty = min($totalUndeducted, (int) ($sourcedQtyByPlant[$pid] ?? 0));
            $ownQtyNeeded = max(0, $totalUndeducted - $sourcedQty);
            $available = max(0, (int) ($plant?->stock_quantity ?? 0));
            $actualDeducted = min($available, $ownQtyNeeded);

            if ($plant && $actualDeducted > 0) {
                $plant->update(['stock_quantity' => max(0, $available - $actualDeducted)]);
            }

            $remainingToAssign = $actualDeducted;
            foreach ($undeductedItemsByPlant[$pid] ?? [] as $item) {
                $take = min($remainingToAssign, (int) $item->quantity);
                $item->update(['stock_deducted_qty' => $take]);
                $remainingToAssign -= $take;
            }
        }
    }

    private function completeOrderForDelivery(Order $order, Delivery $delivery, bool $personnelChanged): void
    {
        $order->refresh()->load('items.plant');

        $rawOrderedAt = trim((string) $order->ordered_at);
        $orderedAt = ($rawOrderedAt === '' || strtoupper($rawOrderedAt) === 'N/A')
            ? $delivery->delivery_date
            : $order->ordered_at;

        $effectivePersonnelId = $delivery->personnel_id ?? $order->personnel_id;

        $gross = (float) $order->items->sum(
            fn (OrderItem $item) => (float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity
        );
        $totalCost = (float) $order->items->sum(
            fn (OrderItem $item) => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0) * (int) $item->quantity
        );
        $netTotal = max(0.0, $gross - (float) ($order->order_discount ?? 0));
        $commissionRate = (float) ($order->commission_rate ?? 0.10);

        $alreadyDelivered = $order->status === 'delivered';
        $hasExistingCommission = (float) ($order->commission_amount ?? 0) > 0;
        $hasSourcing = $delivery->sourcingItems()->exists();

        if ($alreadyDelivered && ! $personnelChanged && ! $hasSourcing && $hasExistingCommission) {
            $commissionAmount = (float) $order->commission_amount;
        } else {
            $commissionAmount = $this->orderService->computeCommissionAmount(
                'delivered',
                $effectivePersonnelId,
                $netTotal,
                $totalCost,
                $commissionRate,
                null,
            );
        }

        $order->update([
            'delivery_id' => $delivery->id,
            'personnel_id' => $effectivePersonnelId,
            'ordered_at' => $orderedAt,
            'status' => 'delivered',
            'stock_deducted' => true,
            'commission_amount' => $commissionAmount,
        ]);
    }

    /**
     * Build a compact summary array for planner cards and batch detail lists.
     *
     * @return array<string, mixed>
     */
    private function summarizeOrder(Order $order): array
    {
        $gross = (float) $order->items->sum(
            fn (OrderItem $item) => (float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity
        );
        $cost = (float) $order->items->sum(
            fn (OrderItem $item) => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0) * (int) $item->quantity
        );
        $discount = (float) ($order->order_discount ?? 0);
        $commission = (float) ($order->commission_amount ?? 0);
        $netTotal = max(0.0, $gross - $discount);
        $location = $this->resolveLocation($order->customer?->address);

        return [
            'id' => $order->id,
            'customer_id' => $order->customer_id,
            'customer_name' => trim(($order->customer?->first_name ?? '').' '.($order->customer?->last_name ?? '')) ?: 'Unknown Customer',
            'customer_contact' => $order->customer?->contact_no,
            'customer_address' => $order->customer?->address,
            'area' => $location['area'],
            'municipality' => $location['municipality'],
            'is_na_address' => $location['is_na'],
            'personnel_id' => $order->personnel_id,
            'personnel_name' => $order->personnel ? trim($order->personnel->first_name.' '.$order->personnel->last_name) : null,
            'ordered_at' => $order->ordered_at,
            'status' => $order->status,
            'price_type' => $order->price_type,
            'order_discount' => round($discount, 2),
            'commission_rate' => (float) ($order->commission_rate ?? 0.10),
            'commission_amount' => round($commission, 2),
            'gross_total' => round($gross, 2),
            'net_total' => round($netTotal, 2),
            'total_cost' => round($cost, 2),
            'net_profit' => round($netTotal - $cost - $commission, 2),
            'items' => $order->items->map(fn (OrderItem $item): array => [
                'id' => $item->id,
                'plant_id' => $item->plant_id,
                'plant_name' => $item->plant?->name ?? 'Unknown Plant',
                'quantity' => (int) $item->quantity,
                'stock_quantity' => (int) ($item->plant?->stock_quantity ?? 0),
                'unit_price' => (float) ($item->unit_price ?? $item->plant?->price ?? 0),
                'cost_price' => (float) ($item->cost_price ?? $item->plant?->cost_price ?? 0),
                'own_cost_price' => (float) ($item->plant?->cost_price ?? 0),
                'item_discount' => round((float) ($item->item_discount ?? 0), 2),
                'line_total' => round((float) ($item->unit_price ?? $item->plant?->price ?? 0) * (int) $item->quantity, 2),
            ])->values()->all(),
        ];
    }
}
