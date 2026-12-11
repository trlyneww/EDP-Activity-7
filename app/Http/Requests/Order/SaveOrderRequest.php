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

        return [
            'customer_id' => ['required', 'integer', 'exists:customers,id'],
            'personnel_id' => ['nullable', 'integer', 'exists:personnel,id'],
            'ordered_at' => ['nullable', 'string', 'max:50'],
            'status' => ['required', Rule::in(OrderController::STATUSES)],
            'price_type' => ['required', Rule::in(OrderController::PRICE_TYPES)],
            'order_discount' => ['nullable', 'numeric', 'min:0'],
            'commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'commission_amount' => ['nullable', 'numeric', 'min:0'],
            'items' => $allowsEmptyItems ? ['nullable', 'array'] : ['required', 'array', 'min:1'],
            'items.*.plant_id' => ['required', 'integer', 'exists:plants,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.item_discount' => ['nullable', 'numeric', 'min:0'],
        ];
    }
}
