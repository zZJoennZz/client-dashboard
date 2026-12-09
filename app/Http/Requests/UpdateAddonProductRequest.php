<?php

namespace App\Http\Requests;

use App\Enums\AddonPricingType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAddonProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'pricing_type' => ['sometimes', 'required', Rule::enum(AddonPricingType::class)],
            'base_price' => ['nullable', 'numeric', 'min:0.01', 'decimal:0,2'],
            'lock_in_period_months' => ['nullable', 'integer', 'min:1', 'max:120'],
            'setup_fee' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'currency' => ['sometimes', 'required', 'string', 'size:3', 'alpha'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
