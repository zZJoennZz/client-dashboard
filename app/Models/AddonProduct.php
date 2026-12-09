<?php

namespace App\Models;

use App\Enums\AddonPricingType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

class AddonProduct extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'description',
        'base_price',
        'pricing_type',
        'lock_in_period_months',
        'setup_fee',
        'currency',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'base_price' => 'decimal:2',
        'setup_fee' => 'decimal:2',
        'pricing_type' => AddonPricingType::class,
        'lock_in_period_months' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (AddonProduct $product): void {
            $type = $product->pricing_type;
            $basePrice = $product->base_price;
            $setupFee = $product->setup_fee;

            if ($type === AddonPricingType::Rfq) {
                if ($basePrice !== null) {
                    throw ValidationException::withMessages([
                        'base_price' => 'Quote-based products cannot have a fixed base price.',
                    ]);
                }

                if ($product->lock_in_period_months !== null || $setupFee !== null) {
                    throw ValidationException::withMessages([
                        'pricing_type' => 'Quote-based products cannot use recurring lock-in periods or setup fees.',
                    ]);
                }

                return;
            }

            if ($basePrice === null || Order::amountInCents($basePrice) <= 0) {
                throw ValidationException::withMessages([
                    'base_price' => 'Priced add-ons must have a price greater than zero.',
                ]);
            }

            if ($type === AddonPricingType::MonthlyLockin && ($product->lock_in_period_months ?? 0) < 1) {
                throw ValidationException::withMessages([
                    'lock_in_period_months' => 'Monthly lock-in products require at least one lock-in month.',
                ]);
            }

            if ($type !== AddonPricingType::MonthlyLockin && $product->lock_in_period_months !== null) {
                throw ValidationException::withMessages([
                    'lock_in_period_months' => 'Lock-in months are only valid for monthly lock-in products.',
                ]);
            }

            if ($type === AddonPricingType::MonthlySetupFee && ($setupFee === null || Order::amountInCents($setupFee) < 0)) {
                throw ValidationException::withMessages([
                    'setup_fee' => 'Monthly products with a setup fee require a non-negative setup fee.',
                ]);
            }

            if ($type !== AddonPricingType::MonthlySetupFee && $setupFee !== null) {
                throw ValidationException::withMessages([
                    'setup_fee' => 'Setup fees are only valid for monthly setup-fee products.',
                ]);
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function memberAddons(): HasMany
    {
        return $this->hasMany(MemberAddon::class);
    }
}
