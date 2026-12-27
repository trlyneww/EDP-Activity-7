<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\DeliveryOrderItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemLotAllocation;
use App\Models\Personnel;
use App\Models\Plant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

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
        $createdOrder = DB::transaction(function () use ($data): Order {
            $priceType = (string) ($data['price_type'] ?? 'retail');
            $discount = (float) ($data['order_discount'] ?? 0);
            $shippingFee = max(0.0, round((float) ($data['shipping_fee'] ?? 0), 2));
            $personnelId = ! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null;
            $commissionRate = $this->resolvePersonnelCommissionRate($personnelId, $data['commission_rate'] ?? null);
            $secondaryPersonnelId = ! empty($data['secondary_personnel_id']) ? (int) $data['secondary_personnel_id'] : null;
            if ($secondaryPersonnelId !== null && $secondaryPersonnelId === $personnelId) {
                $secondaryPersonnelId = null;
            }
            $secondaryCommissionRate = $secondaryPersonnelId !== null
                ? $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $data['secondary_commission_rate'] ?? null, true)
                : 0.0;
            $status = (string) ($data['status'] ?? 'will_order');
            $shouldDeductStock = $status === 'delivered';

            $rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
            $plantIds = collect($rawItems)->pluck('plant_id')->unique()->all();
            $plants = Plant::query()->whereIn('id', $plantIds)->get()->keyBy('id');

            if ($shouldDeductStock && $rawItems !== []) {
                $needByPlant = [];
                foreach ($rawItems as $item) {
                    $pid = (int) $item['plant_id'];
                    $needByPlant[$pid] = ($needByPlant[$pid] ?? 0) + (int) $item['quantity'];
                }
                $this->assertStockResolvedForPlants(
                    $needByPlant,
                    [],
                    'Save as Waiting Delivery or Will Pickup first, then use Mark Delivered or Delivery Schedules to assign external supplier(s) (or restock first).'
                );
            }

            $gross = 0.0;
            $totalCost = 0.0;
            $preparedItems = [];

            foreach ($rawItems as $item) {
                /** @var Plant $plant */
                $plant = $plants->get((int) $item['plant_id']);
                $qty = (int) $item['quantity'];
                $isFreebie = ! empty($item['is_freebie']);
                if ($isFreebie) {
                    $itemDiscount = 0.0;
                    $unitPrice = 0.0;
                } else {
                    $baseUnitPrice = isset($item['unit_price']) && $item['unit_price'] !== ''
                        ? (float) $item['unit_price']
                        : $this->resolveUnitPrice($plant, $priceType);
                    $itemDiscount = max(0.0, (float) ($item['item_discount'] ?? 0));
                    $unitPrice = max(0.0, round($baseUnitPrice - $itemDiscount, 2));
                }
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
                    'delivered_quantity' => $shouldDeductStock ? $qty : 0,
                    'stock_deducted_qty' => $deductedQty,
                    'unit_price' => $unitPrice,
                    'item_discount' => round($itemDiscount, 2),
                    'is_freebie' => $isFreebie,
                    'cost_price' => $costPrice,
                    'allocations' => $allocations,
                ];
            }

            $netTotal = max(0.0, $gross - $discount) + $shippingFee;
            $commissionAmount = $this->computeCommissionAmount(
                $status,
                $personnelId,
                $netTotal,
                $totalCost,
                $commissionRate,
                $data['commission_amount'] ?? null
            );
            $secondaryCommissionAmount = $this->computeCommissionAmount(
                $status,
                $secondaryPersonnelId,
                $netTotal,
                $totalCost,
                $secondaryCommissionRate,
                $data['secondary_commission_amount'] ?? null
            );

            $orderedAt = ! empty($data['ordered_at']) ? $data['ordered_at'] : now()->toDateString();
            $deliveredAt = $status === 'delivered'
                ? ($data['delivered_at'] ?? (trim((string) $orderedAt) !== '' && strtoupper((string) $orderedAt) !== 'N/A' ? $orderedAt : now()->toDateString()))
                : null;

            $order = Order::create([
                'customer_id' => (int) $data['customer_id'],
                'personnel_id' => $personnelId,
                'secondary_personnel_id' => $secondaryPersonnelId,
                'ordered_at' => $orderedAt,
                'delivered_at' => $deliveredAt,
                'status' => $status,
                'stock_deducted' => $shouldDeductStock,
                'order_discount' => $discount,
                'shipping_fee' => $shippingFee,
                'price_type' => $priceType,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
                'secondary_commission_rate' => $secondaryCommissionRate,
                'secondary_commission_amount' => $secondaryCommissionAmount,
            ]);

            foreach ($preparedItems as $item) {
                $orderItem = OrderItem::create([
                    'order_id' => $order->id,
                    'plant_id' => $item['plant_id'],
                    'quantity' => $item['quantity'],
                    'delivered_quantity' => $item['delivered_quantity'],
                    'stock_deducted_qty' => $item['stock_deducted_qty'],
                    'unit_price' => $item['unit_price'],
                    'item_discount' => $item['item_discount'],
                    'is_freebie' => $item['is_freebie'],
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

            return $order->load(['customer', 'personnel', 'secondaryPersonnel', 'items.plant', 'items.lotAllocations.supplier']);
        });

        if (DB::transactionLevel() === 0) {
            app(TelegramNotificationService::class)->notifyNewOrder($createdOrder);
        } else {
            DB::afterCommit(static function () use ($createdOrder): void {
                app(TelegramNotificationService::class)->notifyNewOrder($createdOrder);
            });
        }

        return $createdOrder;
    }

    public function updateOrder(Order $order, array $data): Order
    {
        return DB::transaction(function () use ($order, $data): Order {
            $order->load('items.plant', 'items.lotAllocations.stockLot', 'delivery', 'personnel', 'secondaryPersonnel');

            $priceType = (string) ($data['price_type'] ?? $order->price_type ?? 'retail');
            $discount = (float) ($data['order_discount'] ?? $order->order_discount ?? 0);
            $shippingFee = max(0.0, round((float) ($data['shipping_fee'] ?? $order->shipping_fee ?? 0), 2));
            $personnelId = array_key_exists('personnel_id', $data)
                ? (! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null)
                : $order->personnel_id;
            $commissionRate = array_key_exists('commission_rate', $data)
                ? $this->resolvePersonnelCommissionRate($personnelId, $data['commission_rate'])
                : ($personnelId !== $order->personnel_id
                    ? $this->resolvePersonnelCommissionRate($personnelId, null)
                    : (float) ($order->commission_rate ?? 0.10));
            $secondaryPersonnelId = array_key_exists('secondary_personnel_id', $data)
                ? (! empty($data['secondary_personnel_id']) ? (int) $data['secondary_personnel_id'] : null)
                : $order->secondary_personnel_id;
            if ($secondaryPersonnelId !== null && $secondaryPersonnelId === $personnelId) {
                $secondaryPersonnelId = null;
            }
            if ($secondaryPersonnelId === null) {
                $secondaryCommissionRate = 0.0;
            } elseif (array_key_exists('secondary_commission_rate', $data) && $data['secondary_commission_rate'] !== null && $data['secondary_commission_rate'] !== '') {
                $secondaryCommissionRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $data['secondary_commission_rate'], true);
            } elseif ($secondaryPersonnelId !== $order->secondary_personnel_id) {
                $secondaryCommissionRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, null, true);
            } else {
                $secondaryCommissionRate = (float) ($order->secondary_commission_rate ?? 0.0);
            }
            $status = (string) ($data['status'] ?? $order->status);
            $shouldDeductStock = $status === 'delivered';
            $hasNewItems = isset($data['items']) && is_array($data['items']);

            $currentlyDeducted = (bool) $order->stock_deducted;
            $hasAnyDeductedItem = $currentlyDeducted || $order->items->contains(
                fn (OrderItem $i) => (int) ($i->stock_deducted_qty ?? 0) > 0
                    || (int) ($i->delivered_quantity ?? 0) > 0
                    || $i->lotAllocations->isNotEmpty()
            );

            if ($hasAnyDeductedItem && ($hasNewItems || (! $shouldDeductStock && $status !== 'partially_delivered'))) {
                foreach ($order->items as $existingItem) {
                    if ($currentlyDeducted || (int) ($existingItem->stock_deducted_qty ?? 0) > 0 || $existingItem->lotAllocations->isNotEmpty()) {
                        $this->stockLots->restoreAllocations($existingItem);
                    }
                    if (! $hasNewItems) {
                        $existingItem->update([
                            'delivered_quantity' => 0,
                            'stock_deducted_qty' => 0,
                            'cost_price' => $existingItem->plant?->cost_price,
                        ]);
                    }
                }
                $currentlyDeducted = false;
            }

            if ($hasNewItems) {
                $order->items()->delete();

                $rawItems = $data['items'];
                $plantIds = collect($rawItems)->pluck('plant_id')->unique()->all();
                $plants = Plant::query()->whereIn('id', $plantIds)->get()->keyBy('id');

                if ($shouldDeductStock && $order->status !== 'delivered' && $rawItems !== []) {
                    $needByPlant = [];
                    foreach ($rawItems as $item) {
                        $pid = (int) $item['plant_id'];
                        $needByPlant[$pid] = ($needByPlant[$pid] ?? 0) + (int) $item['quantity'];
                    }
                    $this->assertStockResolvedForPlants(
                        $needByPlant,
                        [],
                        'Keep as Waiting Delivery or Will Pickup, then use Mark Delivered or Delivery Schedules to assign external supplier(s) (or restock first).'
                    );
                }

                $gross = 0.0;
                $totalCost = 0.0;
                foreach ($rawItems as $item) {
                    /** @var Plant $plant */
                    $plant = $plants->get((int) $item['plant_id']);
                    $qty = (int) $item['quantity'];
                    $isFreebie = ! empty($item['is_freebie']);
                    if ($isFreebie) {
                        $itemDiscount = 0.0;
                        $unitPrice = 0.0;
                    } else {
                        $baseUnitPrice = isset($item['unit_price']) && $item['unit_price'] !== ''
                            ? (float) $item['unit_price']
                            : $this->resolveUnitPrice($plant, $priceType);
                        $itemDiscount = max(0.0, (float) ($item['item_discount'] ?? 0));
                        $unitPrice = max(0.0, round($baseUnitPrice - $itemDiscount, 2));
                    }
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
                        'delivered_quantity' => $shouldDeductStock ? $qty : 0,
                        'stock_deducted_qty' => $deductedQty,
                        'unit_price' => $unitPrice,
                        'item_discount' => round($itemDiscount, 2),
                        'is_freebie' => $isFreebie,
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
                    if ($order->status !== 'delivered') {
                        $needByPlant = [];
                        foreach ($order->items as $existingItem) {
                            $pid = (int) $existingItem->plant_id;
                            $needByPlant[$pid] = ($needByPlant[$pid] ?? 0) + (int) $existingItem->quantity;
                        }
                        $this->assertStockResolvedForPlants(
                            $needByPlant,
                            [],
                            'Use Mark Delivered or Delivery Schedules to assign external supplier(s) (or restock first).'
                        );
                    }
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
                            'delivered_quantity' => $qty,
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

            if ($status === 'partially_delivered' && ! $hasNewItems) {
                $deliveredGross = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->unit_price ?? 0) * (int) $i->delivered_quantity);
                $deliveredCost = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->delivered_quantity);
                $appliedDiscount = $gross > 0 ? $discount * ($deliveredGross / $gross) : 0.0;
                $appliedShipping = $gross > 0 ? $shippingFee * ($deliveredGross / $gross) : 0.0;
                $effectiveNet = max(0.0, $deliveredGross - $appliedDiscount) + $appliedShipping;
                $effectiveCost = $deliveredCost;
                $commStatus = $deliveredGross > 0 ? 'delivered' : $status;
            } else {
                $effectiveNet = max(0.0, $gross - $discount) + $shippingFee;
                $effectiveCost = $totalCost;
                $commStatus = $status;
            }

            $commissionAmount = $this->computeCommissionAmount(
                $commStatus,
                $personnelId,
                $effectiveNet,
                $effectiveCost,
                $commissionRate,
                $data['commission_amount'] ?? null
            );
            $secondaryCommissionAmount = $this->computeCommissionAmount(
                $commStatus,
                $secondaryPersonnelId,
                $effectiveNet,
                $effectiveCost,
                $secondaryCommissionRate,
                $data['secondary_commission_amount'] ?? null
            );

            $affectedDeliveryIds = [];
            $orderedAtValue = $data['ordered_at'] ?? $order->ordered_at;
            $orderUpdates = [
                'customer_id' => (int) ($data['customer_id'] ?? $order->customer_id),
                'personnel_id' => $personnelId,
                'secondary_personnel_id' => $secondaryPersonnelId,
                'ordered_at' => $orderedAtValue,
                'status' => $status,
                'stock_deducted' => $stockDeducted,
                'order_discount' => $discount,
                'shipping_fee' => $shippingFee,
                'price_type' => $priceType,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
                'secondary_commission_rate' => $secondaryCommissionRate,
                'secondary_commission_amount' => $secondaryCommissionAmount,
            ];
            if ($status === 'delivered') {
                $fallbackOrdered = trim((string) $orderedAtValue) !== '' && strtoupper((string) $orderedAtValue) !== 'N/A'
                    ? $orderedAtValue
                    : now()->toDateString();
                $orderUpdates['delivered_at'] = $data['delivered_at'] ?? ($order->delivered_at ?: $fallbackOrdered);
            } elseif (! in_array($status, ['delivered', 'partially_delivered'], true)) {
                $orderUpdates['delivered_at'] = null;
            }
            if (! in_array($status, ['delivered', 'partially_delivered'], true)) {
                $affectedDeliveryIds = $this->collectAffectedDeliveryIds($order);
                $order->deliveryOrderItems()->delete();
                if ($this->shouldUnlinkDelivery($order, $status)) {
                    $orderUpdates['delivery_id'] = null;
                }
            }

            $order->update($orderUpdates);

            if (! empty($affectedDeliveryIds)) {
                $this->reconcileRevertedDeliveries($affectedDeliveryIds);
            }

            return $order->fresh(['customer', 'personnel', 'secondaryPersonnel', 'items.plant', 'items.lotAllocations.supplier']);
        });
    }

    public function updateStatus(Order $order, string $status, ?string $deliveredAt = null, array $staffOverrides = [], array $sourcingRows = [], bool $skipStockDeduction = false): Order
    {
        return DB::transaction(function () use ($order, $status, $deliveredAt, $staffOverrides, $sourcingRows, $skipStockDeduction): Order {
            $order->load('items.plant', 'items.lotAllocations.stockLot', 'personnel', 'secondaryPersonnel', 'delivery');

            $stockDeducted = (bool) $order->stock_deducted;
            $affectedDeliveryIds = [];

            if ($status === 'delivered') {
                $needByPlant = [];
                foreach ($order->items as $item) {
                    if (! $item->plant) {
                        continue;
                    }
                    $qty = (int) $item->quantity;
                    $alreadyDelivered = $stockDeducted ? (int) $item->delivered_quantity : 0;
                    $remaining = max(0, $qty - $alreadyDelivered);
                    if ($remaining > 0) {
                        $pid = (int) $item->plant_id;
                        $needByPlant[$pid] = ($needByPlant[$pid] ?? 0) + $remaining;
                    }
                }

                $sourcedQtyByPlant = [];
                $sourcedCostByPlant = [];
                foreach ($sourcingRows as $row) {
                    $pid = (int) ($row['plant_id'] ?? 0);
                    $sid = (int) ($row['supplier_id'] ?? 0);
                    $sQty = (int) ($row['quantity'] ?? 0);
                    $sUnitCost = round(max(0.0, (float) ($row['unit_cost'] ?? 0)), 2);
                    if ($pid <= 0 || $sid <= 0 || $sQty <= 0) {
                        continue;
                    }
                    $sourcedQtyByPlant[$pid] = ($sourcedQtyByPlant[$pid] ?? 0) + $sQty;
                    $sourcedCostByPlant[$pid] = ($sourcedCostByPlant[$pid] ?? 0.0) + round($sQty * $sUnitCost, 2);

                    $maxNeeded = $needByPlant[$pid] ?? 0;
                    if ($maxNeeded <= 0 || $sourcedQtyByPlant[$pid] > $maxNeeded) {
                        throw ValidationException::withMessages([
                            'sourcing' => 'Total sourced quantity across suppliers cannot exceed the plant quantity needed for this order.',
                        ]);
                    }
                }

                if (! $skipStockDeduction && $order->status !== 'delivered' && $needByPlant !== []) {
                    $this->assertStockResolvedForPlants(
                        $needByPlant,
                        $sourcedQtyByPlant,
                        'Assign external supplier(s) below or restock first before marking this order delivered.'
                    );
                }

                $remainingSourcedQtyByPlant = $sourcedQtyByPlant;
                $remainingSourcedCostByPlant = $sourcedCostByPlant;

                foreach ($order->items as $item) {
                    if (! $item->plant) {
                        continue;
                    }
                    $qty = (int) $item->quantity;
                    $alreadyDelivered = $stockDeducted ? (int) $item->delivered_quantity : 0;
                    $remaining = max(0, $qty - $alreadyDelivered);

                    if ($remaining > 0) {
                        $pid = (int) $item->plant_id;
                        $availSourcedQty = (int) ($remainingSourcedQtyByPlant[$pid] ?? 0);
                        $sourcedForItem = min($remaining, $availSourcedQty);
                        $sourcedCostForItem = 0.0;
                        if ($sourcedForItem > 0 && $availSourcedQty > 0) {
                            $availSourcedCost = (float) ($remainingSourcedCostByPlant[$pid] ?? 0.0);
                            $sourcedCostForItem = $sourcedForItem >= $availSourcedQty
                                ? $availSourcedCost
                                : round($availSourcedCost * ($sourcedForItem / $availSourcedQty), 2);
                            $remainingSourcedQtyByPlant[$pid] = $availSourcedQty - $sourcedForItem;
                            $remainingSourcedCostByPlant[$pid] = max(0.0, round($availSourcedCost - $sourcedCostForItem, 2));
                        }

                        $ownNeededForItem = max(0, $remaining - $sourcedForItem);
                        $fallbackCost = (float) ($item->plant->cost_price ?? 0);
                        $fifo = (! $skipStockDeduction && $ownNeededForItem > 0)
                            ? $this->stockLots->consumeFifo($item->plant, $ownNeededForItem)
                            : ['deducted_qty' => 0, 'total_cost' => 0.0, 'allocations' => []];
                        $unfulfilledOwn = max(0, $ownNeededForItem - $fifo['deducted_qty']);
                        $newDeltaCost = $fifo['total_cost'] + ($unfulfilledOwn * $fallbackCost) + $sourcedCostForItem;
                        $prevCostTotal = $alreadyDelivered * (float) ($item->cost_price ?? $fallbackCost);
                        $blendedUnitCost = $qty > 0 ? round(($prevCostTotal + $newDeltaCost) / $qty, 2) : $fallbackCost;

                        $item->update([
                            'delivered_quantity' => $qty,
                            'stock_deducted_qty' => ($skipStockDeduction && $alreadyDelivered === 0)
                                ? 0
                                : (int) ($item->stock_deducted_qty ?? 0) + $fifo['deducted_qty'],
                            'cost_price' => $blendedUnitCost,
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
                    } elseif ((int) $item->delivered_quantity !== $qty) {
                        $item->update(['delivered_quantity' => $qty]);
                    }
                }
                $stockDeducted = true;
                $order->load('items.plant');
            } elseif ($status !== 'partially_delivered') {
                foreach ($order->items as $item) {
                    if ($stockDeducted || (int) ($item->stock_deducted_qty ?? 0) > 0 || $item->lotAllocations->isNotEmpty()) {
                        $this->stockLots->restoreAllocations($item);
                    }
                    $item->update([
                        'delivered_quantity' => 0,
                        'stock_deducted_qty' => 0,
                        'cost_price' => $item->plant?->cost_price,
                    ]);
                }
                $affectedDeliveryIds = $this->collectAffectedDeliveryIds($order);
                $order->deliveryOrderItems()->delete();
                $stockDeducted = false;
                $order->load('items.plant');
            }

            $priceTypeChangedToPickup = false;
            if ($status === 'will_pickup' && $order->price_type !== 'pickup') {
                foreach ($order->items as $item) {
                    if (! $item->plant || $item->is_freebie) {
                        continue;
                    }
                    $baseUnit = $this->resolveUnitPrice($item->plant, 'pickup');
                    $itemDisc = max(0.0, (float) ($item->item_discount ?? 0));
                    $item->update([
                        'unit_price' => max(0.0, round($baseUnit - $itemDisc, 2)),
                    ]);
                }
                $order->load('items.plant');
                $priceTypeChangedToPickup = true;
            }

            $isPartialStatus = $status === 'partially_delivered';
            $realizedMetrics = in_array($status, ['delivered', 'partially_delivered'], true)
                ? $this->computeRealizedProfitMetrics($order, $isPartialStatus)
                : ['delivered_qty' => 0, 'net_total' => 0.0, 'total_cost' => 0.0, 'order_profit' => 0.0];
            $netTotal = $realizedMetrics['net_total'];
            $totalCost = $realizedMetrics['total_cost'];
            $hasRealizedDelivery = $status === 'delivered' || ($isPartialStatus && $realizedMetrics['delivered_qty'] > 0);

            $primaryStaffOverridden = false;
            $personnelId = $order->personnel_id;
            $commissionRate = $this->resolveOrderCommissionRate($order, false);
            if (array_key_exists('personnel_id', $staffOverrides)) {
                $nextPid = ! empty($staffOverrides['personnel_id']) ? (int) $staffOverrides['personnel_id'] : null;
                if ($nextPid !== $personnelId) {
                    $primaryStaffOverridden = true;
                }
                $personnelId = $nextPid;
                if (array_key_exists('commission_rate', $staffOverrides) && $staffOverrides['commission_rate'] !== null && $staffOverrides['commission_rate'] !== '') {
                    $nextRate = $this->resolvePersonnelCommissionRate($personnelId, $staffOverrides['commission_rate']);
                    if (abs($nextRate - $commissionRate) > 0.00001) {
                        $primaryStaffOverridden = true;
                    }
                    $commissionRate = $nextRate;
                } elseif ($primaryStaffOverridden) {
                    $commissionRate = $this->resolvePersonnelCommissionRate($personnelId, null);
                }
            } elseif (array_key_exists('commission_rate', $staffOverrides) && $staffOverrides['commission_rate'] !== null && $staffOverrides['commission_rate'] !== '') {
                $nextRate = $this->resolvePersonnelCommissionRate($personnelId, $staffOverrides['commission_rate']);
                if (abs($nextRate - $commissionRate) > 0.00001) {
                    $primaryStaffOverridden = true;
                }
                $commissionRate = $nextRate;
            }

            $secondaryStaffOverridden = false;
            $secondaryPersonnelId = $order->secondary_personnel_id;
            $secondaryCommissionRate = $this->resolveOrderCommissionRate($order, true);
            if (array_key_exists('secondary_personnel_id', $staffOverrides)) {
                $nextSpid = ! empty($staffOverrides['secondary_personnel_id']) ? (int) $staffOverrides['secondary_personnel_id'] : null;
                if ($nextSpid !== null && $nextSpid === $personnelId) {
                    $nextSpid = null;
                }
                if ($nextSpid !== $secondaryPersonnelId) {
                    $secondaryStaffOverridden = true;
                }
                $secondaryPersonnelId = $nextSpid;
                if ($secondaryPersonnelId === null) {
                    $secondaryCommissionRate = 0.0;
                } elseif (array_key_exists('secondary_commission_rate', $staffOverrides) && $staffOverrides['secondary_commission_rate'] !== null && $staffOverrides['secondary_commission_rate'] !== '') {
                    $nextSRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $staffOverrides['secondary_commission_rate'], true);
                    if (abs($nextSRate - $secondaryCommissionRate) > 0.00001) {
                        $secondaryStaffOverridden = true;
                    }
                    $secondaryCommissionRate = $nextSRate;
                } elseif ($secondaryStaffOverridden) {
                    $secondaryCommissionRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, null, true);
                }
            } elseif (array_key_exists('secondary_commission_rate', $staffOverrides) && $staffOverrides['secondary_commission_rate'] !== null && $staffOverrides['secondary_commission_rate'] !== '' && $secondaryPersonnelId !== null) {
                $nextSRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $staffOverrides['secondary_commission_rate'], true);
                if (abs($nextSRate - $secondaryCommissionRate) > 0.00001) {
                    $secondaryStaffOverridden = true;
                }
                $secondaryCommissionRate = $nextSRate;
            }

            if ($hasRealizedDelivery) {
                if ($personnelId !== null) {
                    $commissionAmount = (! $primaryStaffOverridden && $status === 'delivered' && $order->status === 'delivered' && (float) $order->commission_amount > 0)
                        ? (float) $order->commission_amount
                        : $this->computeCommissionAmount('delivered', $personnelId, $netTotal, $totalCost, $commissionRate, null);
                } else {
                    $commissionAmount = ($primaryStaffOverridden || $isPartialStatus) ? 0.0 : (float) ($order->commission_amount ?? 0);
                }

                if ($secondaryPersonnelId !== null) {
                    $secondaryCommissionAmount = (! $secondaryStaffOverridden && $status === 'delivered' && $order->status === 'delivered' && (float) $order->secondary_commission_amount > 0)
                        ? (float) $order->secondary_commission_amount
                        : $this->computeCommissionAmount('delivered', $secondaryPersonnelId, $netTotal, $totalCost, $secondaryCommissionRate, null);
                } else {
                    $secondaryCommissionAmount = 0.0;
                }
            } else {
                $commissionAmount = 0.0;
                $secondaryCommissionAmount = 0.0;
            }

            $statusUpdates = [
                'status' => $status,
                'stock_deducted' => $stockDeducted,
                'personnel_id' => $personnelId,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
                'secondary_personnel_id' => $secondaryPersonnelId,
                'secondary_commission_rate' => $secondaryCommissionRate,
                'secondary_commission_amount' => $secondaryCommissionAmount,
            ];
            if ($priceTypeChangedToPickup) {
                $statusUpdates['price_type'] = 'pickup';
            }
            if ($status === 'delivered') {
                $effectiveDeliveredAt = trim((string) ($deliveredAt ?? '')) ?: ($order->delivered_at ?: now()->toDateString());
                $statusUpdates['delivered_at'] = $effectiveDeliveredAt;
                $rawOrderedAt = trim((string) $order->ordered_at);
                if ($rawOrderedAt === '' || strtoupper($rawOrderedAt) === 'N/A') {
                    $statusUpdates['ordered_at'] = $effectiveDeliveredAt;
                }
            } elseif ($status !== 'partially_delivered') {
                $statusUpdates['delivered_at'] = null;
            }
            if (! in_array($status, ['delivered', 'partially_delivered'], true) && $this->shouldUnlinkDelivery($order, $status)) {
                $statusUpdates['delivery_id'] = null;
            }

            $order->update($statusUpdates);

            if (! empty($affectedDeliveryIds)) {
                $this->reconcileRevertedDeliveries($affectedDeliveryIds);
            }

            return $order->fresh();
        });
    }

    public function recordPartialDelivery(Order $order, array $deliveredByItemId): Order
    {
        return DB::transaction(function () use ($order, $deliveredByItemId): Order {
            $order->load('items.plant', 'items.lotAllocations.stockLot', 'personnel', 'secondaryPersonnel', 'delivery');
            $affectedDeliveryIds = [];

            // Pre-check stock availability for any net increases in delivered quantities
            $netIncreaseByPlant = [];
            foreach ($order->items as $item) {
                $maxQty = (int) $item->quantity;
                $target = array_key_exists($item->id, $deliveredByItemId)
                    ? max(0, min($maxQty, (int) $deliveredByItemId[$item->id]))
                    : (int) $item->delivered_quantity;
                $current = (int) $item->delivered_quantity;
                if ($target > $current && $item->plant) {
                    $pid = (int) $item->plant_id;
                    $netIncreaseByPlant[$pid] = ($netIncreaseByPlant[$pid] ?? 0) + ($target - $current);
                }
            }
            if ($netIncreaseByPlant !== []) {
                $this->assertStockResolvedForPlants(
                    $netIncreaseByPlant,
                    [],
                    'Restock first or use Mark Delivered / Delivery Schedules to assign external supplier(s).'
                );
            }

            foreach ($order->items as $item) {
                $maxQty = (int) $item->quantity;
                $target = array_key_exists($item->id, $deliveredByItemId)
                    ? max(0, min($maxQty, (int) $deliveredByItemId[$item->id]))
                    : (int) $item->delivered_quantity;
                $current = (int) $item->delivered_quantity;

                if ($target > $current && $item->plant) {
                    $delta = $target - $current;
                    $fallbackCost = (float) ($item->plant->cost_price ?? 0);
                    $fifo = $this->stockLots->consumeFifo($item->plant, $delta);
                    $unfulfilled = max(0, $delta - $fifo['deducted_qty']);
                    $deltaCostTotal = $fifo['total_cost'] + ($unfulfilled * $fallbackCost);
                    $prevCostTotal = $current * (float) ($item->cost_price ?? $fallbackCost);
                    $blendedUnitCost = $target > 0 ? round(($prevCostTotal + $deltaCostTotal) / $target, 2) : $fallbackCost;

                    $item->update([
                        'delivered_quantity' => $target,
                        'stock_deducted_qty' => (int) ($item->stock_deducted_qty ?? 0) + $fifo['deducted_qty'],
                        'cost_price' => $blendedUnitCost,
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
                } elseif ($target < $current) {
                    $delta = $current - $target;
                    $restored = $this->stockLots->restorePartialAllocations($item, $delta);
                    $nextUnitCost = $item->cost_price;
                    if ($target === 0) {
                        $nextUnitCost = $item->plant?->cost_price;
                    } else {
                        $remainingAllocs = $item->lotAllocations()->get();
                        if ($remainingAllocs->isNotEmpty()) {
                            $allocQty = (int) $remainingAllocs->sum('quantity');
                            $allocCost = (float) $remainingAllocs->sum(fn ($a) => (int) $a->quantity * (float) $a->unit_cost);
                            $fallbackCost = (float) ($item->plant?->cost_price ?? $item->cost_price ?? 0);
                            $unallocated = max(0, $target - $allocQty);
                            $nextUnitCost = round(($allocCost + ($unallocated * $fallbackCost)) / $target, 2);
                        }
                    }
                    $item->update([
                        'delivered_quantity' => $target,
                        'stock_deducted_qty' => max(0, (int) ($item->stock_deducted_qty ?? 0) - $restored),
                        'cost_price' => $nextUnitCost,
                    ]);
                }
            }

            $order->refresh()->load('items.plant', 'personnel', 'secondaryPersonnel');

            $totalOrdered = (int) $order->items->sum('quantity');
            $totalDelivered = (int) $order->items->sum('delivered_quantity');

            if ($totalDelivered >= $totalOrdered && $totalOrdered > 0) {
                $nextStatus = 'delivered';
                $stockDeducted = true;
            } elseif ($totalDelivered > 0) {
                $nextStatus = 'partially_delivered';
                $stockDeducted = true;
            } else {
                $nextStatus = $order->status === 'will_pickup' ? 'will_pickup' : 'waiting_delivery';
                $stockDeducted = false;
            }

            $metrics = $this->computeRealizedProfitMetrics($order, true);
            $commissionRate = $this->resolveOrderCommissionRate($order, false);
            $secondaryCommissionRate = $this->resolveOrderCommissionRate($order, true);

            $commissionAmount = $totalDelivered > 0
                ? $this->computeCommissionAmount('delivered', $order->personnel_id, $metrics['net_total'], $metrics['total_cost'], $commissionRate, null)
                : 0.0;
            $secondaryCommissionAmount = $totalDelivered > 0
                ? $this->computeCommissionAmount('delivered', $order->secondary_personnel_id, $metrics['net_total'], $metrics['total_cost'], $secondaryCommissionRate, null)
                : 0.0;

            $updates = [
                'status' => $nextStatus,
                'stock_deducted' => $stockDeducted,
                'commission_amount' => $commissionAmount,
                'secondary_commission_amount' => $secondaryCommissionAmount,
            ];

            if ($nextStatus === 'delivered') {
                $updates['delivered_at'] = $order->delivered_at ?: now()->toDateString();
            } elseif ($totalDelivered === 0) {
                $updates['delivered_at'] = null;
            }

            if ($nextStatus === 'partially_delivered' && $order->delivery_id) {
                $delivery = Delivery::find($order->delivery_id);
                if (! $delivery || $delivery->status === 'completed') {
                    $updates['delivery_id'] = null;
                }
            } elseif ($totalDelivered === 0) {
                $affectedDeliveryIds = $this->collectAffectedDeliveryIds($order);
                $order->deliveryOrderItems()->delete();
                if ($this->shouldUnlinkDelivery($order, $nextStatus)) {
                    $updates['delivery_id'] = null;
                }
            }

            $order->update($updates);

            if (! empty($affectedDeliveryIds)) {
                $this->reconcileRevertedDeliveries($affectedDeliveryIds);
            }

            return $order->fresh(['customer', 'personnel', 'secondaryPersonnel', 'items.plant', 'items.lotAllocations.supplier']);
        });
    }

    public function closePartialOrder(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $order->load('items.plant', 'items.lotAllocations.stockLot', 'personnel', 'secondaryPersonnel');

            $totalDelivered = (int) $order->items->sum('delivered_quantity');
            if ($totalDelivered <= 0) {
                throw ValidationException::withMessages([
                    'order' => 'Cannot close order because no plants have been marked delivered yet.',
                ]);
            }

            foreach ($order->items as $item) {
                $delivered = (int) $item->delivered_quantity;
                if ($delivered <= 0) {
                    if ($item->lotAllocations->isNotEmpty()) {
                        $this->stockLots->restoreAllocations($item);
                    }
                    $item->delete();
                } elseif ($delivered < (int) $item->quantity) {
                    $item->update(['quantity' => $delivered]);
                }
            }

            $order->refresh()->load('items.plant', 'personnel', 'secondaryPersonnel');

            $metrics = $this->computeRealizedProfitMetrics($order, false);
            $commissionRate = $this->resolveOrderCommissionRate($order, false);
            $secondaryCommissionRate = $this->resolveOrderCommissionRate($order, true);

            $commissionAmount = $order->personnel_id !== null
                ? $this->computeCommissionAmount('delivered', $order->personnel_id, $metrics['net_total'], $metrics['total_cost'], $commissionRate, null)
                : (float) ($order->commission_amount ?? 0);
            $secondaryCommissionAmount = $order->secondary_personnel_id !== null
                ? $this->computeCommissionAmount('delivered', $order->secondary_personnel_id, $metrics['net_total'], $metrics['total_cost'], $secondaryCommissionRate, null)
                : 0.0;

            $order->update([
                'status' => 'delivered',
                'delivered_at' => $order->delivered_at ?: now()->toDateString(),
                'stock_deducted' => true,
                'commission_amount' => $commissionAmount,
                'secondary_commission_amount' => $secondaryCommissionAmount,
            ]);

            return $order->fresh(['customer', 'personnel', 'secondaryPersonnel', 'items.plant', 'items.lotAllocations.supplier']);
        });
    }

    /**
     * Resolve the commission rate saved on an order (respecting custom per-order overrides),
     * falling back to the assigned staff member's default commission rate.
     */
    public function resolveOrderCommissionRate(Order $order, bool $secondary = false): float
    {
        if ($secondary) {
            if ($order->secondary_personnel_id === null) {
                return 0.0;
            }
            if ($order->secondary_commission_rate !== null && $order->secondary_commission_rate !== '') {
                return max(0.0, min(1.0, (float) $order->secondary_commission_rate));
            }

            return max(0.0, min(1.0, (float) ($order->secondaryPersonnel?->default_commission_rate ?? 0.0)));
        }

        if ($order->personnel_id === null) {
            return 0.0;
        }
        if ($order->commission_rate !== null && $order->commission_rate !== '') {
            return max(0.0, min(1.0, (float) $order->commission_rate));
        }

        return max(0.0, min(1.0, (float) ($order->personnel?->default_commission_rate ?? 0.10)));
    }

    /**
     * Compute realized order sales, plant cost, and profit strictly from delivered quantities
     * (applying proportional order discounts for partial deliveries).
     *
     * @return array{delivered_qty: int, net_total: float, total_cost: float, order_profit: float}
     */
    public function computeRealizedProfitMetrics(Order $order, bool $useDeliveredQty = false): array
    {
        $order->loadMissing('items.plant');

        $fullGross = (float) $order->items->sum(
            fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
        );
        $effectiveGross = (float) $order->items->sum(
            fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * ($useDeliveredQty ? (int) $i->delivered_quantity : (int) $i->quantity)
        );
        $effectiveCost = (float) $order->items->sum(
            fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * ($useDeliveredQty ? (int) $i->delivered_quantity : (int) $i->quantity)
        );
        $deliveredQty = (int) $order->items->sum(
            fn (OrderItem $i) => $useDeliveredQty ? (int) $i->delivered_quantity : (int) $i->quantity
        );

        $discount = (float) ($order->order_discount ?? 0);
        $appliedDiscount = $useDeliveredQty
            ? ($fullGross > 0 ? $discount * ($effectiveGross / $fullGross) : 0.0)
            : $discount;
        $shippingFee = max(0.0, (float) ($order->shipping_fee ?? 0));
        $appliedShipping = $useDeliveredQty
            ? ($fullGross > 0 ? $shippingFee * ($effectiveGross / $fullGross) : 0.0)
            : $shippingFee;
        $netTotal = max(0.0, $effectiveGross - $appliedDiscount) + $appliedShipping;
        $orderProfit = max(0.0, $netTotal - $effectiveCost);

        return [
            'delivered_qty' => $deliveredQty,
            'net_total' => $netTotal,
            'total_cost' => $effectiveCost,
            'order_profit' => $orderProfit,
        ];
    }

    public function resolvePersonnelCommissionRate(?int $personnelId, mixed $explicitRate = null, bool $allowZeroDefault = false): float
    {
        if ($explicitRate !== null && $explicitRate !== '') {
            return max(0.0, min(1.0, (float) $explicitRate));
        }

        if ($personnelId !== null) {
            $person = Personnel::find($personnelId);
            if ($person) {
                $defaultRate = max(0.0, min(1.0, (float) ($person->default_commission_rate ?? 0.10)));

                return $allowZeroDefault || $defaultRate > 0.0 ? $defaultRate : 0.10;
            }
        }

        return $allowZeroDefault ? 0.0 : 0.10;
    }

    /**
     * Block delivery completion whenever any plant being delivered exceeds available own stock + external supplier sourcing.
     *
     * @param  array<int, int>  $needByPlant
     * @param  array<int, int>  $sourcedQtyByPlant
     */
    public function assertStockResolvedForPlants(array $needByPlant, array $sourcedQtyByPlant = [], string $actionHint = ''): void
    {
        $plantIds = array_values(array_unique(array_filter(array_map('intval', array_keys($needByPlant)), fn (int $id) => $id > 0)));
        if ($plantIds === []) {
            return;
        }

        $plants = Plant::query()->whereIn('id', $plantIds)->get(['id', 'name', 'stock_quantity'])->keyBy('id');
        $shortages = [];

        foreach ($needByPlant as $pid => $rawNeed) {
            $need = max(0, (int) $rawNeed);
            if ($need <= 0) {
                continue;
            }
            $plant = $plants->get((int) $pid);
            $availableStock = max(0, (int) ($plant?->stock_quantity ?? 0));
            $sourced = min($need, max(0, (int) ($sourcedQtyByPlant[(int) $pid] ?? 0)));
            $unresolved = max(0, $need - $availableStock - $sourced);

            if ($unresolved > 0) {
                $name = $plant?->name ?? "Plant #{$pid}";
                $detail = $sourced > 0
                    ? "{$name} (need {$need}, stock {$availableStock}, sourced {$sourced} — {$unresolved} unresolved)"
                    : "{$name} (need {$need}, stock {$availableStock} — {$unresolved} short)";
                $shortages[] = $detail;
            }
        }

        if ($shortages !== []) {
            $hint = trim($actionHint) !== '' ? ' '.trim($actionHint) : '';

            throw ValidationException::withMessages([
                'sourcing' => 'Cannot mark delivered until all short-stock / 0-stock plant suppliers are resolved: '.implode('; ', $shortages).'.'.$hint,
            ]);
        }
    }

    public function computeCommissionAmount(
        string $status,
        ?int $personnelId,
        float $netTotal,
        float $totalCost,
        float $commissionRate,
        mixed $explicitAmount = null,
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

        $orderProfit = max(0.0, $netTotal - $totalCost);

        return round($orderProfit * $commissionRate, 2);
    }

    public function deleteOrder(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $order->load('items.plant', 'items.lotAllocations.stockLot', 'delivery');
            foreach ($order->items as $item) {
                if ($order->stock_deducted || (int) ($item->stock_deducted_qty ?? 0) > 0 || $item->lotAllocations->isNotEmpty()) {
                    $this->stockLots->restoreAllocations($item);
                }
            }
            $affectedDeliveryIds = $this->collectAffectedDeliveryIds($order);
            $order->delete();

            if (! empty($affectedDeliveryIds)) {
                $this->reconcileRevertedDeliveries($affectedDeliveryIds);
            }
        });
    }

    /**
     * Collect distinct delivery IDs linked directly to this order or its trip line items.
     *
     * @return array<int, int>
     */
    private function collectAffectedDeliveryIds(Order $order): array
    {
        $ids = $order->deliveryOrderItems()->pluck('delivery_id')->all();
        if ($order->delivery_id !== null) {
            $ids[] = $order->delivery_id;
        }

        return array_values(array_unique(array_filter(array_map('intval', $ids), fn (int $id) => $id > 0)));
    }

    /**
     * Unlink the order from a completed trip or when moving to cancelled/will_pickup.
     */
    private function shouldUnlinkDelivery(Order $order, string $nextStatus): bool
    {
        return $order->delivery_id !== null
            && ($order->delivery?->status === 'completed' || in_array($nextStatus, ['cancelled', 'will_pickup'], true));
    }

    /**
     * Cancel completed deliveries that no longer have any remaining delivered items or orders.
     *
     * @param  array<int, int>  $deliveryIds
     */
    private function reconcileRevertedDeliveries(array $deliveryIds): void
    {
        foreach ($deliveryIds as $deliveryId) {
            $delivery = Delivery::find($deliveryId);
            if (! $delivery || $delivery->status !== 'completed') {
                continue;
            }

            $hasTripItems = DeliveryOrderItem::query()
                ->where('delivery_id', $delivery->id)
                ->exists();
            $hasDeliveredOrders = Order::query()
                ->where('delivery_id', $delivery->id)
                ->whereIn('status', ['delivered', 'partially_delivered'])
                ->exists();

            if (! $hasTripItems && ! $hasDeliveredOrders) {
                $delivery->update([
                    'status' => 'cancelled',
                    'completed_at' => null,
                ]);
            }
        }
    }
}
