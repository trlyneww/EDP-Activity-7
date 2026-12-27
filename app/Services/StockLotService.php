<?php

namespace App\Services;

use App\Models\InventoryStockLot;
use App\Models\OrderItem;
use App\Models\Plant;
use App\Models\PlantLossItem;

class StockLotService
{
    public function ensureOpeningLotReconciled(Plant $plant): void
    {
        $stock = max(0, (int) $plant->stock_quantity);
        if ($stock <= 0) {
            return;
        }

        $lotSum = (int) InventoryStockLot::query()
            ->where('plant_id', $plant->id)
            ->where('remaining_qty', '>', 0)
            ->sum('remaining_qty');

        $untracked = $stock - $lotSum;
        if ($untracked <= 0) {
            return;
        }

        $receivedAt = $plant->last_restocked_at
            ? $plant->last_restocked_at->toDateString()
            : '2026-01-01';

        InventoryStockLot::create([
            'plant_id' => $plant->id,
            'supplier_id' => null,
            'restock_item_id' => null,
            'source_label' => 'Opening Stock',
            'received_at' => $receivedAt,
            'initial_qty' => $untracked,
            'remaining_qty' => $untracked,
            'unit_cost' => round((float) ($plant->cost_price ?? 0), 2),
        ]);
    }

    public function createLot(
        Plant $plant,
        int $quantity,
        float $unitCost,
        ?int $supplierId,
        ?string $sourceLabel,
        string $receivedAt,
        ?int $restockItemId = null,
    ): InventoryStockLot {
        return InventoryStockLot::create([
            'plant_id' => $plant->id,
            'supplier_id' => $supplierId,
            'restock_item_id' => $restockItemId,
            'source_label' => $sourceLabel ?: 'Restock',
            'received_at' => $receivedAt,
            'initial_qty' => max(0, $quantity),
            'remaining_qty' => max(0, $quantity),
            'unit_cost' => round($unitCost, 2),
        ]);
    }

    public function syncManualStockChange(Plant $plant, int $oldQty, int $newQty): void
    {
        $delta = $newQty - $oldQty;
        if ($delta === 0) {
            return;
        }

        if ($delta > 0) {
            $this->createLot(
                $plant,
                $delta,
                (float) ($plant->cost_price ?? 0),
                null,
                'Inventory Adjustment',
                now()->toDateString(),
            );

            return;
        }

        $toReduce = abs($delta);
        $lots = InventoryStockLot::query()
            ->where('plant_id', $plant->id)
            ->where('remaining_qty', '>', 0)
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->get();

        foreach ($lots as $lot) {
            if ($toReduce <= 0) {
                break;
            }
            $take = min($toReduce, (int) $lot->remaining_qty);
            $lot->update(['remaining_qty' => (int) $lot->remaining_qty - $take]);
            $toReduce -= $take;
        }
    }

    /**
     * Consume up to $qtyNeeded units from oldest active FIFO lots.
     *
     * @return array{
     *     deducted_qty: int,
     *     total_cost: float,
     *     allocations: array<int, array{stock_lot_id: int, supplier_id: ?int, source_label: string, quantity: int, unit_cost: float}>
     * }
     */
    public function consumeFifo(Plant $plant, int $qtyNeeded): array
    {
        return $this->consumeSpecificLotFirst($plant, $qtyNeeded, null);
    }

    /**
     * Consume up to $qtyNeeded units, prioritizing $preferredLotId (if active on this plant) then oldest FIFO lots.
     *
     * @return array{
     *     deducted_qty: int,
     *     total_cost: float,
     *     allocations: array<int, array{stock_lot_id: int, supplier_id: ?int, source_label: string, quantity: int, unit_cost: float}>
     * }
     */
    public function consumeSpecificLotFirst(Plant $plant, int $qtyNeeded, ?int $preferredLotId = null): array
    {
        if ($qtyNeeded <= 0) {
            return ['deducted_qty' => 0, 'total_cost' => 0.0, 'allocations' => []];
        }

        $this->ensureOpeningLotReconciled($plant);

        $lots = InventoryStockLot::query()
            ->where('plant_id', $plant->id)
            ->where('remaining_qty', '>', 0)
            ->orderBy('received_at')
            ->orderBy('id')
            ->get();

        if ($preferredLotId !== null && $preferredLotId > 0) {
            $preferred = $lots->firstWhere('id', $preferredLotId);
            if ($preferred !== null) {
                $lots = collect([$preferred])
                    ->merge($lots->reject(fn (InventoryStockLot $l) => (int) $l->id === $preferredLotId))
                    ->values();
            }
        }

        $remaining = $qtyNeeded;
        $deducted = 0;
        $totalCost = 0.0;
        $allocations = [];

        foreach ($lots as $lot) {
            if ($remaining <= 0) {
                break;
            }

            $take = min($remaining, (int) $lot->remaining_qty);
            if ($take <= 0) {
                continue;
            }

            $lot->update(['remaining_qty' => (int) $lot->remaining_qty - $take]);
            $unitCost = round((float) $lot->unit_cost, 2);

            $deducted += $take;
            $totalCost += $take * $unitCost;
            $remaining -= $take;

            $allocations[] = [
                'stock_lot_id' => $lot->id,
                'supplier_id' => $lot->supplier_id,
                'source_label' => $lot->source_label ?? 'Opening Stock',
                'quantity' => $take,
                'unit_cost' => $unitCost,
            ];
        }

        if ($deducted > 0) {
            $plant->update([
                'stock_quantity' => max(0, (int) $plant->stock_quantity - $deducted),
            ]);
        }

        return [
            'deducted_qty' => $deducted,
            'total_cost' => round($totalCost, 2),
            'allocations' => $allocations,
        ];
    }

