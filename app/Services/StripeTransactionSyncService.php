<?php

namespace App\Services;

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\MemberAddon;
use App\Models\Membership;
use App\Models\Order;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Stripe\StripeClient;
use Throwable;

class StripeTransactionSyncService
{
    public function recordLegacyOrderCheckout(Order $order, object $session, string $sessionId): void
    {
        $paymentIntentId = $this->stripeId(data_get($session, 'payment_intent'));
        $amount = (int) ($session->amount_total ?? 0);
        $details = $this->stripeDetails([
            'payment_intent_id' => $paymentIntentId,
            'gross_amount' => $amount,
        ]);

        DB::transaction(fn () => $this->upsertTransaction(
            $order,
            $order->business_id,
            TransactionType::AddonOneTime,
            $paymentIntentId ?: $sessionId,
            $amount > 0 ? $amount : Order::amountInCents($order->total),
            (string) ($session->currency ?? $order->currency),
            TransactionStatus::Succeeded,
            now(),
            $details,
        ));
    }



    public function handleOrderPaymentIntent(object $intent, bool $succeeded): void
    {
        $metadata = $this->metadata($intent->metadata ?? null);
        $orderId = (int) ($metadata['order_id'] ?? 0);
        $paymentIntentId = (string) ($intent->id ?? '');
        if ($orderId <= 0 || $paymentIntentId === '') {
            return;
        }

        DB::transaction(function () use ($orderId, $intent, $paymentIntentId, $succeeded): void {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if (! $order) {
                return;
            }

            $pending = $order->transactions()
                ->where('status', TransactionStatus::Pending->value)
                ->where('type', TransactionType::AddonOneTime->value)
                ->first();
            if ($pending && $pending->stripe_id !== $paymentIntentId
                && ! $order->transactions()->where('stripe_id', $paymentIntentId)->where('type', TransactionType::AddonOneTime->value)->exists()) {
                $pending->forceFill(['stripe_id' => $paymentIntentId])->save();
            }

            if ($succeeded) {
                $alreadyRecorded = $order->payments()->where('reference', $paymentIntentId)->where('status', 'confirmed')->exists();
                if (! $alreadyRecorded) {
                    $order->payments()->create([
                        'amount' => Order::formatCents((int) ($intent->amount_received ?? $intent->amount ?? 0)),
                        'currency' => strtoupper((string) ($intent->currency ?? $order->currency)),
                        'payment_date' => now()->toDateString(),
                        'method' => 'stripe',
                        'reference' => $paymentIntentId,
                        'notes' => 'Paid via Stripe PaymentIntent',
                        'recorded_by' => $order->user_id,
                        'status' => 'confirmed',
                    ]);
                }
                $order->synchronizePaymentStatus();
            }

            $amount = (int) ($succeeded
                ? ($intent->amount_received ?? $intent->amount ?? 0)
                : ($intent->amount ?? 0));
            $this->upsertTransaction(
                $order,
                $order->business_id,
                TransactionType::AddonOneTime,
                $paymentIntentId,
                $amount,
                (string) ($intent->currency ?? $order->currency),
                $succeeded ? TransactionStatus::Succeeded : TransactionStatus::Failed,
                $succeeded ? now() : null,
                $this->stripeDetails([
                    'payment_intent_id' => $paymentIntentId,
                    'gross_amount' => $amount,
                    'failure_code' => data_get($intent, 'last_payment_error.code'),
                    'failure_message' => data_get($intent, 'last_payment_error.message'),
                ]),
            );
        });
    }

