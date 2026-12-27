<?php

namespace App\Http\Requests\Order;

use App\Http\Controllers\OrderController;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $allowsEmptyItems = in_array($this->input('status'), ['will_pickup', 'will_order'], true);
        $primaryId = $this->input('personnel_id');

        return [
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'personnel_id' => ['required', 'integer', 'exists:personnel,id'],
            'secondary_personnel_id' => [
                'nullable',
                'integer',
                'exists:personnel,id',
                function (string $attribute, mixed $value, \Closure $fail) use ($primaryId): void {
                    if ($value !== null && $value !== '' && $primaryId !== null && $primaryId !== '' && (int) $value === (int) $primaryId) {
                        $fail('Choose two different staff members for this pick-up order.');
                    }
                },
            ],
            'ordered_at' => ['nullable', 'string', 'max:50'],
            'status' => ['required', Rule::in(OrderController::STATUSES)],
            'price_type' => ['required', Rule::in(OrderController::PRICE_TYPES)],
            'order_discount' => ['nullable', 'numeric', 'min:0'],
            'shipping_fee' => ['nullable', 'numeric', 'min:0'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'commission_amount' => ['nullable', 'numeric', 'min:0'],
            'secondary_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'secondary_commission_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => $allowsEmptyItems ? ['nullable', 'array'] : ['required', 'array', 'min:1'],
            'items.*.plant_id' => ['required', 'integer', 'exists:plants,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.item_discount' => ['nullable', 'numeric', 'min:0'],
            'items.*.is_freebie' => ['nullable', 'boolean'],
            'confirm_duplicate_order' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'personnel_id.required' => 'Please select a sales handler before saving this order.',
        ];
    }
}
