<?php

namespace App\Policies;

use App\Models\AddonProduct;
use App\Models\Business;
use App\Models\User;

class AddonProductPolicy
{
    public function purchase(User $user, AddonProduct $product, Business $business): bool
    {
        if (! $product->is_active || $product->trashed()) {
            return false;
        }

        $isBusinessManager = $user->businesses()
            ->where('clients.id', $business->id)
            ->wherePivot('status', 'active')
            ->where(function ($query): void {
                $query->whereIn('business_user.role', ['owner', 'admin'])
                    ->orWhereIn('business_user.access_level', ['owner', 'admin']);
            })
            ->exists();

        return $isBusinessManager
            && $business->memberships()
                ->where('status', 'active')
                ->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>', now()))
                ->exists();
    }
}
