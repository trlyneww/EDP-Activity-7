<?php

namespace App\Http\Requests\Personnel;

use App\Models\Personnel;
use App\Services\DuplicateCheckService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class SavePersonnelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'role' => ['nullable', Rule::in(Personnel::ROLES)],
            'default_commission_rate' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'default_trip_fee' => ['nullable', 'numeric', 'min:0'],
            'contact_no' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:150'],
            'address' => ['nullable', 'string', 'max:255'],
            'status' => ['required', Rule::in(['active', 'inactive'])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $routePerson = $this->route('personnel');
            $ignoreId = $routePerson instanceof Personnel
                ? $routePerson->id
                : (is_numeric($routePerson) ? (int) $routePerson : null);

            $duplicate = app(DuplicateCheckService::class)->findDuplicatePersonnel($this->all(), $ignoreId);
            if ($duplicate !== null) {
                $validator->errors()->add($duplicate['field'], $duplicate['message']);
            }
        });
    }
}