    public function restoreLossAllocations(PlantLossItem $item): int
    {
        $item->loadMissing(['lotAllocations.stockLot', 'plant']);

        $restored = 0;
        foreach ($item->lotAllocations as $alloc) {
            $qty = (int) $alloc->quantity;
            if ($qty <= 0) {
                continue;
            }

            if ($alloc->stockLot) {
                $alloc->stockLot->increment('remaining_qty', $qty);
            } elseif ($item->plant) {
                $this->createLot(
                    $item->plant,
                    $qty,
                    (float) $alloc->unit_cost,
                    $alloc->supplier_id,
                    $alloc->source_label ?? 'Restored Loss Stock',
                    now()->toDateString(),
                );
            }

            $restored += $qty;
        }

        if ($item->plant && $restored > 0) {
            $item->plant->increment('stock_quantity', $restored);
        }

        $item->lotAllocations()->delete();

        return $restored;
    }

    public function restoreAllocations(OrderItem $item): int
    {
        $item->loadMissing(['lotAllocations.stockLot', 'plant']);

        if ($item->lotAllocations->isNotEmpty()) {
            $restored = 0;
            foreach ($item->lotAllocations as $alloc) {
                $qty = (int) $alloc->quantity;
                if ($qty <= 0) {
                    continue;
                }

                if ($alloc->stockLot) {
                    $alloc->stockLot->increment('remaining_qty', $qty);
                } elseif ($item->plant) {
                    $this->createLot(
                        $item->plant,
                        $qty,
                        (float) $alloc->unit_cost,
                        $alloc->supplier_id,
                        $alloc->source_label ?? 'Restored Stock',
                        '2026-01-01',
                    );
                }

                $restored += $qty;
            }

            if ($item->plant && $restored > 0) {
                $item->plant->increment('stock_quantity', $restored);
            }

            $item->lotAllocations()->delete();

            return $restored;
        }

        $legacyRestore = (int) ($item->stock_deducted_qty ?? 0);
        if ($legacyRestore > 0 && $item->plant) {
            $item->plant->increment('stock_quantity', $legacyRestore);
            $this->createLot(
                $item->plant,
                $legacyRestore,
                (float) ($item->cost_price ?? $item->plant->cost_price ?? 0),
                null,
                'Opening Stock',
                '2026-01-01',
            );

            return $legacyRestore;
        }

        return 0;
    }

    public function restorePartialAllocations(OrderItem $item, int $qtyToRestore): int
    {
        if ($qtyToRestore <= 0) {
            return 0;
        }

        $item->loadMissing(['lotAllocations.stockLot', 'plant']);
        $remainingToRestore = $qtyToRestore;
        $restoredTotal = 0;

        // Restore newest allocations first (reverse of FIFO consumption)
        $allocations = $item->lotAllocations->sortByDesc('id')->values();
        foreach ($allocations as $alloc) {
            if ($remainingToRestore <= 0) {
                break;
            }
            $allocQty = (int) $alloc->quantity;
            if ($allocQty <= 0) {
                $alloc->delete();
                continue;
            }

            $take = min($remainingToRestore, $allocQty);
            if ($alloc->stockLot) {
                $alloc->stockLot->increment('remaining_qty', $take);
            } elseif ($item->plant) {
                $this->createLot(
                    $item->plant,
                    $take,
                    (float) $alloc->unit_cost,
                    $alloc->supplier_id,
                    $alloc->source_label ?? 'Restored Stock',
                    '2026-01-01',
                );
            }

            if ($take >= $allocQty) {
                $alloc->delete();
            } else {
                $alloc->update(['quantity' => $allocQty - $take]);
            }

            $remainingToRestore -= $take;
            $restoredTotal += $take;
        }

        if ($remainingToRestore > 0 && $item->plant && (int) ($item->stock_deducted_qty ?? 0) > $restoredTotal) {
            $extra = min($remainingToRestore, (int) $item->stock_deducted_qty - $restoredTotal);
            if ($extra > 0) {
                $this->createLot(
                    $item->plant,
                    $extra,
                    (float) ($item->cost_price ?? $item->plant->cost_price ?? 0),
                    null,
                    'Opening Stock',
                    '2026-01-01',
                );
                $restoredTotal += $extra;
            }
        }

        if ($item->plant && $restoredTotal > 0) {
            $item->plant->increment('stock_quantity', $restoredTotal);
        }

        return $restoredTotal;
    }
}
