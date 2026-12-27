<?php

namespace App\Services;

use App\Models\Classification;
use App\Models\Delivery;
use App\Models\DeliverySourcingItem;
use App\Models\Plant;
use App\Models\Restock;
use App\Models\RestockItem;
use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierPlantPrice;
use Illuminate\Support\Facades\DB;

class SupplierService
{
    public function listSuppliers(string $search = '', string $status = ''): array
    {
        $like = '%'.$search.'%';

        $suppliers = Supplier::query()
            ->withCount(['plantPrices', 'catalogItems' => fn ($q) => $q->whereNull('plant_id')])
            ->when($search !== '', function ($q) use ($like): void {
                $q->where(function ($sub) use ($like): void {
                    $sub->where('name', 'like', $like)
                        ->orWhere('location', 'like', $like)
                        ->orWhere('contact_no', 'like', $like);
                });
            })
            ->when(in_array($status, Supplier::STATUSES, true), fn ($q) => $q->where('status', $status))
            ->orderBy('status', 'asc')
            ->orderBy('name', 'asc')
            ->get();

        $restockStats = Restock::query()
            ->whereNotNull('supplier_id')
            ->selectRaw('supplier_id, COUNT(*) as restocks_count, COALESCE(SUM(total_cost), 0) as total_restock_spend')
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');

        $sourcingStats = DeliverySourcingItem::query()
            ->selectRaw('supplier_id, COUNT(DISTINCT delivery_id) as sourcing_count, COALESCE(SUM(line_total), 0) as total_sourcing_spend')
            ->groupBy('supplier_id')
            ->get()
            ->keyBy('supplier_id');

        return $suppliers->map(function (Supplier $supplier) use ($restockStats, $sourcingStats): array {
            $rStat = $restockStats->get($supplier->id);
            $sStat = $sourcingStats->get($supplier->id);
            $restockSpend = (float) ($rStat?->total_restock_spend ?? 0);
            $sourcingSpend = (float) ($sStat?->total_sourcing_spend ?? 0);

            return [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'contact_no' => $supplier->contact_no,
                'location' => $supplier->location,
                'status' => $supplier->status,
                'notes' => $supplier->notes,
                'priced_plants_count' => (int) $supplier->plant_prices_count,
                'catalog_items_count' => (int) $supplier->catalog_items_count,
                'restocks_count' => (int) ($rStat?->restocks_count ?? 0),
                'sourcing_count' => (int) ($sStat?->sourcing_count ?? 0),
                'total_restock_spend' => round($restockSpend, 2),
                'total_sourcing_spend' => round($sourcingSpend, 2),
                'total_spend' => round($restockSpend + $sourcingSpend, 2),
            ];
        })->values()->all();
    }

    public function getSummary(): array
    {
        $totalSuppliers = Supplier::count();
        $activeSuppliers = Supplier::where('status', 'active')->count();
        $pricedPlantEntries = SupplierPlantPrice::count();
        $restockSpend = (float) Restock::whereNotNull('supplier_id')->sum('total_cost');
        $sourcingSpend = (float) DeliverySourcingItem::sum('line_total');

        return [
            'total_suppliers' => $totalSuppliers,
            'active_suppliers' => $activeSuppliers,
            'priced_plant_entries' => $pricedPlantEntries,
            'total_supplier_spend' => round($restockSpend + $sourcingSpend, 2),
        ];
    }

