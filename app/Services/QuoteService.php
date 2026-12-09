<?php

namespace App\Services;

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use App\Models\AddonProduct;
use App\Models\Business;
use App\Models\MemberAddon;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class QuoteService
{
    public function __construct(private PurchaseAddonService $purchaseAddon) {}

    public function requestQuote(Business $business, User $user, AddonProduct $product, ?string $details = null): MemberAddon
    {
        Gate::forUser($user)->authorize('purchase', [$product, $business]);

        if ($product->pricing_type !== AddonPricingType::Rfq) {
            throw ValidationException::withMessages([
                'addon_product' => 'This product does not use quote-based pricing.',
            ]);
        }

        return DB::transaction(fn (): MemberAddon => $business->memberAddons()->create([
            'addon_product_id' => $product->id,
            'pricing_type' => AddonPricingType::Rfq,
            'currency' => strtoupper($product->currency ?: 'USD'),
            'status' => MemberAddonStatus::PendingQuote,
            'request_details' => $details,
        ]));
    }

    public function submitQuote(MemberAddon $memberAddon, User $admin, string $price, ?string $expiresAt = null): MemberAddon
    {
        abort_unless($admin->isSuperAdmin(), 403);

        return DB::transaction(function () use ($memberAddon, $price, $expiresAt): MemberAddon {
            $locked = MemberAddon::query()->lockForUpdate()->findOrFail($memberAddon->id);
            if ($locked->status !== MemberAddonStatus::PendingQuote) {
                throw ValidationException::withMessages([
                    'member_addon' => 'Only pending quote requests can receive a quote.',
                ]);
            }
            $locked->forceFill([
                'quoted_price' => $price,
                'quote_expires_at' => $expiresAt ?: now()->addDays(30),
                'status' => MemberAddonStatus::Quoted,
            ])->save();

            return $locked->fresh(['addonProduct', 'member']);
        });
    }

    /**
     * @return array{url: string, session_id: string, member_addon: MemberAddon}
     */
    public function acceptQuote(
        MemberAddon $memberAddon,
        User $user,
        string $successUrl,
        string $cancelUrl,
    ): array {
        Gate::forUser($user)->authorize('manage', $memberAddon);
        $memberAddon->loadMissing(['member', 'addonProduct']);
        Gate::forUser($user)->authorize('purchase', [$memberAddon->addonProduct, $memberAddon->member]);
        $wasAlreadyAccepted = $memberAddon->status === MemberAddonStatus::Accepted;

        if ((! $wasAlreadyAccepted && $memberAddon->status !== MemberAddonStatus::Quoted)
            || $memberAddon->quoted_price === null
            || (! $wasAlreadyAccepted && $memberAddon->quote_expires_at !== null && $memberAddon->quote_expires_at->isPast())) {
            if ($memberAddon->status === MemberAddonStatus::Quoted && $memberAddon->quote_expires_at?->isPast()) {
                $memberAddon->forceFill(['status' => MemberAddonStatus::Expired])->save();
            }

            throw ValidationException::withMessages([
                'member_addon' => 'This quote is unavailable or has expired.',
            ]);
        }

        DB::transaction(function () use ($memberAddon, $wasAlreadyAccepted): void {
            $locked = MemberAddon::query()->lockForUpdate()->findOrFail($memberAddon->id);
            if ($wasAlreadyAccepted && $locked->status !== MemberAddonStatus::Accepted) {
                throw ValidationException::withMessages([
                    'member_addon' => 'This quote is no longer available.',
                ]);
            }
            if (! $wasAlreadyAccepted
                && ($locked->status !== MemberAddonStatus::Quoted
                    || ($locked->quote_expires_at !== null && $locked->quote_expires_at->isPast()))) {
                throw ValidationException::withMessages([
                    'member_addon' => 'This quote is unavailable or has expired.',
                ]);
            }
            if (! $wasAlreadyAccepted) {
                $locked->forceFill(['status' => MemberAddonStatus::Accepted])->save();
            }
            $memberAddon->refresh();
        });

        try {
            return $this->purchaseAddon->purchaseAcceptedQuote($memberAddon, $user, $successUrl, $cancelUrl);
        } catch (\Throwable $exception) {
            $memberAddon->forceFill([
                'status' => $wasAlreadyAccepted ? MemberAddonStatus::Accepted : MemberAddonStatus::Quoted,
                'cancelled_at' => null,
            ])->save();
            throw $exception;
        }
    }

    public function declineQuote(MemberAddon $memberAddon, User $user): MemberAddon
    {
        Gate::forUser($user)->authorize('manage', $memberAddon);

        if ($memberAddon->status !== MemberAddonStatus::Quoted
            || ($memberAddon->quote_expires_at !== null && $memberAddon->quote_expires_at->isPast())) {
            throw ValidationException::withMessages([
                'member_addon' => 'Only an unexpired quote can be declined.',
            ]);
        }

        DB::transaction(function () use ($memberAddon): void {
            $locked = MemberAddon::query()->lockForUpdate()->findOrFail($memberAddon->id);
            if ($locked->status !== MemberAddonStatus::Quoted
                || ($locked->quote_expires_at !== null && $locked->quote_expires_at->isPast())) {
                throw ValidationException::withMessages([
                    'member_addon' => 'Only an unexpired quote can be declined.',
                ]);
            }
            $locked->forceFill(['status' => MemberAddonStatus::Declined])->save();
            $memberAddon->refresh();
        });

        return $memberAddon->fresh(['addonProduct']);
    }

    public function expireQuotes(): int
    {
        return MemberAddon::query()
            ->where('status', MemberAddonStatus::Quoted->value)
            ->whereNotNull('quote_expires_at')
            ->where('quote_expires_at', '<=', now())
            ->update(['status' => MemberAddonStatus::Expired->value]);
    }
}
