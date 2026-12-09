<?php

namespace App\Models;

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class MemberAddon extends Model
{
    use HasFactory;

    protected $fillable = [
        'member_id',
        'addon_product_id',
        'pricing_type',
        'lock_in_period_months',
        'setup_fee',
        'currency',
        'status',
        'request_details',
        'quoted_price',
        'quote_expires_at',
        'lock_in_until',
        'cancel_at_period_end',
        'stripe_subscription_id',
        'stripe_payment_intent_id',
        'stripe_checkout_session_id',
        'cancelled_at',
    ];

    protected $casts = [
        'status' => MemberAddonStatus::class,
        'pricing_type' => AddonPricingType::class,
        'lock_in_period_months' => 'integer',
        'setup_fee' => 'decimal:2',
        'quoted_price' => 'decimal:2',
        'quote_expires_at' => 'datetime',
        'lock_in_until' => 'datetime',
        'cancelled_at' => 'datetime',
        'cancel_at_period_end' => 'boolean',
    ];

    public function member(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'member_id');
    }

    public function addonProduct(): BelongsTo
    {
        return $this->belongsTo(AddonProduct::class)->withTrashed();
    }

    public function transactions(): MorphMany
    {
        return $this->morphMany(Transaction::class, 'transactionable');
    }

    public function isLockedIn(): bool
    {
        return $this->lock_in_until !== null && $this->lock_in_until->isFuture();
    }
}
