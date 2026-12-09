<?php

namespace App\Http\Requests;

use App\Models\MemberAddon;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class AcceptAddonQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        $memberAddon = $this->route('memberAddon');

        if (! $memberAddon instanceof MemberAddon) {
            return false;
        }

        $memberAddon->loadMissing(['member', 'addonProduct']);

        return Gate::forUser($this->user())->allows('manage', $memberAddon)
            && Gate::forUser($this->user())->allows('purchase', [$memberAddon->addonProduct, $memberAddon->member]);
    }

    public function rules(): array
    {
        return [];
    }
}
