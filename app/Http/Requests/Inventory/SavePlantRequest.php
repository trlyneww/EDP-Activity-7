<?php

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;

class SavePlantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'classification_id' => ['required', 'integer', 'exists:classifications,id'],
            'name' => ['required', 'string', 'max:200'],
            'price' => ['required', 'numeric', 'min:0'],
            'pickup_price' => ['nullable', 'numeric', 'min:0'],
            'discounted_price' => ['nullable', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['required', 'integer', 'min:0'],
            'supplier_catalog_item_id' => ['nullable', 'integer', 'exists:supplier_catalog_items,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'redirect_tab' => ['nullable', 'string', 'in:catalog,restocks'],
        ];
    }
}
