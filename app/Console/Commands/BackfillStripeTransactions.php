<?php

namespace App\Console\Commands;

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\Membership;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\Transaction;
use App\Services\StripePaymentService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillStripeTransactions extends Command
{
    protected $signature = 'stripe:backfill-transactions
                            {--all : Backfill every membership with a Stripe subscription}
                            {--subscription= : Backfill one Stripe subscription ID}';

    protected $description = 'Backfill Stripe subscription invoice transactions';

    public function handle(StripePaymentService $stripe): int
    {
        $subscriptionId = $this->option('subscription');
        if (! $subscriptionId && ! $this->option('all')) {
            $this->error('Provide --all or --subscription=sub_... .');

            return self::FAILURE;
        }

        $memberships = Membership::query()
            ->with('business')
            ->whereNotNull('stripe_subscription_id')
            ->when($subscriptionId, fn ($query) => $query->where('stripe_subscription_id', $subscriptionId))
            ->orderBy('id')
            ->get();

        if ($this->option('all')) {
            $legacyStripePayments = OrderPayment::query()
                ->where('method', 'stripe')
                ->where('status', 'confirmed')
                ->whereNotNull('reference')
                ->with('order')
                ->get();

            foreach ($legacyStripePayments as $payment) {
                if (! $payment->order) {
                    continue;
                }

                $transaction = $payment->order->transactions()
                    ->where('stripe_id', $payment->reference)
                    ->where('type', TransactionType::AddonOneTime->value)
                    ->first();
                if (! $transaction) {
                    $transaction = new Transaction([
                        'member_id' => $payment->order->business_id,
                        'type' => TransactionType::AddonOneTime,
                        'stripe_id' => $payment->reference,
                    ]);
                }
                $transaction->forceFill([
                    'member_id' => $payment->order->business_id,
                    'amount' => $payment->amount,
                    'gross_amount' => $payment->amount,
                    'payment_intent_id' => $payment->reference,
                    'currency' => $payment->currency,
                    'status' => TransactionStatus::Succeeded,
                    'paid_at' => $payment->payment_date?->startOfDay(),
                ]);
                if ($transaction->exists) {
                    $transaction->save();
                } else {
                    $payment->order->transactions()->save($transaction);
                }
            }
        }

        if ($subscriptionId && $memberships->isEmpty()) {
            $this->error('No local membership was found for that Stripe subscription.');

            return self::FAILURE;
        }

        $count = 0;
        foreach ($memberships as $membership) {
            foreach ($stripe->client()->invoices->all([
                'subscription' => $membership->stripe_subscription_id,
                'limit' => 100,
            ])->autoPagingIterator() as $invoice) {
                if (! $invoice->paid && ! ($invoice->attempted ?? false)) {
                    continue;
                }
                $amount = (int) ($invoice->paid ? ($invoice->amount_paid ?? 0) : ($invoice->amount_due ?? 0));
                if ($amount <= 0 || blank($invoice->id)) {
                    continue;
                }

                $status = $invoice->paid ? TransactionStatus::Succeeded : TransactionStatus::Failed;
                DB::transaction(function () use ($membership, $invoice, $amount, $status): void {
                    $transaction = $membership->transactions()
                        ->where('stripe_id', $invoice->id)
                        ->where('type', TransactionType::SubscriptionRenewal->value)
                        ->first();

                    if (! $transaction) {
                        $transaction = new Transaction([
                            'member_id' => $membership->business_id,
                            'type' => TransactionType::SubscriptionRenewal,
                            'stripe_id' => $invoice->id,
                        ]);
                    }

                    $transaction->forceFill([
                        'amount' => Order::formatCents($amount),
                        'gross_amount' => Order::formatCents($amount),
                        'currency' => strtoupper((string) ($invoice->currency ?? 'usd')),
                        'status' => $status,
                        'invoice_id' => (string) $invoice->id,
                        'subscription_id' => (string) $membership->stripe_subscription_id,
                        'paid_at' => $invoice->paid
                            ? (($paidAt = data_get($invoice, 'status_transitions.paid_at'))
                                ? Carbon::createFromTimestamp((int) $paidAt)
                                : now())
                            : null,
                    ]);
                    if ($transaction->exists) {
                        $transaction->save();
                    } else {
                        $membership->transactions()->save($transaction);
                    }
                });
                $count++;
            }
        }

        $this->info("Synchronized {$count} Stripe invoice transaction(s).");

        return self::SUCCESS;
    }
}
