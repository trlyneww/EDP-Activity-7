<?php

namespace App\Http\Requests\Customer;

use App\Http\Controllers\CustomerController;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'fb_name' => ['required_without:first_name', 'nullable', 'string', 'max:150'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
            'contact_no' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:255'],
            'landmark' => ['nullable', 'string', 'max:255'],
            'lead_status' => ['nullable', Rule::in(CustomerController::LEAD_STATUSES)],
            'confirm_duplicate' => ['nullable', 'boolean'],
        ];
    }
}
