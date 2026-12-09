<?php

namespace App\Models;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Validation\ValidationException;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'member_id',
        'type',
        'stripe_id',
        'payment_intent_id',
        'charge_id',
        'invoice_id',
        'subscription_id',
        'balance_transaction_id',
        'receipt_url',
        'failure_code',
        'failure_message',
        'stripe_event_id',
        'amount',
        'gross_amount',
        'net_amount',
        'fee_amount',
        'currency',
        'status',
        'refunded_amount',
        'paid_at',
    ];

    protected $casts = [
        'type' => TransactionType::class,
        'status' => TransactionStatus::class,
        'amount' => 'decimal:2',
        'gross_amount' => 'decimal:2',
        'net_amount' => 'decimal:2',
        'fee_amount' => 'decimal:2',
        'refunded_amount' => 'decimal:2',
        'paid_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (Transaction $transaction): void {
            if (Order::amountInCents($transaction->amount) < 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Transaction amount cannot be negative.',
                ]);
            }

            if (Order::amountInCents($transaction->refunded_amount ?? 0) < 0) {
                throw ValidationException::withMessages([
                    'refunded_amount' => 'Refund amounts cannot be negative.',
                ]);
            }
        });
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'member_id');
    }

    public function transactionable(): MorphTo
    {
        return $this->morphTo();
    }
}
