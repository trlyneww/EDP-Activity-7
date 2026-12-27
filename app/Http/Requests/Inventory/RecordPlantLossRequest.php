<?php

namespace App\Http\Requests\Inventory;

use App\Models\PlantLoss;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordPlantLossRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'quantity' => ['required', 'integer', 'min:1'],
            'lost_at' => ['nullable', 'date'],
            'location' => ['required', Rule::in(PlantLoss::LOCATIONS)],
            'delivery_id' => ['nullable', 'integer', 'exists:deliveries,id'],
            'stock_lot_id' => ['nullable', 'integer', 'exists:inventory_stock_lots,id'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'stock_applied' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
