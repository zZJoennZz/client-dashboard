<?php

namespace App\Http\Requests;

use App\Models\AddonProduct;
use App\Models\Business;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RequestAddonQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'business_id' => ['required', 'integer', Rule::exists('clients', 'id')],
            'details' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->has('business_id')) {
                    return;
                }

                $product = $this->route('addonProduct');
                $business = Business::query()->find($this->integer('business_id'));
                if (! $product instanceof AddonProduct || ! $business) {
                    return;
                }

                if (! Gate::forUser($this->user())->allows('purchase', [$product, $business])) {
                    $validator->errors()->add('membership', 'An active membership and business-owner access are required to request a quote.');
                }
            },
        ];
    }
}