    public function handleOrderCheckoutSession(object $session, bool $failed = false, bool $expired = false): void
    {
        $metadata = $this->metadata($session->metadata ?? null);
        $orderId = (int) ($metadata['order_id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        $paymentIntentId = $this->stripeId($session->payment_intent ?? null);
        $reference = $paymentIntentId ?: (string) ($session->id ?? '');
        if ($reference === '') {
            return;
        }

        DB::transaction(function () use ($orderId, $session, $failed, $expired, $paymentIntentId, $reference): void {
            $order = Order::query()->lockForUpdate()->find($orderId);
            if (! $order) {
                return;
            }

            $status = $failed ? TransactionStatus::Failed
                : ($expired ? TransactionStatus::Failed : TransactionStatus::Pending);
            if (! $failed && ! $expired && ($session->payment_status ?? null) === 'paid') {
                $status = TransactionStatus::Succeeded;
                $alreadyRecorded = $order->payments()->where('reference', $reference)->where('status', 'confirmed')->exists();
                if (! $alreadyRecorded) {
                    $order->payments()->create([
                        'amount' => $order->total,
                        'currency' => $order->currency,
                        'payment_date' => now()->toDateString(),
                        'method' => 'stripe',
                        'reference' => $reference,
                        'notes' => 'Paid via Stripe Checkout',
                        'recorded_by' => $order->user_id,
                        'status' => 'confirmed',
                    ]);
                }
                $order->synchronizePaymentStatus();
            }

            $order->forceFill([
                'stripe_checkout_session_id' => $session->id ?? $order->stripe_checkout_session_id,
                'stripe_payment_intent_id' => $paymentIntentId ?: $order->stripe_payment_intent_id,
                'status' => in_array($order->status, ['draft', 'cancelled'], true) && $status === TransactionStatus::Succeeded
                    ? 'submitted'
                    : $order->status,
            ])->save();

            $pending = $order->transactions()
                ->where('stripe_id', (string) ($session->id ?? ''))
                ->where('type', TransactionType::AddonOneTime->value)
                ->where('status', TransactionStatus::Pending->value)
                ->first();
            if ($pending && $pending->stripe_id !== $reference
                && ! $order->transactions()->where('stripe_id', $reference)->where('type', TransactionType::AddonOneTime->value)->exists()) {
                $pending->forceFill(['stripe_id' => $reference])->save();
            }

            $this->upsertTransaction(
                $order,
                $order->business_id,
                TransactionType::AddonOneTime,
                $reference,
                (int) ($session->amount_total ?? Order::amountInCents($order->total)),
                (string) ($session->currency ?? $order->currency),
                $status,
                $status === TransactionStatus::Succeeded ? now() : null,
                $this->stripeDetails([
                    'payment_intent_id' => $paymentIntentId,
                    'gross_amount' => (int) ($session->amount_total ?? Order::amountInCents($order->total)),
                    'failure_code' => $failed ? 'checkout_payment_failed' : ($expired ? 'checkout_expired' : null),
                ]),
            );
        });
    }

    public function recordMembershipCheckout(Membership $membership, object $session, string $sessionId): void
    {
        $subscriptionObject = is_object($session->subscription) ? $session->subscription : null;
        $subscriptionId = $subscriptionObject?->id
            ?? (is_string($session->subscription) ? $session->subscription : null);
        $invoiceId = $this->stripeId(data_get($session, 'invoice'))
            ?? $this->stripeId(data_get($subscriptionObject, 'latest_invoice'));
        $paymentIntentId = $this->stripeId(data_get($session, 'payment_intent'));
        $amount = (int) ($session->amount_total ?? 0);

        if ($amount <= 0) {
            $amount = $subscriptionObject && isset($subscriptionObject->latest_invoice)
                ? (int) data_get($subscriptionObject, 'latest_invoice.amount_paid', 0)
                : 0;
        }
        if ($amount <= 0) {
            return;
        }

        $details = $this->stripeDetails([
            'payment_intent_id' => $paymentIntentId,
            'invoice_id' => $invoiceId,
            'subscription_id' => $subscriptionId,
            'gross_amount' => $amount,
        ]);

        DB::transaction(fn () => $this->upsertTransaction(
            $membership,
            $membership->business_id,
            TransactionType::SubscriptionRenewal,
            $invoiceId ?: $paymentIntentId ?: $sessionId,
            $amount,
            (string) ($session->currency ?? 'usd'),
            TransactionStatus::Succeeded,
            now(),
            $details,
        ));
    }

    public function handleCheckoutSession(object $session, bool $asyncFailure = false, bool $expired = false): void
    {
        $metadata = $this->metadata($session->metadata ?? null);
        if (($metadata['checkout_type'] ?? null) !== 'addon_product') {
            return;
        }

        $memberAddon = MemberAddon::query()->find((int) ($metadata['member_addon_id'] ?? 0));
        if (! $memberAddon) {
            return;
        }

        $paymentIntentId = $this->stripeId($session->payment_intent ?? null);
        $isPaid = ($session->payment_status ?? null) === 'paid';
        DB::transaction(function () use ($memberAddon, $session, $paymentIntentId, $isPaid, $asyncFailure, $expired): void {
            $locked = MemberAddon::query()->lockForUpdate()->findOrFail($memberAddon->id);
            $pricingType = $this->pricingType($locked);
            $locked->forceFill([
                'stripe_checkout_session_id' => $session->id ?? $locked->stripe_checkout_session_id,
                'stripe_payment_intent_id' => $paymentIntentId ?: $locked->stripe_payment_intent_id,
                'status' => $expired
                    ? ($pricingType === AddonPricingType::Rfq ? MemberAddonStatus::Accepted : MemberAddonStatus::Expired)
                    : ($asyncFailure
                        ? ($pricingType === AddonPricingType::Rfq ? MemberAddonStatus::Accepted : MemberAddonStatus::PendingPayment)
                        : ($isPaid
                            ? MemberAddonStatus::Active
                            : ($pricingType === AddonPricingType::Rfq ? MemberAddonStatus::Accepted : MemberAddonStatus::PendingPayment))),
            ])->save();

            if (in_array($pricingType, [AddonPricingType::MonthlyLockin, AddonPricingType::MonthlySetupFee], true)) {
                $subscriptionId = $this->stripeId($session->subscription ?? null);
                if ($subscriptionId) {
                    $attributes = ['stripe_subscription_id' => $subscriptionId];
                    if ($pricingType === AddonPricingType::MonthlyLockin && $isPaid && $locked->lock_in_until === null) {
                        $attributes['lock_in_until'] = now()->addMonths(
                            (int) ($locked->lock_in_period_months ?? $locked->addonProduct->lock_in_period_months)
                        );
                    }
                    $locked->forceFill($attributes)->save();
                }
            }

            $transaction = $locked->transactions()
                ->whereIn('stripe_id', array_values(array_filter([
                    $session->id ?? null,
                    $paymentIntentId,
                ])))
                ->latest('id')
                ->first();

            if ($transaction) {
                $details = $this->stripeDetails([
                    'payment_intent_id' => $paymentIntentId,
                    'subscription_id' => $this->stripeId($session->subscription ?? null),
                    'invoice_id' => $this->stripeId(data_get($session, 'invoice')),
                    'gross_amount' => (int) ($session->amount_total ?? 0),
                ]);
                $transaction->forceFill([
                    'stripe_id' => $paymentIntentId ?: $transaction->stripe_id,
                    'status' => ($asyncFailure || $expired)
                        ? TransactionStatus::Failed
                        : ($isPaid ? TransactionStatus::Succeeded : TransactionStatus::Pending),
                    'paid_at' => $isPaid ? now() : null,
                    'payment_intent_id' => $details['payment_intent_id'] ?? null,
                    'charge_id' => $details['charge_id'] ?? null,
                    'invoice_id' => $details['invoice_id'] ?? null,
                    'subscription_id' => $details['subscription_id'] ?? null,
                    'balance_transaction_id' => $details['balance_transaction_id'] ?? null,
                    'receipt_url' => $details['receipt_url'] ?? null,
                    'gross_amount' => isset($details['gross_amount'])
                        ? Order::formatCents((int) $details['gross_amount'])
                        : null,
                    'net_amount' => isset($details['net_amount'])
                        ? Order::formatCents((int) $details['net_amount'])
                        : null,
                    'fee_amount' => isset($details['fee_amount'])
                        ? Order::formatCents((int) $details['fee_amount'])
                        : 0,
                ])->save();
            }
        });
    }

    public function handlePaymentIntent(object $intent, bool $succeeded): void
    {
        $metadata = $this->metadata($intent->metadata ?? null);
        $memberAddon = MemberAddon::query()
            ->with('addonProduct')
            ->when(isset($metadata['member_addon_id']), fn ($query) => $query->whereKey((int) $metadata['member_addon_id']))
            ->when(! isset($metadata['member_addon_id']), fn ($query) => $query->where('stripe_payment_intent_id', $intent->id ?? ''))
            ->first();
        if (! $memberAddon) {
            return;
        }

        $pricingType = $this->pricingType($memberAddon);
        if (in_array($pricingType, [AddonPricingType::MonthlyLockin, AddonPricingType::MonthlySetupFee], true)) {
            return;
        }

        $type = $pricingType === AddonPricingType::Rfq
            ? TransactionType::AddonRfq
            : TransactionType::AddonOneTime;
        DB::transaction(function () use ($memberAddon, $intent, $succeeded, $type): void {
            $locked = MemberAddon::query()->lockForUpdate()->findOrFail($memberAddon->id);
            $paymentIntentId = (string) ($intent->id ?? '');
            $transaction = $locked->transactions()
                ->where('type', $type->value)
                ->where(function ($query) use ($paymentIntentId): void {
                    $query->where('stripe_id', $paymentIntentId)
                        ->orWhere('status', TransactionStatus::Pending->value);
                })
                ->latest('id')
                ->first();

            if (! $transaction) {
                $transaction = $locked->transactions()->make([
                    'member_id' => $locked->member_id,
                    'type' => $type,
                    'stripe_id' => $paymentIntentId,
                ]);
            }

            $transaction->forceFill([
                'stripe_id' => $paymentIntentId,
                'amount' => Order::formatCents((int) ($succeeded ? ($intent->amount_received ?? $intent->amount ?? 0) : ($intent->amount ?? 0))),
                'currency' => strtoupper((string) ($intent->currency ?? $locked->addonProduct->currency ?? 'usd')),
                'status' => $succeeded ? TransactionStatus::Succeeded : TransactionStatus::Failed,
                'paid_at' => $succeeded ? now() : null,
                ...$this->stripeDetails([
                    'payment_intent_id' => $paymentIntentId,
                    'gross_amount' => (int) ($succeeded ? ($intent->amount_received ?? $intent->amount ?? 0) : ($intent->amount ?? 0)),
                    'failure_code' => data_get($intent, 'last_payment_error.code'),
                    'failure_message' => data_get($intent, 'last_payment_error.message'),
                ]),
            ])->save();

            $locked->forceFill([
                'stripe_payment_intent_id' => $paymentIntentId,
                'status' => $succeeded
                    ? MemberAddonStatus::Active
                    : ($type === TransactionType::AddonRfq ? MemberAddonStatus::Accepted : MemberAddonStatus::PendingPayment),
            ])->save();
        });
    }

    public function handleInvoice(object $invoice, bool $succeeded): void
    {
        $subscriptionId = $this->stripeId($invoice->subscription ?? null)
            ?? $this->stripeId(data_get($invoice, 'parent.subscription_details.subscription'));
        if (! $subscriptionId) {
            return;
        }

        $metadata = $this->metadata(
            data_get($invoice, 'subscription_details.metadata')
            ?? data_get($invoice, 'parent.subscription_details.metadata')
        );
        $memberAddon = MemberAddon::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->when(isset($metadata['member_addon_id']), fn ($query) => $query->orWhereKey((int) $metadata['member_addon_id']))
            ->with('addonProduct')
            ->first();

        if ($memberAddon) {
            $this->recordAddonInvoice($memberAddon, $invoice, $succeeded, $subscriptionId);

            return;
        }

        $membership = Membership::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->when(isset($metadata['membership_id']), fn ($query) => $query->orWhereKey((int) $metadata['membership_id']))
            ->first();
        if (! $membership) {
            return;
        }

        DB::transaction(function () use ($membership, $invoice, $succeeded, $subscriptionId): void {
            $amount = $succeeded ? (int) ($invoice->amount_paid ?? 0) : (int) ($invoice->amount_due ?? 0);
            $invoiceId = (string) ($invoice->id ?? '');
            if ($invoiceId !== '' && $amount > 0) {
                $this->upsertTransaction(
                    $membership,
                    $membership->business_id,
                    TransactionType::SubscriptionRenewal,
                    $invoiceId,
                    $amount,
                    (string) ($invoice->currency ?? 'usd'),
                    $succeeded ? TransactionStatus::Succeeded : TransactionStatus::Failed,
                    $succeeded ? $this->invoicePaidAt($invoice) : null,
                    $this->stripeDetails([
                        'invoice_id' => $invoiceId,
                        'subscription_id' => $subscriptionId,
                        'payment_intent_id' => $this->stripeId(data_get($invoice, 'payment_intent')),
                        'gross_amount' => $amount,
                        'failure_code' => data_get($invoice, 'last_finalization_error.code'),
                        'failure_message' => data_get($invoice, 'last_finalization_error.message'),
                    ]),
                );
            }

            $membership->forceFill([
                'status' => $membership->status === 'cancelled' ? 'cancelled' : ($succeeded ? 'active' : 'delinquent'),
                'payment_status' => $succeeded ? 'paid' : 'past_due',
                ...($succeeded && ($periodEnd = data_get($invoice, 'lines.data.0.period.end'))
                    ? ['end_date' => Carbon::createFromTimestamp((int) $periodEnd)]
                    : []),
            ])->save();
        });
    }

    public function handleRefund(object $charge): void
    {
        $chargeId = (string) ($charge->id ?? '');
        $paymentIntentId = $this->stripeId($charge->payment_intent ?? null);
        $invoiceId = $this->stripeId($charge->invoice ?? null);
        if (! $paymentIntentId && ! $invoiceId && $chargeId === '') {
            return;
        }

        $query = Transaction::query()->where(function ($builder) use ($paymentIntentId, $invoiceId, $chargeId): void {
            if ($paymentIntentId) {
                $builder->where('stripe_id', $paymentIntentId);
            }
            if ($invoiceId) {
                $builder->orWhere('stripe_id', $invoiceId);
            }
            if (! $paymentIntentId && ! $invoiceId && $chargeId !== '') {
                $builder->orWhere('stripe_id', $chargeId);
            }
        });

        $refunded = $query->orderBy('id')->get();
        if ($refunded->isEmpty()) {
            return;
        }

        $remainingRefund = (int) ($charge->amount_refunded ?? 0);
        foreach ($refunded as $transaction) {
            $transactionAmount = Order::amountInCents($transaction->amount);
            $componentRefund = min($remainingRefund, $transactionAmount);
            $remainingRefund -= $componentRefund;
            $details = $this->stripeDetails([
                'charge_id' => $chargeId,
                'payment_intent_id' => $paymentIntentId,
                'invoice_id' => $invoiceId,
            ]);
            $transaction->forceFill([
                'refunded_amount' => Order::formatCents($componentRefund),
                'status' => $transactionAmount > 0 && $componentRefund >= $transactionAmount
                    ? TransactionStatus::Refunded
                    : $transaction->status,
                'charge_id' => $details['charge_id'] ?? $transaction->charge_id,
                'payment_intent_id' => $details['payment_intent_id'] ?? $transaction->payment_intent_id,
                'invoice_id' => $details['invoice_id'] ?? $transaction->invoice_id,
                'balance_transaction_id' => $details['balance_transaction_id'] ?? $transaction->balance_transaction_id,
                'receipt_url' => $details['receipt_url'] ?? $transaction->receipt_url,
            ])->save();
        }
    }

    private function recordAddonInvoice(MemberAddon $memberAddon, object $invoice, bool $succeeded, string $subscriptionId): void
    {
        DB::transaction(function () use ($memberAddon, $invoice, $succeeded, $subscriptionId): void {
            $locked = MemberAddon::query()->with('addonProduct')->lockForUpdate()->findOrFail($memberAddon->id);
            $invoiceId = (string) ($invoice->id ?? '');
            $currency = (string) ($invoice->currency ?? $locked->addonProduct->currency ?? 'usd');
            $paidAmount = $succeeded ? (int) ($invoice->amount_paid ?? 0) : (int) ($invoice->amount_due ?? 0);

            foreach ($this->invoiceComponents($locked, $invoice, $paidAmount) as $component) {
                if ($component['amount'] <= 0 || $invoiceId === '') {
                    continue;
                }

                $this->upsertTransaction(
                    $locked,
                    $locked->member_id,
                    $component['type'],
                    $invoiceId,
                    $component['amount'],
                    $currency,
                    $succeeded ? TransactionStatus::Succeeded : TransactionStatus::Failed,
                    $succeeded ? $this->invoicePaidAt($invoice) : null,
                    $this->stripeDetails([
                        'invoice_id' => $invoiceId,
                        'subscription_id' => $subscriptionId,
                        'payment_intent_id' => $this->stripeId(data_get($invoice, 'payment_intent')),
                        'gross_amount' => $component['amount'],
                        'failure_code' => data_get($invoice, 'last_finalization_error.code'),
                        'failure_message' => data_get($invoice, 'last_finalization_error.message'),
                    ]),
                );
            }

            $locked->forceFill([
                'stripe_subscription_id' => $subscriptionId,
                'status' => $succeeded ? MemberAddonStatus::Active : MemberAddonStatus::PendingPayment,
                ...($succeeded
                    && $this->pricingType($locked) === AddonPricingType::MonthlyLockin
                    && $locked->lock_in_until === null
                    ? ['lock_in_until' => now()->addMonths(
                        (int) ($locked->lock_in_period_months ?? $locked->addonProduct->lock_in_period_months)
                    )]
                    : []),
            ])->save();
        });
    }

    /**
     * @return list<array{type: TransactionType, amount: int}>
     */
    private function invoiceComponents(MemberAddon $memberAddon, object $invoice, int $amount): array
    {
        $pricingType = $this->pricingType($memberAddon);
        if ($pricingType === AddonPricingType::MonthlySetupFee) {
            $setupFee = Order::amountInCents($memberAddon->setup_fee ?? $memberAddon->addonProduct->setup_fee);
            $setupLineAmount = null;
            foreach (data_get($invoice, 'lines.data', []) as $line) {
                if ((int) ($line->amount ?? 0) === $setupFee) {
                    $setupLineAmount = $setupFee;
                    break;
                }
            }
            $setupAmount = min($amount, $setupLineAmount ?? $setupFee);
            $monthlyAmount = max(0, $amount - $setupAmount);
            $components = [];
            if ($setupAmount > 0) {
                $components[] = ['type' => TransactionType::AddonSetupFee, 'amount' => $setupAmount];
            }
            if ($monthlyAmount > 0) {
                $components[] = ['type' => TransactionType::AddonMonthly, 'amount' => $monthlyAmount];
            }

            return $components;
        }

        $type = match ($pricingType) {
            AddonPricingType::Rfq => TransactionType::AddonRfq,
            AddonPricingType::OneTime => TransactionType::AddonOneTime,
            default => TransactionType::AddonMonthly,
        };

        return [['type' => $type, 'amount' => $amount]];
    }

    private function upsertTransaction(
        Membership|MemberAddon|Order $billable,
        int $memberId,
        TransactionType $type,
        string $stripeId,
        int $amountInCents,
        string $currency,
        TransactionStatus $status,
        ?Carbon $paidAt,
        array $details = [],
    ): Transaction {
        $transaction = $billable->transactions()
            ->where('stripe_id', $stripeId)
            ->where('type', $type->value)
            ->first();

        if (! $transaction) {
            $transaction = new Transaction([
                'member_id' => $memberId,
                'type' => $type,
                'stripe_id' => $stripeId,
            ]);
        }

        $transaction->forceFill([
            'member_id' => $memberId,
            'amount' => Order::formatCents($amountInCents),
            'gross_amount' => Order::formatCents((int) ($details['gross_amount'] ?? $amountInCents)),
            'net_amount' => isset($details['net_amount'])
                ? Order::formatCents((int) $details['net_amount'])
                : null,
            'fee_amount' => isset($details['fee_amount'])
                ? Order::formatCents((int) $details['fee_amount'])
                : 0,
            'currency' => strtoupper($currency),
            'status' => $status,
            'paid_at' => $paidAt,
            'payment_intent_id' => $details['payment_intent_id'] ?? null,
            'charge_id' => $details['charge_id'] ?? null,
            'invoice_id' => $details['invoice_id'] ?? null,
            'subscription_id' => $details['subscription_id'] ?? null,
            'balance_transaction_id' => $details['balance_transaction_id'] ?? null,
            'receipt_url' => $details['receipt_url'] ?? null,
            'failure_code' => $details['failure_code'] ?? null,
            'failure_message' => $details['failure_message'] ?? null,
            'stripe_event_id' => $details['stripe_event_id'] ?? null,
        ]);
        if ($transaction->exists) {
            $transaction->save();
        } else {
            $billable->transactions()->save($transaction);
        }

        return $transaction;
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private function stripeDetails(array $details): array
    {
        $secret = (string) config('services.stripe.secret');
        if ($secret === '' || $secret === 'your-key') {
            return $details;
        }

        try {
            $client = new StripeClient($secret);
            $paymentIntentId = $details['payment_intent_id'] ?? null;
            $chargeId = $details['charge_id'] ?? null;

            if (is_string($paymentIntentId) && $paymentIntentId !== '') {
                $intent = $client->paymentIntents->retrieve($paymentIntentId, [
                    'expand' => ['latest_charge.balance_transaction'],
                ]);
                $latestCharge = is_object($intent->latest_charge) ? $intent->latest_charge : null;
                if ($latestCharge) {
                    $chargeId = (string) ($latestCharge->id ?? $chargeId);
                    $details['receipt_url'] = $details['receipt_url'] ?? ($latestCharge->receipt_url ?? null);
                } elseif (is_string($intent->latest_charge) && $intent->latest_charge !== '') {
                    $chargeId = $intent->latest_charge;
                }
                $details['failure_code'] = $details['failure_code'] ?? data_get($intent, 'last_payment_error.code');
                $details['failure_message'] = $details['failure_message'] ?? data_get($intent, 'last_payment_error.message');
            }

            if (is_string($chargeId) && $chargeId !== '') {
                $charge = $client->charges->retrieve($chargeId, [
                    'expand' => ['balance_transaction'],
                ]);
                $details['charge_id'] = (string) ($charge->id ?? $chargeId);
                $details['receipt_url'] = $details['receipt_url'] ?? ($charge->receipt_url ?? null);
                $balance = is_object($charge->balance_transaction) ? $charge->balance_transaction : null;
                $balanceId = $balance?->id
                    ?? (is_string($charge->balance_transaction) ? $charge->balance_transaction : null);
                if (is_string($balanceId) && $balanceId !== '') {
                    $details['balance_transaction_id'] = $balanceId;
                }
                if ($balance) {
                    $details['gross_amount'] = (int) ($balance->amount ?? $details['gross_amount'] ?? 0);
                    $details['fee_amount'] = (int) ($balance->fee ?? 0);
                    $details['net_amount'] = (int) ($balance->net ?? (($details['gross_amount'] ?? 0) - ($details['fee_amount'] ?? 0)));
                }
            }
        } catch (Throwable) {
            // Stripe detail retrieval must never prevent the core transaction or webhook from being recorded.
        }

        return $details;
    }

    private function invoicePaidAt(object $invoice): ?Carbon
    {
        $timestamp = data_get($invoice, 'status_transitions.paid_at');

        return is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp) : now();
    }

    private function pricingType(MemberAddon $memberAddon): AddonPricingType
    {
        return $memberAddon->pricing_type ?? $memberAddon->addonProduct->pricing_type;
    }

    private function stripeId(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value !== '' ? $value : null;
        }

        $id = is_object($value) ? ($value->id ?? null) : null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(mixed $value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value) && method_exists($value, 'toArray')) {
            return $value->toArray();
        }

        return is_object($value) ? (array) $value : [];
    }
}