    public function getSupplierDetail(Supplier $supplier): array
    {
        $priceMap = SupplierPlantPrice::query()
            ->where('supplier_id', $supplier->id)
            ->pluck('unit_price', 'plant_id');

        $pricelistRows = Plant::query()
            ->with('classification:id,name')
            ->orderBy('name', 'asc')
            ->get()
            ->map(function (Plant $plant) use ($priceMap): array {
                $unitPrice = $priceMap->get($plant->id);

                return [
                    'plant_id' => $plant->id,
                    'name' => $plant->name,
                    'size' => $plant->size,
                    'classification_id' => $plant->classification_id,
                    'classification_name' => $plant->classification?->name ?? 'Uncategorized',
                    'price' => (float) $plant->price,
                    'cost_price' => $plant->cost_price !== null ? (float) $plant->cost_price : null,
                    'stock_quantity' => (int) $plant->stock_quantity,
                    'unit_price' => $unitPrice !== null ? (float) $unitPrice : null,
                ];
            })
            ->values()
            ->all();

        $classifications = Classification::query()
            ->select(['id', 'name'])
            ->orderBy('name')
            ->get()
            ->map(fn (Classification $c) => ['id' => $c->id, 'name' => $c->name])
            ->values()
            ->all();

        $restocks = Restock::query()
            ->where('supplier_id', $supplier->id)
            ->with(['items.plant.classification'])
            ->orderByDesc('restocked_at')
            ->orderByDesc('id')
            ->get();

        $restockSpend = 0.0;
        $history = [];

        foreach ($restocks as $restock) {
            $restockCost = (float) $restock->total_cost;
            $restockSpend += $restockCost;

            $history[] = [
                'uid' => "restock-{$restock->id}",
                'record_id' => $restock->id,
                'type' => 'restock',
                'date' => $restock->restocked_at,
                'reference' => "Restock #{$restock->id}",
                'status' => $restock->stock_applied ? 'Stock Added' : 'History Only',
                'total_units' => (int) $restock->total_units,
                'total_cost' => round($restockCost, 2),
                'notes' => $restock->notes,
                'items' => $restock->items->map(fn (RestockItem $item) => [
                    'id' => $item->id,
                    'plant_id' => $item->plant_id,
                    'plant_name' => $item->plant?->name ?? "Plant #{$item->plant_id}",
                    'plant_size' => $item->plant?->size,
                    'classification_name' => $item->plant?->classification?->name ?? 'Uncategorized',
                    'quantity' => (int) $item->quantity,
                    'unit_cost' => $item->unit_cost !== null ? (float) $item->unit_cost : null,
                    'line_total' => round((float) $item->line_total, 2),
                ])->values()->all(),
            ];
        }

        $sourcingItems = DeliverySourcingItem::query()
            ->where('supplier_id', $supplier->id)
            ->with(['delivery:id,delivery_date,area,status,notes', 'plant.classification'])
            ->get();

        $sourcingByDelivery = $sourcingItems->groupBy('delivery_id');
        $sourcingSpend = 0.0;

        foreach ($sourcingByDelivery as $deliveryId => $items) {
            /** @var Delivery|null $delivery */
            $delivery = $items->first()?->delivery;
            $batchUnits = (int) $items->sum('quantity');
            $batchCost = (float) $items->sum('line_total');
            $sourcingSpend += $batchCost;

            $history[] = [
                'uid' => "sourcing-{$deliveryId}",
                'record_id' => (int) $deliveryId,
                'type' => 'delivery_sourcing',
                'date' => $delivery?->delivery_date ?? '',
                'reference' => $delivery
                    ? "Delivery Trip #{$delivery->id} · {$delivery->area}"
                    : "Delivery Trip #{$deliveryId}",
                'status' => ucfirst((string) ($delivery?->status ?? 'scheduled')),
                'total_units' => $batchUnits,
                'total_cost' => round($batchCost, 2),
                'notes' => $delivery?->notes,
                'items' => $items->map(fn (DeliverySourcingItem $item) => [
                    'id' => $item->id,
                    'plant_id' => $item->plant_id,
                    'plant_name' => $item->plant?->name ?? "Plant #{$item->plant_id}",
                    'plant_size' => $item->plant?->size,
                    'classification_name' => $item->plant?->classification?->name ?? 'Uncategorized',
                    'quantity' => (int) $item->quantity,
                    'unit_cost' => (float) $item->unit_cost,
                    'line_total' => round((float) $item->line_total, 2),
                ])->values()->all(),
            ];
        }

        usort($history, function (array $a, array $b): int {
            $dateCmp = strcmp((string) $b['date'], (string) $a['date']);
            if ($dateCmp !== 0) {
                return $dateCmp;
            }

            return $b['record_id'] <=> $a['record_id'];
        });

        $catalogItems = SupplierCatalogItem::query()
            ->where('supplier_id', $supplier->id)
            ->whereNull('plant_id')
            ->orderBy('name', 'asc')
            ->orderBy('unit_price', 'asc')
            ->get()
            ->map(fn (SupplierCatalogItem $item) => [
                'id' => $item->id,
                'name' => $item->name,
                'size' => $item->size,
                'suggested_plant_name' => $item->suggestedPlantName(),
                'unit_price' => round((float) $item->unit_price, 2),
            ])
            ->values()
            ->all();

        return [
            'supplier' => [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'contact_no' => $supplier->contact_no,
                'location' => $supplier->location,
                'status' => $supplier->status,
                'notes' => $supplier->notes,
                'priced_plants_count' => $priceMap->count(),
                'catalog_items_count' => count($catalogItems),
                'restock_spend' => round($restockSpend, 2),
                'sourcing_spend' => round($sourcingSpend, 2),
                'total_spend' => round($restockSpend + $sourcingSpend, 2),
                'restocks_count' => $restocks->count(),
                'sourcing_trips_count' => $sourcingByDelivery->count(),
            ],
            'pricelistRows' => $pricelistRows,
            'catalogItems' => $catalogItems,
            'classifications' => $classifications,
            'history' => $history,
        ];
    }

