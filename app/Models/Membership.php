<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Membership extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_id',
        'plan_id',
        'billing_interval',
        'status',
        'payment_status',
        'start_date',
        'activated_at',
        'end_date',
        'lock_in_months',
        'lock_in_ends_at',
        'cancelled_at',
        'cancel_at_period_end',
        'cancellation_reason',
        'metadata',
        'stripe_customer_id',
        'stripe_subscription_id',
        'stripe_checkout_session_id',
    ];

    protected $casts = [
        'start_date' => 'date',
        'activated_at' => 'datetime',
        'end_date' => 'datetime',
        'lock_in_months' => 'integer',
        'lock_in_ends_at' => 'datetime',
        'cancelled_at' => 'datetime',
        'cancel_at_period_end' => 'boolean',
        'metadata' => 'array',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'business_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'plan_id');
    }

    public function transactions(): MorphMany
    {
        return $this->morphMany(Transaction::class, 'transactionable');
    }

    public function isLockedIn(): bool
    {
        return $this->lock_in_ends_at !== null && $this->lock_in_ends_at->isFuture();
    }

    public function canSelfCancel(): bool
    {
        return $this->status === 'active'
            && ! $this->cancel_at_period_end
            && ! $this->isLockedIn();
    }

    public function applyLockInFromPlan(MembershipPlan $plan, ?CarbonInterface $anchor = null): void
    {
        $months = max(0, (int) ($plan->lock_in_months ?? 0));
        $base = $anchor ?? $this->activated_at ?? now();

        $this->lock_in_months = $months;
        $this->lock_in_ends_at = $months > 0 ? $base->copy()->addMonths($months) : null;
    }

    public function activate(): void
    {
        $this->loadMissing('plan');
        $activatedAt = $this->activated_at ?? now();
        $lockInMonths = max(0, (int) ($this->lock_in_months ?: $this->plan?->lock_in_months ?: 0));
        $lockInEndsAt = $this->lock_in_ends_at ?? ($lockInMonths > 0 ? $activatedAt->copy()->addMonths($lockInMonths) : null);

        $this->update([
            'status' => 'active',
            'payment_status' => $this->payment_status ?: 'paid',
            'activated_at' => $activatedAt,
            'start_date' => $this->start_date ?? $activatedAt->toDateString(),
            'lock_in_months' => $lockInMonths,
            'lock_in_ends_at' => $lockInEndsAt,
            'cancelled_at' => null,
            'cancel_at_period_end' => false,
        ]);
    }
}
