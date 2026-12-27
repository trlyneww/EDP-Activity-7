<?php

namespace App\Services;

use App\Models\Plant;
use App\Models\Restock;
use App\Models\RestockItem;
use App\Models\Supplier;
use App\Models\SupplierPlantPrice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class RestockService
{
    public function __construct(private readonly StockLotService $stockLots)
    {
    }

    public function recordRestock(array $data): Restock
    {
        return DB::transaction(function () use ($data) {
            $restockedAt = Carbon::parse($data['restocked_at'] ?? now())->toDateString();
            $supplier = ! empty($data['supplier_id'])
                ? Supplier::find((int) $data['supplier_id'])
                : null;
            $rawSource = isset($data['source']) ? trim((string) $data['source']) : '';
            $source = $rawSource !== '' ? $rawSource : $supplier?->name;
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null;
            $stockApplied = (bool) ($data['stock_applied'] ?? true);
            $updateSupplierPrices = (bool) ($data['update_supplier_prices'] ?? true);

            $restockTimestamp = $restockedAt === now()->toDateString()
                ? now()
                : Carbon::parse($restockedAt)->endOfDay();

            $plantIds = collect($data['items'] ?? [])
                ->pluck('plant_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $plants = Plant::whereIn('id', $plantIds)->get()->keyBy('id');

            $supplierPrices = $supplier
                ? SupplierPlantPrice::query()
                    ->where('supplier_id', $supplier->id)
                    ->whereIn('plant_id', $plantIds)
                    ->pluck('unit_price', 'plant_id')
                : collect();

            $restock = Restock::create([
                'restocked_at' => $restockedAt,
                'supplier_id' => $supplier?->id,
                'user_id' => $data['user_id'] ?? auth()->id(),
                'source' => $source,
                'notes' => $notes,
                'stock_applied' => $stockApplied,
                'total_units' => 0,
                'total_cost' => 0,
            ]);

            $totalUnits = 0;
            $totalCost = 0.0;

            foreach ($data['items'] as $item) {
                $plant = $plants->get((int) $item['plant_id']);
                if (! $plant) {
                    continue;
                }

                $qty = (int) $item['quantity'];
                $explicitCost = array_key_exists('unit_cost', $item)
                    && $item['unit_cost'] !== null
                    && $item['unit_cost'] !== ''
                    ? round((float) $item['unit_cost'], 2)
                    : null;

                $savedSupplierPrice = $supplierPrices->get($plant->id);
                $effectiveCost = $explicitCost
                    ?? ($savedSupplierPrice !== null ? (float) $savedSupplierPrice : null)
                    ?? ($plant->cost_price !== null ? (float) $plant->cost_price : null);
                $lineTotal = round($qty * ($effectiveCost ?? 0), 2);

                if ($stockApplied) {
                    $this->stockLots->ensureOpeningLotReconciled($plant);
                }

                $previousStock = (int) $plant->stock_quantity;
                $newStock = $stockApplied ? $previousStock + $qty : $previousStock;

                $restockItem = RestockItem::create([
                    'restock_id' => $restock->id,
                    'plant_id' => $plant->id,
                    'quantity' => $qty,
                    'unit_cost' => $effectiveCost,
                    'line_total' => $lineTotal,
                    'previous_stock' => $previousStock,
                    'new_stock' => $newStock,
                ]);

                if ($stockApplied) {
                    $this->stockLots->createLot(
                        $plant,
                        $qty,
                        (float) ($effectiveCost ?? 0),
                        $supplier?->id,
                        $supplier?->name ?? $source ?? 'Restock',
                        $restockedAt,
                        $restockItem->id,
                    );

                    $isLatestOrNewer = $plant->last_restocked_at === null
                        || $restockedAt >= $plant->last_restocked_at->toDateString();

                    $updates = ['stock_quantity' => $newStock];

                    if ($isLatestOrNewer) {
                        $updates['last_restocked_at'] = $restockTimestamp->toDateTimeString();

                        if ($explicitCost !== null) {
                            $oldCost = $plant->cost_price !== null ? (float) $plant->cost_price : null;
                            if ($oldCost !== null && abs($explicitCost - $oldCost) > 0.0001) {
                                $updates['previous_cost_price'] = $oldCost;
                            }
                            $updates['cost_price'] = $explicitCost;

                            if ($supplier && $updateSupplierPrices) {
                                SupplierPlantPrice::updateOrCreate(
                                    ['supplier_id' => $supplier->id, 'plant_id' => $plant->id],
                                    ['unit_price' => $explicitCost]
                                );
                            }
                        }
                    }

                    $plant->update($updates);
                }

                $totalUnits += $qty;
                $totalCost += $lineTotal;
            }

            $restock->update([
                'total_units' => $totalUnits,
                'total_cost' => round($totalCost, 2),
            ]);

            return $restock->load(['supplier:id,name', 'user:id,name', 'items.plant.classification']);
        });
    }

    public function deleteRestock(Restock $restock): void
    {
        DB::transaction(function () use ($restock) {
            $restock->load('items.plant');

            if ($restock->stock_applied) {
                foreach ($restock->items as $item) {
                    $plant = $item->plant;
                    if (! $plant) {
                        continue;
                    }
                    $plant->update([
                        'stock_quantity' => max(0, (int) $plant->stock_quantity - (int) $item->quantity),
                    ]);
                }
            }

            $restock->delete();
        });
    }

    public function getBulkRestockCatalog(): array
    {
        return Plant::query()
            ->with(['classification:id,name', 'activeStockLots.supplier:id,name'])
            ->orderBy('stock_quantity', 'asc')
            ->orderBy('name', 'asc')
            ->get()
            ->map(fn (Plant $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'size' => $p->size,
                'classification_id' => $p->classification_id,
                'classification_name' => $p->classification?->name ?? 'Uncategorized',
                'stock_quantity' => (int) $p->stock_quantity,
                'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : null,
                'previous_cost_price' => $p->previous_cost_price !== null ? (float) $p->previous_cost_price : null,
                'price' => (float) $p->price,
                'last_restocked_at' => $p->last_restocked_at?->toDateTimeString(),
                'stock_lots' => $p->activeStockLots->map(fn ($lot) => [
                    'id' => $lot->id,
                    'remaining_qty' => (int) $lot->remaining_qty,
                    'initial_qty' => (int) $lot->initial_qty,
                    'unit_cost' => round((float) $lot->unit_cost, 2),
                    'source_label' => $lot->supplier?->name ?? $lot->source_label ?? 'Opening Stock',
                    'received_at' => $lot->received_at,
                ])->values()->all(),
            ])
            ->all();
    }

    public function getRestockHistory(int $limit = 50): array
    {
        return Restock::query()
            ->with(['supplier:id,name', 'user:id,name', 'items.plant.classification'])
            ->orderByDesc('restocked_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Restock $r) => [
                'id' => $r->id,
                'restocked_at' => $r->restocked_at,
                'supplier_id' => $r->supplier_id,
                'supplier_name' => $r->supplier?->name,
                'recorded_by' => $r->user?->name,
                'source' => $r->source,
                'notes' => $r->notes,
                'stock_applied' => (bool) $r->stock_applied,
                'total_units' => (int) $r->total_units,
                'total_cost' => (float) $r->total_cost,
                'items_count' => $r->items->count(),
                'created_at' => $r->created_at?->toDateTimeString(),
                'items' => $r->items->map(fn (RestockItem $item) => [
                    'id' => $item->id,
                    'plant_id' => $item->plant_id,
                    'plant_name' => $item->plant?->name ?? "Plant #{$item->plant_id}",
                    'plant_size' => $item->plant?->size,
                    'classification_name' => $item->plant?->classification?->name ?? 'Uncategorized',
                    'quantity' => (int) $item->quantity,
                    'unit_cost' => $item->unit_cost !== null ? (float) $item->unit_cost : null,
                    'line_total' => (float) $item->line_total,
                    'previous_stock' => $item->previous_stock !== null ? (int) $item->previous_stock : null,
                    'new_stock' => $item->new_stock !== null ? (int) $item->new_stock : null,
                ])->values()->all(),
            ])
            ->all();
    }

    /**
     * Find stock-applied restocks occurring on or within $windowDays before $referenceDate.
     *
     * @param  array<int, int|string>  $plantIds
     * @return array{window_days: int, matching_restocks: array<int, array<string, mixed>>, recent_restocks: array<int, array<string, mixed>>}
     */
    public function findRecentRestocks(array $plantIds = [], ?string $referenceDate = null, int $windowDays = 3): array
    {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map('intval', $plantIds),
            fn (int $id) => $id > 0,
        )));

        $refDate = Carbon::parse($referenceDate ?: now())->startOfDay();
        $windowStart = $refDate->copy()->subDays(max(0, $windowDays))->toDateString();
        $windowEnd = $refDate->toDateString();

        $batches = Restock::query()
            ->with(['user:id,name', 'supplier:id,name', 'items.plant:id,name'])
            ->where('stock_applied', true)
            ->whereBetween('restocked_at', [$windowStart, $windowEnd])
            ->orderByDesc('restocked_at')
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(function (Restock $r) use ($refDate, $normalizedIds): array {
                $daysAgo = max(0, (int) Carbon::parse($r->restocked_at)->startOfDay()->diffInDays($refDate, false));
                $whenLabel = match ($daysAgo) {
                    0 => 'today',
                    1 => 'yesterday',
                    default => "{$daysAgo} days ago",
                };

                $matchingItems = $normalizedIds === []
                    ? []
                    : $r->items
                        ->filter(fn (RestockItem $item) => in_array((int) $item->plant_id, $normalizedIds, true))
                        ->map(fn (RestockItem $item) => [
                            'plant_id' => (int) $item->plant_id,
                            'plant_name' => $item->plant?->name ?? "Plant #{$item->plant_id}",
                            'quantity' => (int) $item->quantity,
                        ])
                        ->values()
                        ->all();

                return [
                    'id' => $r->id,
                    'restocked_at' => $r->restocked_at,
                    'days_ago' => $daysAgo,
                    'when_label' => $whenLabel,
                    'recorded_by' => $r->user?->name,
                    'supplier_name' => $r->supplier?->name ?? $r->source,
                    'total_units' => (int) $r->total_units,
                    'items_count' => $r->items->count(),
                    'matching_items' => $matchingItems,
                ];
            })
            ->values()
            ->all();

        $matchingRestocks = array_values(array_filter(
            $batches,
            fn (array $b) => count($b['matching_items']) > 0,
        ));

        return [
            'window_days' => $windowDays,
            'matching_restocks' => $matchingRestocks,
            'recent_restocks' => $batches,
        ];
    }
}
