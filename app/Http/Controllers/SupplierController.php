<?php

namespace App\Http\Controllers;

use App\Models\Supplier;
use App\Models\SupplierCatalogItem;
use App\Services\DuplicateCheckService;
use App\Services\SupplierService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SupplierController extends Controller
{
    public function index(Request $request, SupplierService $service): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');

        return Inertia::render('Suppliers/Index', [
            'suppliers' => $service->listSuppliers($search, $status),
            'summary' => $service->getSummary(),
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
        ]);
    }

    public function show(Supplier $supplier, SupplierService $service): Response
    {
        return Inertia::render('Suppliers/Show', $service->getSupplierDetail($supplier));
    }

    public function store(Request $request, DuplicateCheckService $duplicates): RedirectResponse
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:150',
                function (string $attribute, mixed $value, \Closure $fail) use ($duplicates): void {
                    $existing = $duplicates->findDuplicateSupplier((string) $value);
                    if ($existing !== null) {
                        $fail("Supplier '{$existing->name}' already exists.");
                    }
                },
            ],
            'contact_no' => ['nullable', 'string', 'max:60'],
            'location' => ['nullable', 'string', 'max:200'],
            'status' => ['required', Rule::in(Supplier::STATUSES)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated['name'] = trim((string) $validated['name']);
        $supplier = Supplier::create($validated);

        return redirect()
            ->route('suppliers.show', $supplier)
            ->with('success', "Supplier '{$supplier->name}' created.");
    }

    public function update(Request $request, Supplier $supplier, DuplicateCheckService $duplicates): RedirectResponse
    {
        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:150',
                function (string $attribute, mixed $value, \Closure $fail) use ($duplicates, $supplier): void {
                    $existing = $duplicates->findDuplicateSupplier((string) $value, $supplier->id);
                    if ($existing !== null) {
                        $fail("Supplier '{$existing->name}' already exists.");
                    }
                },
            ],
            'contact_no' => ['nullable', 'string', 'max:60'],
            'location' => ['nullable', 'string', 'max:200'],
            'status' => ['required', Rule::in(Supplier::STATUSES)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $validated['name'] = trim((string) $validated['name']);
        $supplier->update($validated);

        return back()->with('success', "Supplier '{$supplier->name}' updated.");
    }

    public function updateStatus(Request $request, Supplier $supplier): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(Supplier::STATUSES)],
        ]);

        $supplier->update(['status' => $validated['status']]);

        return back()->with('success', "Supplier '{$supplier->name}' marked {$validated['status']}.");
    }

    public function updatePricelist(Request $request, Supplier $supplier, SupplierService $service): RedirectResponse
    {
        $validated = $request->validate([
            'prices' => ['required', 'array'],
            'prices.*.plant_id' => ['required', 'integer', 'exists:plants,id'],
            'prices.*.unit_price' => ['nullable', 'numeric', 'min:0'],
        ]);

        $pricedCount = $service->syncPricelist($supplier, $validated['prices']);

        return back()->with('success', "Saved pricelist for '{$supplier->name}' ({$pricedCount} plant price(s) set).");
    }

    public function storeCatalogItem(Request $request, Supplier $supplier, DuplicateCheckService $duplicates): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'size' => ['nullable', 'string', 'max:40'],
            'unit_price' => ['required', 'numeric', 'min:0'],
        ]);

        $cleanName = trim((string) $validated['name']);
        $cleanSize = trim((string) ($validated['size'] ?? ''));
        $unitPrice = round((float) $validated['unit_price'], 2);

        $existing = $duplicates->findMatchingSupplierCatalogItem($supplier->id, $cleanName, $cleanSize);
        if ($existing !== null) {
            $existing->update([
                'name' => $cleanName,
                'size' => $cleanSize,
                'unit_price' => $unitPrice,
            ]);
        } else {
            SupplierCatalogItem::create([
                'supplier_id' => $supplier->id,
                'name' => $cleanName,
                'size' => $cleanSize,
                'unit_price' => $unitPrice,
                'plant_id' => null,
            ]);
        }

        return back()->with('success', "Saved '{$cleanName}' in {$supplier->name}'s catalog.");
    }

    public function destroyCatalogItem(Supplier $supplier, SupplierCatalogItem $catalogItem): RedirectResponse
    {
        if ((int) $catalogItem->supplier_id !== (int) $supplier->id) {
            abort(404);
        }

        $name = $catalogItem->name;
        $catalogItem->delete();

        return back()->with('success', "Removed '{$name}' from {$supplier->name}'s catalog.");
    }

    public function destroy(Supplier $supplier): RedirectResponse
    {
        if ($supplier->restocks()->exists() || $supplier->deliverySourcingItems()->exists()) {
            return back()->with('error', "Cannot delete '{$supplier->name}' because it has recorded purchase history. Set its status to Inactive instead.");
        }

        $name = $supplier->name;
        $supplier->delete();

        return redirect('/suppliers')->with('success', "Supplier '{$name}' deleted.");
    }
}
