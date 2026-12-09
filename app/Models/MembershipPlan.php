<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MembershipPlan extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'description',
        'features',
        'price',
        'monthly_price',
        'yearly_price',
        'currency',
        'billing_interval',
        'is_active',
        'is_default',
        'trial_days',
        'lock_in_months',
        'sort_order',
        'stripe_product_id',
        'stripe_monthly_price_id',
        'stripe_yearly_price_id',
    ];

    protected $casts = [
        'features' => 'array',
        'price' => 'decimal:2',
        'monthly_price' => 'decimal:2',
        'yearly_price' => 'decimal:2',
        'is_active' => 'boolean',
        'is_default' => 'boolean',
        'trial_days' => 'integer',
        'lock_in_months' => 'integer',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saving(function (MembershipPlan $plan): void {
            $interval = self::normalizeInterval((string) ($plan->billing_interval ?: 'month'));

            if ($plan->monthly_price === null && $plan->yearly_price === null && $plan->price !== null) {
                if ($interval === 'year') {
                    $plan->yearly_price = $plan->price;
                } else {
                    $plan->monthly_price = $plan->price;
                }
            }

            if ($plan->price === null) {
                $plan->price = $plan->monthly_price ?? $plan->yearly_price ?? '0.00';
            }

            if (blank($plan->billing_interval)) {
                $plan->billing_interval = $plan->monthly_price !== null ? 'month' : 'year';
            }

            if ($plan->lock_in_months === null) {
                $plan->lock_in_months = 0;
            }
        });
    }

    public static function normalizeInterval(string $interval): string
    {
        return in_array(strtolower(trim($interval)), ['year', 'yearly', 'annual'], true) ? 'year' : 'month';
    }

    public function priceForInterval(string $interval): ?string
    {
        $normalized = self::normalizeInterval($interval);

        if ($normalized === 'year') {
            if ($this->yearly_price !== null) {
                return number_format((float) $this->yearly_price, 2, '.', '');
            }

            return self::normalizeInterval((string) $this->billing_interval) === 'year' && $this->price !== null
                ? number_format((float) $this->price, 2, '.', '')
                : null;
        }

        if ($this->monthly_price !== null) {
            return number_format((float) $this->monthly_price, 2, '.', '');
        }

        return self::normalizeInterval((string) $this->billing_interval) === 'month' && $this->price !== null
            ? number_format((float) $this->price, 2, '.', '')
            : null;
    }

    public function stripePriceIdForInterval(string $interval): ?string
    {
        return self::normalizeInterval($interval) === 'year'
            ? $this->stripe_yearly_price_id
            : $this->stripe_monthly_price_id;
    }

    public function supportsInterval(string $interval): bool
    {
        return $this->priceForInterval($interval) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toTierArray(): array
    {
        $monthlyPrice = $this->priceForInterval('month');
        $yearlyPrice = $this->priceForInterval('year');

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'features' => array_values(array_filter(array_map('strval', $this->features ?? []), fn (string $feature): bool => trim($feature) !== '')),
            'currency' => $this->currency ?: 'USD',
            'monthly_price' => $monthlyPrice,
            'yearly_price' => $yearlyPrice,
            'lock_in_months' => (int) ($this->lock_in_months ?? 0),
            'trial_days' => (int) ($this->trial_days ?? 0),
            'is_active' => (bool) $this->is_active,
            'is_default' => (bool) $this->is_default,
            'sort_order' => (int) ($this->sort_order ?? 0),
            'has_stripe_monthly' => filled($this->stripe_monthly_price_id),
            'has_stripe_yearly' => filled($this->stripe_yearly_price_id),
        ];
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'plan_id');
    }
}
