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
            $personnelId = ! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null;
            $commissionRate = $this->resolvePersonnelCommissionRate($personnelId, $data['commission_rate'] ?? null);
            $secondaryPersonnelId = ! empty($data['secondary_personnel_id']) ? (int) $data['secondary_personnel_id'] : null;
            if ($secondaryPersonnelId !== null && $secondaryPersonnelId === $personnelId) {
                $secondaryPersonnelId = null;
            }
            $secondaryCommissionRate = $secondaryPersonnelId !== null
                ? $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $data['secondary_commission_rate'] ?? null)
                : 0.0;
            $status = (string) ($data['status'] ?? 'will_order');
            $shouldDeductStock = $status === 'delivered';

            $rawItems = is_array($data['items'] ?? null) ? $data['items'] : [];
            $plantIds = collect($rawItems)->pluck('plant_id')->unique()->all();
            $plants = Plant::query()->whereIn('id', $plantIds)->get()->keyBy('id');

            $gross = 0.0;
            $totalCost = 0.0;
            $preparedItems = [];

            foreach ($rawItems as $item) {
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
                    'delivered_quantity' => $shouldDeductStock ? $qty : 0,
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
            $secondaryCommissionAmount = $this->computeCommissionAmount(
                $status,
                $secondaryPersonnelId,
                $netTotal,
                $totalCost,
                $secondaryCommissionRate,
                $data['secondary_commission_amount'] ?? null
            );

            $orderedAt = $data['ordered_at'] ?: now()->toDateString();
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
                $secondaryCommissionRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $data['secondary_commission_rate']);
            } elseif ($secondaryPersonnelId !== $order->secondary_personnel_id) {
                $secondaryCommissionRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, null);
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

                $gross = 0.0;
                $totalCost = 0.0;
                foreach ($rawItems as $item) {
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
                        'delivered_quantity' => $shouldDeductStock ? $qty : 0,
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
                $effectiveNet = max(0.0, $deliveredGross - $appliedDiscount);
                $effectiveCost = $deliveredCost;
                $commStatus = $deliveredGross > 0 ? 'delivered' : $status;
            } else {
                $effectiveNet = max(0.0, $gross - $discount);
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

    public function updateStatus(Order $order, string $status, ?string $deliveredAt = null, array $staffOverrides = []): Order
    {
        return DB::transaction(function () use ($order, $status, $deliveredAt, $staffOverrides): Order {
            $order->load('items.plant', 'items.lotAllocations.stockLot', 'personnel', 'secondaryPersonnel', 'delivery');

            $stockDeducted = (bool) $order->stock_deducted;
            $affectedDeliveryIds = [];

            if ($status === 'delivered') {
                foreach ($order->items as $item) {
                    if (! $item->plant) {
                        continue;
                    }
                    $qty = (int) $item->quantity;
                    $alreadyDelivered = $stockDeducted ? (int) $item->delivered_quantity : 0;
                    $remaining = max(0, $qty - $alreadyDelivered);

                    if ($remaining > 0) {
                        $fallbackCost = (float) ($item->plant->cost_price ?? 0);
                        $fifo = $this->stockLots->consumeFifo($item->plant, $remaining);
                        $unfulfilled = max(0, $remaining - $fifo['deducted_qty']);
                        $newDeltaCost = $fifo['total_cost'] + ($unfulfilled * $fallbackCost);
                        $prevCostTotal = $alreadyDelivered * (float) ($item->cost_price ?? $fallbackCost);
                        $blendedUnitCost = $qty > 0 ? round(($prevCostTotal + $newDeltaCost) / $qty, 2) : $fallbackCost;

                        $item->update([
                            'delivered_quantity' => $qty,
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
                    if (! $item->plant) {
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

            $gross = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity);
            $totalCost = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity);
            $netTotal = max(0.0, $gross - (float) ($order->order_discount ?? 0));

            $primaryStaffOverridden = false;
            $personnelId = $order->personnel_id;
            $commissionRate = (float) ($order->commission_rate ?? 0.10);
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
            $secondaryCommissionRate = (float) ($order->secondary_commission_rate ?? 0.0);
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
                    $nextSRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $staffOverrides['secondary_commission_rate']);
                    if (abs($nextSRate - $secondaryCommissionRate) > 0.00001) {
                        $secondaryStaffOverridden = true;
                    }
                    $secondaryCommissionRate = $nextSRate;
                } elseif ($secondaryStaffOverridden) {
                    $secondaryCommissionRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, null);
                }
            } elseif (array_key_exists('secondary_commission_rate', $staffOverrides) && $staffOverrides['secondary_commission_rate'] !== null && $staffOverrides['secondary_commission_rate'] !== '' && $secondaryPersonnelId !== null) {
                $nextSRate = $this->resolvePersonnelCommissionRate($secondaryPersonnelId, $staffOverrides['secondary_commission_rate']);
                if (abs($nextSRate - $secondaryCommissionRate) > 0.00001) {
                    $secondaryStaffOverridden = true;
                }
                $secondaryCommissionRate = $nextSRate;
            }

            if (in_array($status, ['delivered', 'partially_delivered'], true)) {
                if ($personnelId !== null) {
                    $commissionAmount = (! $primaryStaffOverridden && $order->status === 'delivered' && (float) $order->commission_amount > 0)
                        ? (float) $order->commission_amount
                        : $this->computeCommissionAmount('delivered', $personnelId, $netTotal, $totalCost, $commissionRate, null);
                } else {
                    $commissionAmount = $primaryStaffOverridden ? 0.0 : (float) ($order->commission_amount ?? 0);
                }

                if ($secondaryPersonnelId !== null) {
                    $secondaryCommissionAmount = (! $secondaryStaffOverridden && $order->status === 'delivered' && (float) $order->secondary_commission_amount > 0)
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
                    $item->update([
                        'delivered_quantity' => $target,
                        'stock_deducted_qty' => max(0, (int) ($item->stock_deducted_qty ?? 0) - $restored),
                        'cost_price' => $target === 0 ? $item->plant?->cost_price : $item->cost_price,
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

            $fullGross = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
            );
            $deliveredGross = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->delivered_quantity
            );
            $deliveredCost = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->delivered_quantity
            );
            $orderDiscount = (float) ($order->order_discount ?? 0);
            $appliedDiscount = $fullGross > 0 ? $orderDiscount * ($deliveredGross / $fullGross) : 0.0;
            $deliveredNet = max(0.0, $deliveredGross - $appliedDiscount);

            $commissionRate = $order->personnel?->role === 'family_helper' && (float) ($order->personnel->default_commission_rate ?? 0) <= 0.0
                ? 0.0
                : (float) ($order->commission_rate ?? $order->personnel?->default_commission_rate ?? 0.10);
            $secondaryCommissionRate = $order->secondaryPersonnel?->role === 'family_helper' && (float) ($order->secondaryPersonnel->default_commission_rate ?? 0) <= 0.0
                ? 0.0
                : (float) ($order->secondary_commission_rate ?? $order->secondaryPersonnel?->default_commission_rate ?? 0.0);

            $commissionAmount = $totalDelivered > 0
                ? $this->computeCommissionAmount('delivered', $order->personnel_id, $deliveredNet, $deliveredCost, $commissionRate, null)
                : 0.0;
            $secondaryCommissionAmount = $totalDelivered > 0
                ? $this->computeCommissionAmount('delivered', $order->secondary_personnel_id, $deliveredNet, $deliveredCost, $secondaryCommissionRate, null)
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

            $gross = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->unit_price ?? $i->plant?->price ?? 0) * (int) $i->quantity
            );
            $totalCost = (float) $order->items->sum(
                fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity
            );
            $netTotal = max(0.0, $gross - (float) ($order->order_discount ?? 0));
            $commissionRate = $order->personnel?->role === 'family_helper' && (float) ($order->personnel->default_commission_rate ?? 0) <= 0.0
                ? 0.0
                : (float) ($order->commission_rate ?? $order->personnel?->default_commission_rate ?? 0.10);
            $secondaryCommissionRate = $order->secondaryPersonnel?->role === 'family_helper' && (float) ($order->secondaryPersonnel->default_commission_rate ?? 0) <= 0.0
                ? 0.0
                : (float) ($order->secondary_commission_rate ?? $order->secondaryPersonnel?->default_commission_rate ?? 0.0);

            $commissionAmount = $order->commission_amount > 0
                ? (float) $order->commission_amount
                : $this->computeCommissionAmount('delivered', $order->personnel_id, $netTotal, $totalCost, $commissionRate, null);
            $secondaryCommissionAmount = $order->secondary_commission_amount > 0
                ? (float) $order->secondary_commission_amount
                : $this->computeCommissionAmount('delivered', $order->secondary_personnel_id, $netTotal, $totalCost, $secondaryCommissionRate, null);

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

    public function resolvePersonnelCommissionRate(?int $personnelId, mixed $explicitRate = null): float
    {
        if ($explicitRate !== null && $explicitRate !== '') {
            return max(0.0, min(1.0, (float) $explicitRate));
        }

        if ($personnelId !== null) {
            $person = Personnel::find($personnelId);
            if ($person) {
                return max(0.0, min(1.0, (float) ($person->default_commission_rate ?? 0.10)));
            }
        }

        return 0.10;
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