    public function getUnlistedCatalogSuggestions(): array
    {
        return SupplierCatalogItem::query()
            ->whereNull('plant_id')
            ->whereHas('supplier', fn ($q) => $q->where('status', 'active'))
            ->with('supplier:id,name')
            ->orderBy('name', 'asc')
            ->orderBy('unit_price', 'asc')
            ->get()
            ->map(fn (SupplierCatalogItem $item) => [
                'id' => $item->id,
                'supplier_id' => $item->supplier_id,
                'supplier_name' => $item->supplier?->name ?? 'Supplier',
                'name' => $item->name,
                'size' => $item->size,
                'suggested_plant_name' => $item->suggestedPlantName(),
                'unit_price' => round((float) $item->unit_price, 2),
            ])
            ->values()
            ->all();
    }

    public function getActiveSuppliersWithPrices(): array
    {
        return Supplier::query()
            ->where('status', 'active')
            ->with('plantPrices:supplier_id,plant_id,unit_price')
            ->orderBy('name', 'asc')
            ->get()
            ->map(function (Supplier $supplier): array {
                $priceMap = [];
                foreach ($supplier->plantPrices as $price) {
                    $priceMap[(string) $price->plant_id] = (float) $price->unit_price;
                }

                return [
                    'id' => $supplier->id,
                    'name' => $supplier->name,
                    'location' => $supplier->location,
                    'contact_no' => $supplier->contact_no,
                    'prices' => (object) $priceMap,
                ];
            })
            ->values()
            ->all();
    }

    public function syncPricelist(Supplier $supplier, array $rows): int
    {
        return DB::transaction(function () use ($supplier, $rows): int {
            foreach ($rows as $row) {
                $plantId = (int) $row['plant_id'];
                $rawPrice = $row['unit_price'] ?? null;

                if ($rawPrice !== null && $rawPrice !== '') {
                    SupplierPlantPrice::updateOrCreate(
                        ['supplier_id' => $supplier->id, 'plant_id' => $plantId],
                        ['unit_price' => round((float) $rawPrice, 2)]
                    );
                } else {
                    SupplierPlantPrice::query()
                        ->where('supplier_id', $supplier->id)
                        ->where('plant_id', $plantId)
                        ->delete();
                }
            }

            return SupplierPlantPrice::query()
                ->where('supplier_id', $supplier->id)
                ->count();
        });
    }

    public function upsertPlantPrice(int $supplierId, int $plantId, float $unitPrice): void
    {
        SupplierPlantPrice::updateOrCreate(
            ['supplier_id' => $supplierId, 'plant_id' => $plantId],
            ['unit_price' => round($unitPrice, 2)]
        );
    }
}
