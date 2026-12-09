<?php

namespace App\Http\Requests;

use App\Models\MemberAddon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SubmitAddonQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isSuperAdmin() ?? false;
    }

    public function rules(): array
    {
        return [
            'quoted_price' => ['required', 'numeric', 'min:0.01', 'decimal:0,2'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $memberAddon = $this->route('memberAddon');
                if ($memberAddon instanceof MemberAddon
                    && $memberAddon->status->value !== 'pending_quote') {
                    $validator->errors()->add('member_addon', 'Only quote requests awaiting a quote can be quoted.');
                }
            },
        ];
    }
}
