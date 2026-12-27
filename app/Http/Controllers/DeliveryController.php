<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Services\DeliveryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class DeliveryController extends Controller
{
    public function store(Request $request, DeliveryService $service): RedirectResponse
    {
        $validated = $request->validate([
            'delivery_date' => ['required', 'date'],
            'area' => ['required', 'string', 'max:120'],
            'personnel_id' => ['nullable', 'integer', 'exists:personnel,id'],
            'driver_fee' => ['nullable', 'numeric', 'min:0'],
            'other_expenses' => ['nullable', 'numeric', 'min:0'],
            'status' => ['required', Rule::in(['scheduled', 'completed'])],
            'skip_stock_deduction' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer', 'exists:orders,id'],
            ...$this->expenseRules(),
            ...$this->deliveredItemsRules(),
            ...$this->sourcingRules(),
        ]);

        $delivery = $service->createDelivery($validated);
        $verb = $delivery->status === 'completed' ? 'logged as completed' : 'scheduled';
        $count = $delivery->orders->count();

        return redirect()
            ->to('/orders?tab=deliveries')
            ->with('success', "Delivery #{$delivery->id} ({$delivery->area}, {$count} order(s)) {$verb}.");
    }

    public function updateSourcing(Request $request, Delivery $delivery, DeliveryService $service): RedirectResponse
    {
        $validated = $request->validate($this->sourcingRules());

        $service->updateSourcing($delivery, $validated['sourcing'] ?? []);

        return redirect()
            ->to('/orders?tab=deliveries')
            ->with('success', "Updated supplier sourcing for Delivery #{$delivery->id}.");
    }

    public function complete(Request $request, Delivery $delivery, DeliveryService $service): RedirectResponse
    {
        $validated = $request->validate([
            'personnel_id' => ['nullable', 'integer', 'exists:personnel,id'],
            'delivery_date' => ['nullable', 'date'],
            'driver_fee' => ['nullable', 'numeric', 'min:0'],
            'other_expenses' => ['nullable', 'numeric', 'min:0'],
            'skip_stock_deduction' => ['nullable', 'boolean'],
            ...$this->expenseRules(),
            ...$this->deliveredItemsRules(),
            ...$this->sourcingRules(),
        ]);

        $hasSourcingPayload = array_key_exists('sourcing', $validated);
        $hasExpensesPayload = array_key_exists('expenses', $validated);
        $driverFee = array_key_exists('driver_fee', $validated) && $validated['driver_fee'] !== null
            ? (float) $validated['driver_fee']
            : null;
        $otherExpenses = array_key_exists('other_expenses', $validated) && $validated['other_expenses'] !== null
            ? (float) $validated['other_expenses']
            : null;
        $deliveredItems = $this->extractDeliveredItemsMap($validated['delivered_items'] ?? null);
        $skipStockDeduction = (bool) ($validated['skip_stock_deduction'] ?? false);

        $completed = $service->completeDelivery(
            $delivery,
            isset($validated['personnel_id']) ? (int) $validated['personnel_id'] : null,
            $validated['delivery_date'] ?? null,
            $hasSourcingPayload ? ($validated['sourcing'] ?? []) : null,
            $driverFee,
            $otherExpenses,
            $deliveredItems,
            $skipStockDeduction,
            $hasExpensesPayload ? ($validated['expenses'] ?? []) : null,
        );

        return redirect()
            ->to('/orders?tab=deliveries')
            ->with('success', "Delivery #{$completed->id} marked delivered.");
    }

    public function destroy(Delivery $delivery, DeliveryService $service): RedirectResponse
    {
        $id = $delivery->id;
        $service->deleteDelivery($delivery);

        return redirect()
            ->to('/orders?tab=deliveries')
            ->with('success', "Delivery schedule #{$id} removed and orders unlinked.");
    }

    private function expenseRules(): array
    {
        return [
            'expenses' => ['nullable', 'array'],
            'expenses.*.expense_category_id' => ['required', 'integer', 'exists:expense_categories,id'],
            'expenses.*.amount' => ['required', 'numeric', 'min:0.01'],
            'expenses.*.description' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function sourcingRules(): array
    {
        return [
            'sourcing' => ['nullable', 'array'],
            'sourcing.*.plant_id' => ['required', 'integer', 'exists:plants,id'],
            'sourcing.*.supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'sourcing.*.quantity' => ['required', 'integer', 'min:1'],
            'sourcing.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'sourcing.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    private function deliveredItemsRules(): array
    {
        return [
            'delivered_items' => ['nullable', 'array'],
            'delivered_items.*.order_item_id' => ['required', 'integer', 'exists:order_items,id'],
            'delivered_items.*.quantity' => ['required', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<int, int>|null
     */
    private function extractDeliveredItemsMap(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['order_item_id']] = max(0, (int) $row['quantity']);
        }

        return $map;
    }
}
