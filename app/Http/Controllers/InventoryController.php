<?php

namespace App\Http\Controllers;

use App\Http\Requests\Inventory\BulkPlantLossRequest;
use App\Http\Requests\Inventory\BulkRestockRequest;
use App\Http\Requests\Inventory\RecordPlantLossRequest;
use App\Http\Requests\Inventory\RestockPlantRequest;
use App\Http\Requests\Inventory\SavePlantRequest;
use App\Models\Classification;
use App\Models\Plant;
use App\Models\PlantLoss;
use App\Models\Restock;
use App\Models\SupplierCatalogItem;
use App\Models\SupplierPlantPrice;
use App\Services\DuplicateCheckService;
use App\Services\PlantLossService;
use App\Services\RestockService;
use App\Services\StockLotService;
use App\Services\SupplierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    public function index(
        Request $request,
        RestockService $restockService,
        SupplierService $supplierService,
        PlantLossService $plantLossService,
    ): Response {
        $search = trim((string) $request->query('search', ''));
        $classificationId = $request->query('classification_id');
        $sizeFilter = trim((string) $request->query('size', ''));
        $stockFilter = (string) $request->query('stock', 'all');

        $allowedSorts = ['name', 'size', 'classification', 'price', 'pickup_price', 'discounted_price', 'cost_price', 'stock_quantity'];
        $rawSort = (string) $request->query('sort', 'name');
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'name';
        $dir = strtolower((string) $request->query('dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $query = Plant::query()
            ->select('plants.*')
            ->with(['classification:id,name', 'activeStockLots.supplier:id,name'])
            ->when($search !== '', fn ($q) => $q->where('plants.name', 'like', '%'.$search.'%'))
            ->when($classificationId !== null && $classificationId !== '', fn ($q) => $q->where('plants.classification_id', (int) $classificationId))
            ->when($sizeFilter === 'none', fn ($q) => $q->where(fn ($sub) => $sub->whereNull('plants.size')->orWhere('plants.size', '')))
            ->when(in_array($sizeFilter, Plant::SIZES, true), fn ($q) => $q->where('plants.size', $sizeFilter))
            ->when($stockFilter === 'low', fn ($q) => $q->where('plants.stock_quantity', '>', 0)->where('plants.stock_quantity', '<=', 5))
            ->when($stockFilter === 'out', fn ($q) => $q->where('plants.stock_quantity', '<=', 0));

        match ($sort) {
            'classification' => $query
                ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id')
                ->orderBy('classifications.name', $dir)
                ->orderBy('plants.name'),
            'size' => $query
                ->orderBy('plants.size', $dir)
                ->orderBy('plants.name'),
            'price', 'pickup_price', 'discounted_price', 'cost_price', 'stock_quantity' => $query
                ->orderBy("plants.{$sort}", $dir)
                ->orderBy('plants.name'),
            default => $query->orderBy('plants.name', $dir),
        };

        $plants = $query->paginate(30)->withQueryString()->through(fn (Plant $p) => [
            'id' => $p->id,
            'classification_id' => $p->classification_id,
            'classification_name' => $p->classification?->name ?? 'Uncategorized',
            'name' => $p->name,
            'size' => $p->size,
            'price' => (float) $p->price,
            'pickup_price' => $p->pickup_price !== null ? (float) $p->pickup_price : null,
            'discounted_price' => $p->discounted_price !== null ? (float) $p->discounted_price : null,
            'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : null,
            'previous_cost_price' => $p->previous_cost_price !== null ? (float) $p->previous_cost_price : null,
            'stock_quantity' => (int) $p->stock_quantity,
            'last_restocked_at' => $p->last_restocked_at?->toDateTimeString(),
            'stock_lots' => $p->activeStockLots->map(fn ($lot) => [
                'id' => $lot->id,
                'remaining_qty' => (int) $lot->remaining_qty,
                'initial_qty' => (int) $lot->initial_qty,
                'unit_cost' => round((float) $lot->unit_cost, 2),
                'source_label' => $lot->supplier?->name ?? $lot->source_label ?? 'Opening Stock',
                'received_at' => $lot->received_at,
            ])->values()->all(),
        ]);

        $summary = [
            'total_varieties' => Plant::count(),
            'total_units' => (int) Plant::sum('stock_quantity'),
            'low_stock_count' => Plant::where('stock_quantity', '<=', 5)->count(),
            'inventory_cost_value' => round((float) DB::table('plants')
                ->selectRaw('COALESCE(SUM(stock_quantity * COALESCE(cost_price, 0)), 0) as v')
                ->value('v'), 2),
        ];

        $classifications = Classification::query()
            ->withCount('plants')
            ->orderBy('name')
            ->get()
            ->map(fn (Classification $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'plants_count' => $c->plants_count,
            ]);

        return Inertia::render('Inventory/Index', [
            'plants' => $plants,
            'classifications' => $classifications,
            'plantSizes' => Plant::SIZES,
            'summary' => $summary,
            'filters' => [
                'search' => $search,
                'classification_id' => $classificationId ? (int) $classificationId : null,
                'size' => $sizeFilter,
                'stock' => $stockFilter,
                'sort' => $sort,
                'dir' => $dir,
            ],
            'activeTab' => match ($request->query('tab')) {
                'restocks' => 'restocks',
                'losses' => 'losses',
                default => 'catalog',
            },
            'allPlants' => $restockService->getBulkRestockCatalog(),
            'restocks' => $restockService->getRestockHistory(),
            'plantLosses' => $plantLossService->getLossHistory(),
            'lossSummary' => $plantLossService->getLossSummary(),
            'deliveryTripOptions' => $plantLossService->getDeliveryTripOptions(),
            'suppliers' => $supplierService->getActiveSuppliersWithPrices(),
            'supplierCatalogSuggestions' => $supplierService->getUnlistedCatalogSuggestions(),
        ]);
    }

    public function store(SavePlantRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $validated['name'] = trim((string) $validated['name']);
        if (! $request->exists('size')) {
            $validated['size'] = 'Medium';
        } elseif (trim((string) ($validated['size'] ?? '')) === '') {
            $validated['size'] = null;
        }
        $catalogItemId = $validated['supplier_catalog_item_id'] ?? null;
        $redirectTab = $validated['redirect_tab'] ?? null;
        unset($validated['supplier_catalog_item_id'], $validated['supplier_id'], $validated['redirect_tab']);

        // Every newly added plant starts at 0 stock so inventory enters strictly via tracked restocks.
        $validated['stock_quantity'] = 0;
        $validated['last_restocked_at'] = null;

        $plant = Plant::create($validated);

        if ($catalogItemId) {
            $catalogItem = SupplierCatalogItem::find((int) $catalogItemId);
            if ($catalogItem) {
                $catalogItem->update(['plant_id' => $plant->id]);
                SupplierPlantPrice::updateOrCreate(
                    ['supplier_id' => $catalogItem->supplier_id, 'plant_id' => $plant->id],
                    ['unit_price' => round((float) ($plant->cost_price ?? $catalogItem->unit_price), 2)]
                );
            }
        }

        if ($redirectTab === 'restocks') {
            return redirect()
                ->to('/inventory?tab=restocks')
                ->with('created_plant_id', $plant->id)
                ->with('success', "Plant '{$plant->name}' added to inventory and ready to restock.");
        }

        return back()->with('success', "Plant '{$plant->name}' added to inventory.");
    }

    public function update(SavePlantRequest $request, Plant $plant, StockLotService $stockLots): RedirectResponse
    {
        $validated = $request->validated();
        $validated['name'] = trim((string) $validated['name']);
        if (array_key_exists('size', $validated) && trim((string) ($validated['size'] ?? '')) === '') {
            $validated['size'] = null;
        }
        unset($validated['supplier_catalog_item_id'], $validated['supplier_id'], $validated['redirect_tab']);

        $stockLots->ensureOpeningLotReconciled($plant);
        $oldStock = (int) $plant->stock_quantity;

        $newCost = isset($validated['cost_price']) ? (float) $validated['cost_price'] : null;
        $oldCost = $plant->cost_price !== null ? (float) $plant->cost_price : null;
        if ($newCost !== null && $oldCost !== null && abs($newCost - $oldCost) > 0.0001) {
            $validated['previous_cost_price'] = $oldCost;
        }

        $plant->update($validated);
        $stockLots->syncManualStockChange($plant, $oldStock, (int) $plant->stock_quantity);

        return back()->with('success', "Plant '{$plant->name}' updated.");
    }

    public function restock(RestockPlantRequest $request, Plant $plant, RestockService $restockService): RedirectResponse
    {
        $validated = $request->validated();
        $stockApplied = (bool) ($validated['stock_applied'] ?? true);

        $restock = $restockService->recordRestock([
            'restocked_at' => $validated['restocked_at'] ?? now()->toDateString(),
            'supplier_id' => $validated['supplier_id'] ?? null,
            'user_id' => $request->user()?->id,
            'source' => $validated['source'] ?? null,
            'notes' => $validated['notes'] ?? null,
            'stock_applied' => $stockApplied,
            'update_supplier_prices' => $validated['update_supplier_prices'] ?? true,
            'items' => [
                [
                    'plant_id' => $plant->id,
                    'quantity' => (int) $validated['quantity'],
                    'unit_cost' => $validated['cost_price'] ?? null,
                ],
            ],
        ]);

        if (! $stockApplied) {
            return back()->with('success', "Logged historical restock for '{$plant->name}' ({$validated['quantity']} units on {$restock->restocked_at}, stock unchanged).");
        }

        return back()->with('success', "Restocked '{$plant->name}' (+{$validated['quantity']} units).");
    }

    public function bulkRestock(BulkRestockRequest $request, RestockService $restockService): RedirectResponse
    {
        $payload = $request->validated();
        $payload['user_id'] = $request->user()?->id;
        $restock = $restockService->recordRestock($payload);
        $count = $restock->items->count();
        $modeNote = $restock->stock_applied ? 'stock updated' : 'history only';

        return redirect()
            ->to('/inventory?tab=restocks')
            ->with('success', "Restock batch #{$restock->id} recorded ({$count} plant(s), {$restock->total_units} units on {$restock->restocked_at}, {$modeNote}).");
    }

    public function checkRecentRestocks(Request $request, RestockService $restockService): JsonResponse
    {
        $rawIds = $request->query('plant_ids', '');
        $plantIds = is_array($rawIds)
            ? $rawIds
            : array_filter(explode(',', (string) $rawIds), fn (string $v) => trim($v) !== '');

        $rawDate = trim((string) $request->query('restocked_at', ''));
        $restockedAt = preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) ? $rawDate : null;

        return response()->json($restockService->findRecentRestocks($plantIds, $restockedAt, 3));
    }

    public function destroyRestock(Restock $restock, RestockService $restockService): RedirectResponse
    {
        $id = $restock->id;
        $restockService->deleteRestock($restock);

        return redirect()
            ->to('/inventory?tab=restocks')
            ->with('success', "Restock batch #{$id} removed.");
    }

    public function recordLoss(RecordPlantLossRequest $request, Plant $plant, PlantLossService $plantLossService): RedirectResponse
    {
        $validated = $request->validated();
        $stockApplied = (bool) ($validated['stock_applied'] ?? true);

        $loss = $plantLossService->recordLoss([
            'lost_at' => $validated['lost_at'] ?? now()->toDateString(),
            'location' => $validated['location'],
            'delivery_id' => $validated['delivery_id'] ?? null,
            'user_id' => $request->user()?->id,
            'notes' => $validated['notes'] ?? null,
            'stock_applied' => $stockApplied,
            'items' => [
                [
                    'plant_id' => $plant->id,
                    'quantity' => (int) $validated['quantity'],
                    'stock_lot_id' => $validated['stock_lot_id'] ?? null,
                    'unit_cost' => $validated['unit_cost'] ?? null,
                ],
            ],
        ]);

        $locLabel = $loss->location === 'delivery' ? 'delivery' : 'nursery';
        if (! $stockApplied) {
            return back()->with('success', "Logged past {$locLabel} loss for '{$plant->name}' ({$validated['quantity']} unit(s), stock unchanged).");
        }

        return back()->with('success', "Recorded {$locLabel} loss for '{$plant->name}' (-{$validated['quantity']} unit(s)).");
    }

    public function bulkLoss(BulkPlantLossRequest $request, PlantLossService $plantLossService): RedirectResponse
    {
        $payload = $request->validated();
        $payload['user_id'] = $request->user()?->id;
        $loss = $plantLossService->recordLoss($payload);
        $count = $loss->items->count();
        $modeNote = $loss->stock_applied ? 'stock updated' : 'history only';

        return redirect()
            ->to('/inventory?tab=losses')
            ->with('success', "Plant loss #{$loss->id} recorded ({$count} plant(s), {$loss->total_units} unit(s) on {$loss->lost_at}, {$modeNote}).");
    }

    public function destroyLoss(PlantLoss $plantLoss, PlantLossService $plantLossService): RedirectResponse
    {
        $id = $plantLoss->id;
        $stockApplied = (bool) $plantLoss->stock_applied;
        $plantLossService->deleteLoss($plantLoss);
        $note = $stockApplied ? ' and stock restored' : '';

        return redirect()
            ->to('/inventory?tab=losses')
            ->with('success', "Plant loss #{$id} removed{$note}.");
    }

    public function destroy(Plant $plant): RedirectResponse
    {
        if (
            $plant->orderItems()->exists()
            || $plant->restockItems()->exists()
            || $plant->plantLossItems()->exists()
            || $plant->deliverySourcingItems()->exists()
        ) {
            return back()->with('error', "Cannot delete '{$plant->name}' because it is referenced by existing order, restock, or sourcing history.");
        }

        $name = $plant->name;
        $plant->delete();

        return back()->with('success', "Plant '{$name}' deleted.");
    }

    public function storeClassification(Request $request, DuplicateCheckService $duplicates): RedirectResponse
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:100',
                function (string $attribute, mixed $value, \Closure $fail) use ($duplicates): void {
                    $existing = $duplicates->findDuplicateClassification((string) $value);
                    if ($existing !== null) {
                        $fail("Classification '{$existing->name}' already exists.");
                    }
                },
            ],
        ]);

        $validated['name'] = trim((string) $validated['name']);
        $classification = Classification::create($validated);

        return back()->with('success', "Classification '{$classification->name}' created.");
    }
}
