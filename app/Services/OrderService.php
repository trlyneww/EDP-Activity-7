<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemLotAllocation;
use App\Models\Plant;
use Illuminate\Support\Facades\DB;

class OrderService
{
    public function __construct(private readonly StockLotService $stockLots)
    {
    }

    public function resolveUnitPrice(Plant $plant, string $priceType): float
    {
        return match ($priceType) {
            'pickup', 'reseller' => (float) ($plant->pickup_price ?? $plant->price),
            'discounted' => (float) ($plant->discounted_price ?? $plant->price),
            default => (float) $plant->price,
        };
    }

    public function createOrder(array $data): Order
    {
        return DB::transaction(function () use ($data): Order {
            $priceType = (string) ($data['price_type'] ?? 'retail');
            $discount = (float) ($data['order_discount'] ?? 0);
            $personnelId = ! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null;
            $commissionRate = (float) ($data['commission_rate'] ?? 0.10);
            $status = (string) ($data['status'] ?? 'will_order');
            $shouldDeductStock = $status === 'delivered';

            $plantIds = collect($data['items'])->pluck('plant_id')->unique()->all();
            $plants = Plant::query()->whereIn('id', $plantIds)->get()->keyBy('id');

            $gross = 0.0;
            $totalCost = 0.0;
            $preparedItems = [];

            foreach ($data['items'] as $item) {
                /** @var Plant $plant */
                $plant = $plants->get((int) $item['plant_id']);
                $qty = (int) $item['quantity'];
                $baseUnitPrice = isset($item['unit_price']) && $item['unit_price'] !== ''
                    ? (float) $item['unit_price']
                    : $this->resolveUnitPrice($plant, $priceType);
                $itemDiscount = max(0.0, (float) ($item['item_discount'] ?? 0));
                $unitPrice = max(0.0, round($baseUnitPrice - $itemDiscount, 2));
                $fallbackCost = $plant->cost_price !== null ? (float) $plant->cost_price : 0.0;

                if ($shouldDeductStock) {
                    $fifo = $this->stockLots->consumeFifo($plant, $qty);
                    $deductedQty = $fifo['deducted_qty'];
                    $allocations = $fifo['allocations'];
                    $unfulfilled = max(0, $qty - $deductedQty);
                    $itemTotalCost = $fifo['total_cost'] + ($unfulfilled * $fallbackCost);
                    $costPrice = $qty > 0 ? round($itemTotalCost / $qty, 2) : $fallbackCost;
                } else {
                    $deductedQty = 0;
                    $allocations = [];
                    $costPrice = $plant->cost_price !== null ? $fallbackCost : null;
                    $itemTotalCost = ($costPrice ?? 0.0) * $qty;
                }

                $gross += $unitPrice * $qty;
                $totalCost += $itemTotalCost;
                $preparedItems[] = [
                    'plant_id' => $plant->id,
                    'quantity' => $qty,
                    'stock_deducted_qty' => $deductedQty,
                    'unit_price' => $unitPrice,
                    'item_discount' => round($itemDiscount, 2),
                    'cost_price' => $costPrice,
                    'allocations' => $allocations,
                ];
            }

            $netTotal = max(0.0, $gross - $discount);
            $commissionAmount = $this->computeCommissionAmount(
                $status,
                $personnelId,
                $netTotal,
                $totalCost,
                $commissionRate,
                $data['commission_amount'] ?? null
            );

            $order = Order::create([
                'customer_id' => (int) $data['customer_id'],
                'personnel_id' => $personnelId,
                'ordered_at' => $data['ordered_at'] ?: now()->toDateString(),
                'status' => $status,
                'stock_deducted' => $shouldDeductStock,
                'order_discount' => $discount,
                'price_type' => $priceType,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
            ]);

            foreach ($preparedItems as $item) {
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'plant_id' => $item['plant_id'],
                    'quantity' => $item['quantity'],
                    'stock_deducted_qty' => $item['stock_deducted_qty'],
                    'unit_price' => $item['unit_price'],
                    'item_discount' => $item['item_discount'],
                    'cost_price' => $item['cost_price'],
                ]);

                foreach ($item['allocations'] as $alloc) {
                    OrderItemLotAllocation::create([
                        'order_item_id' => $orderItem->id,
                        'stock_lot_id' => $alloc['stock_lot_id'],
                        'supplier_id' => $alloc['supplier_id'],
                        'source_label' => $alloc['source_label'],
                        'quantity' => $alloc['quantity'],
                        'unit_cost' => $alloc['unit_cost'],
                    ]);
                }
            }

            return $order->load(['customer', 'personnel', 'items.plant', 'items.lotAllocations.supplier']);
        });
    }

    public function updateOrder(Order $order, array $data): Order
    {
        return DB::transaction(function () use ($order, $data): Order {
            $order->load('items.plant', 'items.lotAllocations.stockLot');

            $priceType = (string) ($data['price_type'] ?? $order->price_type ?? 'retail');
            $discount = (float) ($data['order_discount'] ?? $order->order_discount ?? 0);
            $personnelId = array_key_exists('personnel_id', $data)
                ? (! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null)
                : $order->personnel_id;
            $commissionRate = (float) ($data['commission_rate'] ?? $order->commission_rate ?? 0.10);
            $status = (string) ($data['status'] ?? $order->status);
            $shouldDeductStock = $status === 'delivered';
            $hasNewItems = isset($data['items']) && is_array($data['items']);

            $currentlyDeducted = (bool) $order->stock_deducted;

            if ($currentlyDeducted && ($hasNewItems || ! $shouldDeductStock)) {
                foreach ($order->items as $existingItem) {
                    $this->stockLots->restoreAllocations($existingItem);
                    if (! $hasNewItems) {
                        $existingItem->update([
                            'stock_deducted_qty' => 0,
                            'cost_price' => $existingItem->plant?->cost_price,
                        ]);
                    }
                }
                $currentlyDeducted = false;
            }

            if ($hasNewItems) {
                $order->items()->delete();

                $plantIds = collect($data['items'])->pluck('plant_id')->unique()->all();
                $plants = Plant::query()->whereIn('id', $plantIds)->get()->keyBy('id');

                $gross = 0.0;
                $totalCost = 0.0;
                foreach ($data['items'] as $item) {
                    /** @var Plant $plant */
                    $plant = $plants->get((int) $item['plant_id']);
                    $qty = (int) $item['quantity'];
                    $baseUnitPrice = isset($item['unit_price']) && $item['unit_price'] !== ''
                        ? (float) $item['unit_price']
                        : $this->resolveUnitPrice($plant, $priceType);
                    $itemDiscount = max(0.0, (float) ($item['item_discount'] ?? 0));
                    $unitPrice = max(0.0, round($baseUnitPrice - $itemDiscount, 2));
                    $fallbackCost = $plant->cost_price !== null ? (float) $plant->cost_price : 0.0;

                    if ($shouldDeductStock) {
                        $fifo = $this->stockLots->consumeFifo($plant, $qty);
                        $deductedQty = $fifo['deducted_qty'];
                        $allocations = $fifo['allocations'];
                        $unfulfilled = max(0, $qty - $deductedQty);
                        $itemTotalCost = $fifo['total_cost'] + ($unfulfilled * $fallbackCost);
                        $costPrice = $qty > 0 ? round($itemTotalCost / $qty, 2) : $fallbackCost;
                    } else {
                        $deductedQty = 0;
                        $allocations = [];
                        $costPrice = $plant->cost_price !== null ? $fallbackCost : null;
                        $itemTotalCost = ($costPrice ?? 0.0) * $qty;
                    }

                    $gross += $unitPrice * $qty;
                    $totalCost += $itemTotalCost;

                    $orderItem = OrderItem::create([
                        'order_id' => $order->id,
                        'plant_id' => $plant->id,
                        'quantity' => $qty,
                        'stock_deducted_qty' => $deductedQty,
                        'unit_price' => $unitPrice,
                        'item_discount' => round($itemDiscount, 2),
                        'cost_price' => $costPrice,
                    ]);

                    foreach ($allocations as $alloc) {
                        OrderItemLotAllocation::create([
                            'order_item_id' => $orderItem->id,
                            'stock_lot_id' => $alloc['stock_lot_id'],
                            'supplier_id' => $alloc['supplier_id'],
                            'source_label' => $alloc['source_label'],
                            'quantity' => $alloc['quantity'],
                            'unit_cost' => $alloc['unit_cost'],
                        ]);
                    }
                }
                $stockDeducted = $shouldDeductStock;
            } else {
                $order->load('items.plant');
                if (! $currentlyDeducted && $shouldDeductStock) {
                    foreach ($order->items as $existingItem) {
                        if (! $existingItem->plant) {
                            continue;
                        }
                        $qty = (int) $existingItem->quantity;
                        $fallbackCost = (float) ($existingItem->plant->cost_price ?? 0);
                        $fifo = $this->stockLots->consumeFifo($existingItem->plant, $qty);
                        $unfulfilled = max(0, $qty - $fifo['deducted_qty']);
                        $itemTotalCost = $fifo['total_cost'] + ($unfulfilled * $fallbackCost);
                        $unitCost = $qty > 0 ? round($itemTotalCost / $qty, 2) : $fallbackCost;

                        $existingItem->update([
                            'stock_deducted_qty' => $fifo['deducted_qty'],
                            'cost_price' => $unitCost,
                        ]);

                        foreach ($fifo['allocations'] as $alloc) {
                            OrderItemLotAllocation::create([
                                'order_item_id' => $existingItem->id,
                                'stock_lot_id' => $alloc['stock_lot_id'],
                                'supplier_id' => $alloc['supplier_id'],
                                'source_label' => $alloc['source_label'],
                                'quantity' => $alloc['quantity'],
                                'unit_cost' => $alloc['unit_cost'],
                            ]);
                        }
                    }
                    $stockDeducted = true;
                    $order->load('items.plant');
                } else {
                    $stockDeducted = $currentlyDeducted;
                }

                $gross = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->unit_price ?? 0) * (int) $i->quantity);
                $totalCost = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity);
            }

            $netTotal = max(0.0, $gross - $discount);
            $commissionAmount = $this->computeCommissionAmount(
                $status,
                $personnelId,
                $netTotal,
                $totalCost,
                $commissionRate,
                $data['commission_amount'] ?? null
            );

            $order->update([
                'customer_id' => (int) ($data['customer_id'] ?? $order->customer_id),
                'personnel_id' => $personnelId,
                'ordered_at' => $data['ordered_at'] ?? $order->ordered_at,
                'status' => $status,
                'stock_deducted' => $stockDeducted,
                'order_discount' => $discount,
                'price_type' => $priceType,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
            ]);

            return $order->fresh(['customer', 'personnel', 'items.plant', 'items.lotAllocations.supplier']);
        });
    }

    public function updateStatus(Order $order, string $status): Order
    {
        return DB::transaction(function () use ($order, $status): Order {
            $order->load('items.plant', 'items.lotAllocations.stockLot');

            $stockDeducted = (bool) $order->stock_deducted;

            if ($status === 'delivered' && ! $stockDeducted) {
                foreach ($order->items as $item) {
                    if (! $item->plant) {
                        continue;
                    }
                    $qty = (int) $item->quantity;
                    $fallbackCost = (float) ($item->plant->cost_price ?? 0);
                    $fifo = $this->stockLots->consumeFifo($item->plant, $qty);
                    $unfulfilled = max(0, $qty - $fifo['deducted_qty']);
                    $itemTotalCost = $fifo['total_cost'] + ($unfulfilled * $fallbackCost);
                    $unitCost = $qty > 0 ? round($itemTotalCost / $qty, 2) : $fallbackCost;

                    $item->update([
                        'stock_deducted_qty' => $fifo['deducted_qty'],
                        'cost_price' => $unitCost,
                    ]);

                    foreach ($fifo['allocations'] as $alloc) {
                        OrderItemLotAllocation::create([
                            'order_item_id' => $item->id,
                            'stock_lot_id' => $alloc['stock_lot_id'],
                            'supplier_id' => $alloc['supplier_id'],
                            'source_label' => $alloc['source_label'],
                            'quantity' => $alloc['quantity'],
                            'unit_cost' => $alloc['unit_cost'],
                        ]);
                    }
                }
                $stockDeducted = true;
                $order->load('items.plant');
            } elseif ($status !== 'delivered' && $stockDeducted) {
                foreach ($order->items as $item) {
                    $this->stockLots->restoreAllocations($item);
                    $item->update([
                        'stock_deducted_qty' => 0,
                        'cost_price' => $item->plant?->cost_price,
                    ]);
                }
                $stockDeducted = false;
                $order->load('items.plant');
            }

            $gross = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity);
            $totalCost = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity);
            $netTotal = max(0.0, $gross - (float) ($order->order_discount ?? 0));
            $commissionRate = (float) ($order->commission_rate ?? 0.10);

            $commissionAmount = $status === 'delivered'
                ? ($order->personnel_id !== null
                    ? ($order->commission_amount > 0 ? (float) $order->commission_amount : $this->computeCommissionAmount($status, $order->personnel_id, $netTotal, $totalCost, $commissionRate, null))
                    : (float) ($order->commission_amount ?? 0))
                : 0.0;

            $order->update([
                'status' => $status,
                'stock_deducted' => $stockDeducted,
                'commission_amount' => $commissionAmount,
            ]);

            return $order->fresh();
        });
    }

    public function computeCommissionAmount(
        string $status,
        ?int $personnelId,
        float $netTotal,
        float $totalCost,
        float $commissionRate,
        mixed $explicitAmount,
    ): float {
        if ($status !== 'delivered') {
            return 0.0;
        }

        if ($explicitAmount !== null && $explicitAmount !== '') {
            return max(0.0, round((float) $explicitAmount, 2));
        }

        if ($personnelId === null) {
            return 0.0;
        }

        $profitBeforeComm = max(0.0, $netTotal - $totalCost);

        return round($profitBeforeComm * $commissionRate, 2);
    }

    public function deleteOrder(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order->load('items.plant', 'items.lotAllocations.stockLot');
            if ($order->stock_deducted) {
                foreach ($order->items as $item) {
                    $this->stockLots->restoreAllocations($item);
                }
            }
            $order->delete();
        });
    }
}
