<?php

namespace App\Services;

use App\Models\Delivery;
use App\Models\Plant;
use App\Models\PlantLoss;
use App\Models\PlantLossItem;
use App\Models\PlantLossLotAllocation;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PlantLossService
{
    public function __construct(private readonly StockLotService $stockLots)
    {
    }

    public function recordLoss(array $data): PlantLoss
    {
        return DB::transaction(function () use ($data): PlantLoss {
            $lostAt = Carbon::parse($data['lost_at'] ?? now())->toDateString();
            $location = in_array($data['location'] ?? 'nursery', PlantLoss::LOCATIONS, true)
                ? (string) $data['location']
                : 'nursery';
            $deliveryId = $location === 'delivery' && ! empty($data['delivery_id'])
                ? (int) $data['delivery_id']
                : null;
            $stockApplied = (bool) ($data['stock_applied'] ?? true);
            $notes = isset($data['notes']) && trim((string) $data['notes']) !== ''
                ? trim((string) $data['notes'])
                : null;

            $items = is_array($data['items'] ?? null) ? $data['items'] : [];
            if ($items === []) {
                throw ValidationException::withMessages([
                    'items' => 'Select at least one plant to record as lost.',
                ]);
            }

            $plantIds = collect($items)
                ->pluck('plant_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $plants = Plant::whereIn('id', $plantIds)->get()->keyBy('id');

            if ($stockApplied) {
                $requestedByPlant = [];
                foreach ($items as $item) {
                    $pid = (int) $item['plant_id'];
                    $qty = max(0, (int) ($item['quantity'] ?? 0));
                    if ($qty > 0) {
                        $requestedByPlant[$pid] = ($requestedByPlant[$pid] ?? 0) + $qty;
                    }
                }

                foreach ($requestedByPlant as $pid => $requestedQty) {
                    $plant = $plants->get($pid);
                    if (! $plant) {
                        continue;
                    }
                    $available = max(0, (int) $plant->stock_quantity);
                    if ($requestedQty > $available) {
                        throw ValidationException::withMessages([
                            'items' => "Only {$available} unit(s) of '{$plant->name}' are currently in stock. Reduce the quantity or uncheck 'Also subtract from current stock' for past history.",
                        ]);
                    }
                }
            }

            $loss = PlantLoss::create([
                'lost_at' => $lostAt,
                'location' => $location,
                'delivery_id' => $deliveryId,
                'user_id' => $data['user_id'] ?? auth()->id(),
                'stock_applied' => $stockApplied,
                'total_units' => 0,
                'total_cost' => 0,
                'notes' => $notes,
            ]);

            $totalUnits = 0;
            $totalCost = 0.0;

            foreach ($items as $item) {
                $plant = $plants->get((int) $item['plant_id']);
                $qty = max(0, (int) ($item['quantity'] ?? 0));
                if (! $plant || $qty <= 0) {
                    continue;
                }

                $previousStock = (int) $plant->stock_quantity;

                if ($stockApplied) {
                    $preferredLotId = ! empty($item['stock_lot_id']) ? (int) $item['stock_lot_id'] : null;
                    $consumed = $this->stockLots->consumeSpecificLotFirst($plant, $qty, $preferredLotId);
                    $plant->refresh();

                    $lineTotal = round((float) $consumed['total_cost'], 2);
                    $unitCost = $qty > 0 ? round($lineTotal / $qty, 2) : 0.0;

                    $lossItem = PlantLossItem::create([
                        'plant_loss_id' => $loss->id,
                        'plant_id' => $plant->id,
                        'quantity' => $qty,
                        'unit_cost' => $unitCost,
                        'line_total' => $lineTotal,
                        'previous_stock' => $previousStock,
                        'new_stock' => (int) $plant->stock_quantity,
                    ]);

                    foreach ($consumed['allocations'] as $alloc) {
                        PlantLossLotAllocation::create([
                            'plant_loss_item_id' => $lossItem->id,
                            'stock_lot_id' => $alloc['stock_lot_id'],
                            'supplier_id' => $alloc['supplier_id'],
                            'source_label' => $alloc['source_label'],
                            'quantity' => $alloc['quantity'],
                            'unit_cost' => $alloc['unit_cost'],
                        ]);
                    }
                } else {
                    $explicitCost = array_key_exists('unit_cost', $item)
                        && $item['unit_cost'] !== null
                        && $item['unit_cost'] !== ''
                        ? round(max(0.0, (float) $item['unit_cost']), 2)
                        : null;
                    $unitCost = $explicitCost ?? round((float) ($plant->cost_price ?? 0), 2);
                    $lineTotal = round($qty * $unitCost, 2);

                    PlantLossItem::create([
                        'plant_loss_id' => $loss->id,
                        'plant_id' => $plant->id,
                        'quantity' => $qty,
                        'unit_cost' => $unitCost,
                        'line_total' => $lineTotal,
                        'previous_stock' => $previousStock,
                        'new_stock' => $previousStock,
                    ]);
                }

                $totalUnits += $qty;
                $totalCost += $lineTotal;
            }

            $loss->update([
                'total_units' => $totalUnits,
                'total_cost' => round($totalCost, 2),
            ]);

            return $loss->load([
                'user:id,name',
                'delivery:id,delivery_date,area,status',
                'items.plant.classification',
                'items.lotAllocations.supplier:id,name',
            ]);
        });
    }

    public function deleteLoss(PlantLoss $loss): void
    {
        DB::transaction(function () use ($loss): void {
            $loss->load(['items.lotAllocations.stockLot', 'items.plant']);

            if ($loss->stock_applied) {
                foreach ($loss->items as $item) {
                    $this->stockLots->restoreLossAllocations($item);
                }
            }

            $loss->delete();
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getLossHistory(int $limit = 50): array
    {
        return PlantLoss::query()
            ->with([
                'user:id,name',
                'delivery:id,delivery_date,area,status',
                'items.plant.classification',
                'items.lotAllocations.supplier:id,name',
            ])
            ->orderByDesc('lost_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (PlantLoss $loss): array => [
                'id' => $loss->id,
                'lost_at' => $loss->lost_at,
                'location' => $loss->location,
                'delivery_id' => $loss->delivery_id,
                'delivery_label' => $loss->delivery
                    ? "Trip #{$loss->delivery->id} · {$loss->delivery->area} ({$loss->delivery->delivery_date})"
                    : null,
                'recorded_by' => $loss->user?->name,
                'notes' => $loss->notes,
                'stock_applied' => (bool) $loss->stock_applied,
                'total_units' => (int) $loss->total_units,
                'total_cost' => round((float) $loss->total_cost, 2),
                'items_count' => $loss->items->count(),
                'created_at' => $loss->created_at?->toDateTimeString(),
                'items' => $loss->items->map(fn (PlantLossItem $item): array => [
                    'id' => $item->id,
                    'plant_id' => $item->plant_id,
                    'plant_name' => $item->plant?->name ?? "Plant #{$item->plant_id}",
                    'plant_size' => $item->plant?->size,
                    'classification_name' => $item->plant?->classification?->name ?? 'Uncategorized',
                    'quantity' => (int) $item->quantity,
                    'unit_cost' => round((float) $item->unit_cost, 2),
                    'line_total' => round((float) $item->line_total, 2),
                    'previous_stock' => $item->previous_stock !== null ? (int) $item->previous_stock : null,
                    'new_stock' => $item->new_stock !== null ? (int) $item->new_stock : null,
                    'lot_allocations' => $item->lotAllocations->map(fn (PlantLossLotAllocation $alloc): array => [
                        'id' => $alloc->id,
                        'supplier_name' => $alloc->supplier?->name ?? $alloc->source_label ?? 'Opening Stock',
                        'quantity' => (int) $alloc->quantity,
                        'unit_cost' => round((float) $alloc->unit_cost, 2),
                    ])->values()->all(),
                ])->values()->all(),
            ])
            ->all();
    }

    /**
     * @return array<string, int|float>
     */
    public function getLossSummary(): array
    {
        $rows = DB::table('plant_losses')
            ->selectRaw('location, COUNT(*) as records_count, COALESCE(SUM(total_units), 0) as units, COALESCE(SUM(total_cost), 0) as cost')
            ->groupBy('location')
            ->get()
            ->keyBy('location');

        $nursery = $rows->get('nursery');
        $delivery = $rows->get('delivery');

        $nurseryUnits = (int) ($nursery->units ?? 0);
        $nurseryCost = round((float) ($nursery->cost ?? 0), 2);
        $deliveryUnits = (int) ($delivery->units ?? 0);
        $deliveryCost = round((float) ($delivery->cost ?? 0), 2);

        return [
            'total_records' => (int) ($nursery->records_count ?? 0) + (int) ($delivery->records_count ?? 0),
            'total_units' => $nurseryUnits + $deliveryUnits,
            'total_cost' => round($nurseryCost + $deliveryCost, 2),
            'nursery_units' => $nurseryUnits,
            'nursery_cost' => $nurseryCost,
            'delivery_units' => $deliveryUnits,
            'delivery_cost' => $deliveryCost,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDeliveryTripOptions(int $limit = 30): array
    {
        return Delivery::query()
            ->where('status', '!=', 'cancelled')
            ->orderByDesc('delivery_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get(['id', 'delivery_date', 'area', 'status'])
            ->map(fn (Delivery $d): array => [
                'id' => $d->id,
                'delivery_date' => $d->delivery_date,
                'area' => $d->area,
                'status' => $d->status,
                'label' => "Trip #{$d->id} · {$d->area} ({$d->delivery_date}) · ".ucfirst((string) $d->status),
            ])
            ->values()
            ->all();
    }
}
