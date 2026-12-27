<?php

namespace App\Http\Requests\Inventory;

use App\Models\Plant;
use App\Services\DuplicateCheckService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SavePlantRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $routePlant = $this->route('plant');
        $ignoreId = $routePlant instanceof Plant ? $routePlant->id : (is_numeric($routePlant) ? (int) $routePlant : null);

        return [
            'classification_id' => ['required', 'integer', 'exists:classifications,id'],
            'size' => ['nullable', 'string', 'max:30', Rule::in(Plant::SIZES)],
            'name' => [
                'required',
                'string',
                'max:200',
                function (string $attribute, mixed $value, \Closure $fail) use ($ignoreId, $routePlant): void {
                    $effectiveSize = $this->exists('size')
                        ? (trim((string) ($this->input('size') ?? '')) ?: null)
                        : ($routePlant instanceof Plant ? $routePlant->size : 'Medium');
                    $existing = app(DuplicateCheckService::class)->findDuplicatePlant((string) $value, $ignoreId, $effectiveSize);
                    if ($existing !== null) {
                        $sizeSuffix = $existing->size ? " ({$existing->size})" : '';
                        $fail("A plant named '{$existing->name}'{$sizeSuffix} already exists in the catalog.");
                    }
                },
            ],
            'price' => ['required', 'numeric', 'min:0'],
            'pickup_price' => ['nullable', 'numeric', 'min:0'],
            'discounted_price' => ['nullable', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => $ignoreId !== null ? ['required', 'integer', 'min:0'] : ['nullable', 'integer', 'min:0'],
            'supplier_catalog_item_id' => ['nullable', 'integer', 'exists:supplier_catalog_items,id'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'redirect_tab' => ['nullable', 'string', 'in:catalog,restocks'],
        ];
    }
}
