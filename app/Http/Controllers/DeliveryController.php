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
            'area' => ['required', Rule::in(Delivery::AREAS)],
            'personnel_id' => ['nullable', 'integer', 'exists:personnel,id'],
            'status' => ['required', Rule::in(['scheduled', 'completed'])],
            'notes' => ['nullable', 'string', 'max:500'],
            'order_ids' => ['required', 'array', 'min:1'],
            'order_ids.*' => ['integer', 'exists:orders,id'],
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
            ...$this->sourcingRules(),
        ]);

        $hasSourcingPayload = array_key_exists('sourcing', $validated);

        $completed = $service->completeDelivery(
            $delivery,
            isset($validated['personnel_id']) ? (int) $validated['personnel_id'] : null,
            $validated['delivery_date'] ?? null,
            $hasSourcingPayload ? ($validated['sourcing'] ?? []) : null,
        );

        return redirect()
            ->to('/orders?tab=deliveries')
            ->with('success', "Delivery #{$completed->id} marked delivered and commissions calculated.");
    }

    public function destroy(Delivery $delivery, DeliveryService $service): RedirectResponse
    {
        $id = $delivery->id;
        $service->deleteDelivery($delivery);

        return redirect()
            ->to('/orders?tab=deliveries')
            ->with('success', "Delivery schedule #{$id} removed and orders unlinked.");
    }

    private function sourcingRules(): array
    {
        return [
            'sourcing' => ['nullable', 'array'],
            'sourcing.*.plant_id' => ['required', 'integer', 'distinct', 'exists:plants,id'],
            'sourcing.*.supplier_id' => ['required', 'integer', 'exists:suppliers,id'],
            'sourcing.*.quantity' => ['required', 'integer', 'min:1'],
            'sourcing.*.unit_cost' => ['required', 'numeric', 'min:0'],
            'sourcing.*.notes' => ['nullable', 'string', 'max:255'],
        ];
    }
}
