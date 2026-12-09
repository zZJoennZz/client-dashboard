<?php

namespace App\Policies;

use App\Models\MemberAddon;
use App\Models\User;

class MemberAddonPolicy
{
    public function view(User $user, MemberAddon $memberAddon): bool
    {
        return $user->isSuperAdmin()
            || $user->businesses()
                ->where('clients.id', $memberAddon->member_id)
                ->wherePivot('status', 'active')
                ->exists();
    }

    public function manage(User $user, MemberAddon $memberAddon): bool
    {
        return $user->isSuperAdmin()
            || $user->businesses()
                ->where('clients.id', $memberAddon->member_id)
                ->wherePivot('status', 'active')
                ->where(function ($query): void {
                    $query->whereIn('business_user.role', ['owner', 'admin'])
                        ->orWhereIn('business_user.access_level', ['owner', 'admin']);
                })
                ->exists();
    }
}
