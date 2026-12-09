<?php

namespace App\Services;

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use App\Models\MemberAddon;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CancelAddonService
{
    public function __construct(private StripePaymentService $stripe) {}

    public function cancel(MemberAddon $memberAddon, User $user): MemberAddon
    {
        Gate::forUser($user)->authorize('manage', $memberAddon);

        if ($memberAddon->status !== MemberAddonStatus::Active) {
            throw ValidationException::withMessages([
                'member_addon' => 'Only active add-ons can be cancelled.',
            ]);
        }

        if ($memberAddon->cancel_at_period_end) {
            throw ValidationException::withMessages([
                'member_addon' => 'This add-on is already scheduled to cancel at the end of its billing period.',
            ]);
        }

        if ($memberAddon->isLockedIn()) {
            throw ValidationException::withMessages([
                'member_addon' => sprintf(
                    'This add-on is locked in until %s and cannot be cancelled yet.',
                    $memberAddon->lock_in_until->format('M j, Y')
                ),
            ]);
        }

        if (($memberAddon->pricing_type ?? $memberAddon->addonProduct?->pricing_type) === AddonPricingType::MonthlyLockin
            && $memberAddon->lock_in_until === null) {
            throw ValidationException::withMessages([
                'member_addon' => 'The add-on lock-in period has not been confirmed yet.',
            ]);
        }

        if (blank($memberAddon->stripe_subscription_id)) {
            throw ValidationException::withMessages([
                'member_addon' => 'This add-on does not have a cancellable Stripe subscription.',
            ]);
        }

        $this->stripe->client()->subscriptions->update($memberAddon->stripe_subscription_id, [
            'cancel_at_period_end' => true,
        ]);

        return DB::transaction(function () use ($memberAddon): MemberAddon {
            $locked = MemberAddon::query()->lockForUpdate()->findOrFail($memberAddon->id);
            $locked->forceFill([
                'cancel_at_period_end' => true,
                'cancelled_at' => now(),
            ])->save();

            return $locked->fresh(['addonProduct']);
        });
    }
}
