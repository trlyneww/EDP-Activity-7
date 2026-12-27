<?php

namespace App\Http\Requests\Inventory;

use App\Models\PlantLoss;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkPlantLossRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'lost_at' => ['required', 'date'],
            'location' => ['required', Rule::in(PlantLoss::LOCATIONS)],
            'delivery_id' => ['nullable', 'integer', 'exists:deliveries,id'],
            'stock_applied' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.plant_id' => ['required', 'integer', 'exists:plants,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.stock_lot_id' => ['nullable', 'integer', 'exists:inventory_stock_lots,id'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
