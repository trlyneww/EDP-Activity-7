<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Plant;
use Illuminate\Support\Facades\DB;

class OrderService
{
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
                $costPrice = $plant->cost_price !== null ? (float) $plant->cost_price : null;

                $gross += $unitPrice * $qty;
                $totalCost += ($costPrice ?? 0.0) * $qty;
                $preparedItems[] = [
                    'plant' => $plant,
                    'plant_id' => $plant->id,
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'item_discount' => round($itemDiscount, 2),
                    'cost_price' => $costPrice,
                ];
            }

            $status = (string) ($data['status'] ?? 'will_order');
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
                'order_discount' => $discount,
                'price_type' => $priceType,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
            ]);

            foreach ($preparedItems as $item) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'plant_id' => $item['plant_id'],
                    'quantity' => $item['quantity'],
                    'unit_price' => $item['unit_price'],
                    'item_discount' => $item['item_discount'],
                    'cost_price' => $item['cost_price'],
                ]);

                $newStock = max(0, (int) $item['plant']->stock_quantity - $item['quantity']);
                $item['plant']->update(['stock_quantity' => $newStock]);
            }

            return $order->load(['customer', 'personnel', 'items.plant']);
        });
    }

    public function updateOrder(Order $order, array $data): Order
    {
        return DB::transaction(function () use ($order, $data): Order {
            $order->load('items.plant');

            $priceType = (string) ($data['price_type'] ?? $order->price_type ?? 'retail');
            $discount = (float) ($data['order_discount'] ?? $order->order_discount ?? 0);
            $personnelId = array_key_exists('personnel_id', $data)
                ? (! empty($data['personnel_id']) ? (int) $data['personnel_id'] : null)
                : $order->personnel_id;
            $commissionRate = (float) ($data['commission_rate'] ?? $order->commission_rate ?? 0.10);

            if (isset($data['items']) && is_array($data['items'])) {
                foreach ($order->items as $existingItem) {
                    if ($existingItem->plant) {
                        $existingItem->plant->increment('stock_quantity', (int) $existingItem->quantity);
                    }
                }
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
                    $costPrice = $plant->cost_price !== null ? (float) $plant->cost_price : null;

                    $gross += $unitPrice * $qty;
                    $totalCost += ($costPrice ?? 0.0) * $qty;

                    OrderItem::create([
                        'order_id' => $order->id,
                        'plant_id' => $plant->id,
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'item_discount' => round($itemDiscount, 2),
                        'cost_price' => $costPrice,
                    ]);

                    $newStock = max(0, (int) $plant->stock_quantity - $qty);
                    $plant->update(['stock_quantity' => $newStock]);
                }
            } else {
                $gross = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->unit_price ?? 0) * (int) $i->quantity);
                $totalCost = (float) $order->items->sum(fn (OrderItem $i) => (float) ($i->cost_price ?? $i->plant?->cost_price ?? 0) * (int) $i->quantity);
            }

            $status = (string) ($data['status'] ?? $order->status);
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
                'order_discount' => $discount,
                'price_type' => $priceType,
                'commission_rate' => $commissionRate,
                'commission_amount' => $commissionAmount,
            ]);

            return $order->fresh(['customer', 'personnel', 'items.plant']);
        });
    }

    public function updateStatus(Order $order, string $status): Order
    {
        $order->load('items.plant');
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
            'commission_amount' => $commissionAmount,
        ]);

        return $order->fresh();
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
            $order->load('items.plant');
            foreach ($order->items as $item) {
                if ($item->plant) {
                    $item->plant->increment('stock_quantity', (int) $item->quantity);
                }
            }
            $order->delete();
        });
    }
}
