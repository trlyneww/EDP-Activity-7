<?php

namespace App\Http\Controllers;

use App\Http\Requests\Inventory\RestockPlantRequest;
use App\Http\Requests\Inventory\SavePlantRequest;
use App\Models\Classification;
use App\Models\Plant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $classificationId = $request->query('classification_id');
        $stockFilter = (string) $request->query('stock', 'all');

        $allowedSorts = ['name', 'classification', 'price', 'pickup_price', 'discounted_price', 'cost_price', 'stock_quantity'];
        $rawSort = (string) $request->query('sort', 'name');
        $sort = in_array($rawSort, $allowedSorts, true) ? $rawSort : 'name';
        $dir = strtolower((string) $request->query('dir', 'asc')) === 'desc' ? 'desc' : 'asc';

        $query = Plant::query()
            ->select('plants.*')
            ->with('classification:id,name')
            ->when($search !== '', fn ($q) => $q->where('plants.name', 'like', '%'.$search.'%'))
            ->when($classificationId !== null && $classificationId !== '', fn ($q) => $q->where('plants.classification_id', (int) $classificationId))
            ->when($stockFilter === 'low', fn ($q) => $q->where('plants.stock_quantity', '>', 0)->where('plants.stock_quantity', '<=', 5))
            ->when($stockFilter === 'out', fn ($q) => $q->where('plants.stock_quantity', '<=', 0));

        match ($sort) {
            'classification' => $query
                ->leftJoin('classifications', 'classifications.id', '=', 'plants.classification_id')
                ->orderBy('classifications.name', $dir)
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
            'price' => (float) $p->price,
            'pickup_price' => $p->pickup_price !== null ? (float) $p->pickup_price : null,
            'discounted_price' => $p->discounted_price !== null ? (float) $p->discounted_price : null,
            'cost_price' => $p->cost_price !== null ? (float) $p->cost_price : null,
            'previous_cost_price' => $p->previous_cost_price !== null ? (float) $p->previous_cost_price : null,
            'stock_quantity' => (int) $p->stock_quantity,
            'last_restocked_at' => $p->last_restocked_at?->toDateTimeString(),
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
            'summary' => $summary,
            'filters' => [
                'search' => $search,
                'classification_id' => $classificationId ? (int) $classificationId : null,
                'stock' => $stockFilter,
                'sort' => $sort,
                'dir' => $dir,
            ],
        ]);
    }

    public function store(SavePlantRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $validated['last_restocked_at'] = now()->toDateTimeString();

        $plant = Plant::create($validated);

        return back()->with('success', "Plant '{$plant->name}' added to inventory.");
    }

    public function update(SavePlantRequest $request, Plant $plant): RedirectResponse
    {
        $validated = $request->validated();

        $newCost = isset($validated['cost_price']) ? (float) $validated['cost_price'] : null;
        $oldCost = $plant->cost_price !== null ? (float) $plant->cost_price : null;
        if ($newCost !== null && $oldCost !== null && abs($newCost - $oldCost) > 0.0001) {
            $validated['previous_cost_price'] = $oldCost;
        }

        $plant->update($validated);

        return back()->with('success', "Plant '{$plant->name}' updated.");
    }

    public function restock(RestockPlantRequest $request, Plant $plant): RedirectResponse
    {
        $validated = $request->validated();

        $updates = [
            'stock_quantity' => (int) $plant->stock_quantity + (int) $validated['quantity'],
            'last_restocked_at' => now()->toDateTimeString(),
        ];

        if (isset($validated['cost_price']) && $validated['cost_price'] !== null) {
            $newCost = (float) $validated['cost_price'];
            $oldCost = $plant->cost_price !== null ? (float) $plant->cost_price : null;
            if ($oldCost !== null && abs($newCost - $oldCost) > 0.0001) {
                $updates['previous_cost_price'] = $oldCost;
            }
            $updates['cost_price'] = $newCost;
        }

        $plant->update($updates);

        return back()->with('success', "Restocked '{$plant->name}' (+{$validated['quantity']} units).");
    }

    public function destroy(Plant $plant): RedirectResponse
    {
        if ($plant->orderItems()->exists()) {
            return back()->with('error', "Cannot delete '{$plant->name}' because it is referenced by existing order history.");
        }

        $name = $plant->name;
        $plant->delete();

        return back()->with('success', "Plant '{$name}' deleted.");
    }

    public function storeClassification(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', 'unique:classifications,name'],
        ]);

        $classification = Classification::create($validated);

        return back()->with('success', "Classification '{$classification->name}' created.");
    }
}
