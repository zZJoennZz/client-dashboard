<?php

namespace App\Services;

use App\Enums\MemberAddonStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\AuditLog;
use App\Models\Business;
use App\Models\MemberAddon;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Service;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Stripe\StripeClient;
use Stripe\Webhook;
use Throwable;

class StripePaymentService
{
    public function __construct(
        private ?StripeClient $client = null,
        private ?StripeTransactionSyncService $transactionSync = null,
    ) {}

    public function isConfigured(): bool
    {
        $secret = (string) config('services.stripe.secret');

        return $secret !== '' && $secret !== 'your-key';
    }

    public function publishableKey(): ?string
    {
        $key = (string) config('services.stripe.key');

        return ($key !== '' && $key !== 'your-key') ? $key : null;
    }

    public function client(): StripeClient
    {
        if ($this->client !== null) {
            return $this->client;
        }

        if (! $this->isConfigured()) {
            throw ValidationException::withMessages([
                'stripe' => 'Stripe is not configured. Please add valid STRIPE_SECRET_KEY and STRIPE_PUBLISHABLE_KEY credentials.',
            ]);
        }

        return $this->client = new StripeClient((string) config('services.stripe.secret'));
    }

    public function ensureCustomer(Business $business, User $user): string
    {
        if (filled($business->stripe_customer_id)) {
            return (string) $business->stripe_customer_id;
        }

        $customer = $this->client()->customers->create([
            'email' => $business->contact_email ?: $user->email,
            'name' => $business->company_name,
            'metadata' => [
                'business_id' => (string) $business->id,
                'user_id' => (string) $user->id,
            ],
        ]);

        $business->forceFill(['stripe_customer_id' => $customer->id])->save();

        return $customer->id;
    }

    /**
     * @return array{id: string, url: string}
     */
    public function createMembershipCheckoutSession(
        Business $business,
        User $user,
        Membership $membership,
        MembershipPlan $plan,
        string $billingInterval,
        string $successUrl,
        string $cancelUrl,
    ): array {
        $interval = MembershipPlan::normalizeInterval($billingInterval);
        $amount = $plan->priceForInterval($interval);

        if ($amount === null) {
            throw ValidationException::withMessages([
                'billing_interval' => 'The selected tier does not support this billing period.',
            ]);
        }

        $amountInCents = Order::amountInCents($amount);
        if ($amountInCents <= 0) {
            throw ValidationException::withMessages([
                'plan_id' => 'Online Stripe checkout requires a plan price greater than zero.',
            ]);
        }

        $customerId = $this->ensureCustomer($business, $user);
        $currency = strtolower((string) ($plan->currency ?: 'USD'));
        $stripePriceId = $plan->stripePriceIdForInterval($interval);

        $lineItem = $stripePriceId
            ? [
                'price' => $stripePriceId,
                'quantity' => 1,
            ]
            : [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $amountInCents,
                    'recurring' => ['interval' => $interval],
                    'product_data' => [
                        'name' => $plan->name.' ('.($interval === 'year' ? 'Yearly' : 'Monthly').')',
                        'description' => $plan->description ?: 'The Argyle Buzz business membership tier.',
                    ],
                ],
                'quantity' => 1,
            ];

        $metadata = [
            'checkout_type' => 'membership',
            'business_id' => (string) $business->id,
            'membership_id' => (string) $membership->id,
            'plan_id' => (string) $plan->id,
            'billing_interval' => $interval,
            'user_id' => (string) $user->id,
        ];

        $session = $this->client()->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $customerId,
            'line_items' => [$lineItem],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $metadata,
            'subscription_data' => [
                'metadata' => $metadata,
                ...(($plan->trial_days ?? 0) > 0 && $membership->status !== 'active'
                    ? ['trial_period_days' => (int) $plan->trial_days]
                    : []),
            ],
        ]);

        $membership->forceFill([
            'stripe_customer_id' => $customerId,
            'stripe_checkout_session_id' => $session->id,
            'metadata' => array_merge($membership->metadata ?? [], [
                'pending_plan_id' => $plan->id,
                'pending_billing_interval' => $interval,
            ]),
        ])->save();

        return [
            'id' => $session->id,
            'url' => (string) $session->url,
        ];
    }

    public function completeMembershipCheckoutSession(string $sessionId, ?User $actor = null): Membership
    {
        $session = $this->client()->checkout->sessions->retrieve($sessionId, [
            'expand' => ['subscription'],
        ]);

        $isPaid = in_array($session->payment_status, ['paid', 'no_payment_required'], true);

        if (! $isPaid) {
            throw ValidationException::withMessages([
                'payment' => 'Your Stripe payment has not been completed yet.',
            ]);
        }

        $metadata = $this->metadataToArray($session->metadata ?? null);
        if (($metadata['checkout_type'] ?? null) !== 'membership') {
            throw ValidationException::withMessages([
                'session' => 'This Stripe checkout session is not for a membership.',
            ]);
        }

        $membershipId = (int) ($metadata['membership_id'] ?? 0);
        $planId = (int) ($metadata['plan_id'] ?? 0);
        $interval = MembershipPlan::normalizeInterval((string) ($metadata['billing_interval'] ?? 'month'));

        return DB::transaction(function () use ($membershipId, $planId, $interval, $session, $sessionId, $actor): Membership {
            $membership = Membership::query()->lockForUpdate()->findOrFail($membershipId);
            $plan = MembershipPlan::query()->findOrFail($planId ?: $membership->plan_id);

            $subscriptionObject = is_object($session->subscription) ? $session->subscription : null;
            $newSubscriptionId = $subscriptionObject?->id ?? (is_string($session->subscription) ? $session->subscription : null);
            $oldSubscriptionId = $membership->stripe_subscription_id;

            if ($oldSubscriptionId && $newSubscriptionId && $oldSubscriptionId !== $newSubscriptionId) {
                $this->cancelStripeSubscriptionImmediately($oldSubscriptionId);
            }

            $periodEndTimestamp = $this->extractPeriodEnd($subscriptionObject);
            $endDate = $periodEndTimestamp
                ? Carbon::createFromTimestamp($periodEndTimestamp)
                : ($interval === 'year' ? now()->addYear() : now()->addMonth());

            $activatedAt = $membership->activated_at ?? now();
            $planLockInMonths = max(0, (int) ($plan->lock_in_months ?? 0));
            $candidateLockInEnd = $planLockInMonths > 0 ? now()->addMonths($planLockInMonths) : null;
            $lockInEndsAt = $membership->lock_in_ends_at && $candidateLockInEnd
                ? ($membership->lock_in_ends_at->greaterThan($candidateLockInEnd) ? $membership->lock_in_ends_at : $candidateLockInEnd)
                : ($candidateLockInEnd ?? $membership->lock_in_ends_at);

            $existingMetadata = $membership->metadata ?? [];
            unset($existingMetadata['pending_plan_id'], $existingMetadata['pending_billing_interval'], $existingMetadata['note']);

            $membership->forceFill([
                'plan_id' => $plan->id,
                'billing_interval' => $interval,
                'status' => 'active',
                'payment_status' => 'paid',
                'start_date' => $membership->start_date ?? $activatedAt->toDateString(),
                'activated_at' => $activatedAt,
                'end_date' => $endDate,
                'lock_in_months' => max((int) $membership->lock_in_months, $planLockInMonths),
                'lock_in_ends_at' => $lockInEndsAt,
                'cancelled_at' => null,
                'cancel_at_period_end' => false,
                'cancellation_reason' => null,
                'stripe_customer_id' => is_string($session->customer) ? $session->customer : $membership->stripe_customer_id,
                'stripe_subscription_id' => $newSubscriptionId ?: $membership->stripe_subscription_id,
                'stripe_checkout_session_id' => $sessionId,
                'metadata' => array_merge($existingMetadata, [
                    'payment_provider' => 'stripe',
                    'payment_mode' => 'stripe_checkout',
                    'last_checkout_session_id' => $sessionId,
                ]),
            ])->save();

            $this->transactionSync()->recordMembershipCheckout($membership, $session, $sessionId);

            AuditLog::record(
                $actor,
                'membership.stripe_checkout_completed',
                $membership,
                [],
                [
                    'plan_id' => $plan->id,
                    'billing_interval' => $interval,
                    'stripe_subscription_id' => $membership->stripe_subscription_id,
                    'lock_in_ends_at' => $membership->lock_in_ends_at?->toDateTimeString(),
                ]
            );

            return $membership->fresh(['plan', 'business']);
        });
    }

    public function cancelMembership(Membership $membership, User $actor, ?string $reason = null): Membership
    {
        if ($membership->status !== 'active') {
            throw ValidationException::withMessages([
                'membership' => 'Only active memberships can be cancelled.',
            ]);
        }

        if ($membership->isLockedIn()) {
            throw ValidationException::withMessages([
                'membership' => sprintf(
                    'This membership is within its lock-in commitment period until %s and cannot be cancelled yet.',
                    $membership->lock_in_ends_at->format('M j, Y')
                ),
            ]);
        }

        if (filled($membership->stripe_subscription_id) && $this->isConfigured()) {
            $this->client()->subscriptions->update((string) $membership->stripe_subscription_id, [
                'cancel_at_period_end' => true,
            ]);
        }

        $old = [
            'status' => $membership->status,
            'cancel_at_period_end' => $membership->cancel_at_period_end,
        ];

        $membership->forceFill([
            'cancel_at_period_end' => true,
            'cancelled_at' => now(),
            'cancellation_reason' => $reason ?: 'Cancelled by member.',
            ...(! filled($membership->stripe_subscription_id) ? ['status' => 'cancelled'] : []),
        ])->save();

        AuditLog::record($actor, 'membership.cancelled_by_member', $membership, $old, [
            'status' => $membership->status,
            'cancel_at_period_end' => $membership->cancel_at_period_end,
            'cancellation_reason' => $membership->cancellation_reason,
        ]);

        return $membership->fresh('plan');
    }

    public function createBillingPortalSession(Business $business, string $returnUrl): string
    {
        if ($business->memberAddons()
            ->where('status', MemberAddonStatus::Active->value)
            ->where('cancel_at_period_end', false)
            ->where('lock_in_until', '>', now())
            ->exists()) {
            throw ValidationException::withMessages([
                'billing' => 'Stripe portal access is temporarily unavailable while an add-on is within its lock-in period. You can manage that add-on after the lock-in expires.',
            ]);
        }

        if (blank($business->stripe_customer_id)) {
            throw ValidationException::withMessages([
                'billing' => 'No Stripe billing profile is attached to this business yet.',
            ]);
        }

        $session = $this->client()->billingPortal->sessions->create([
            'customer' => (string) $business->stripe_customer_id,
            'return_url' => $returnUrl,
        ]);

        return (string) $session->url;
    }

    /**
     * @return array{id: string, url: string, order: Order}
     */
    public function createServiceOrderCheckoutSession(
        Business $business,
        User $user,
        Service $service,
        int $quantity,
        ?string $notes,
        string $successUrl,
        string $cancelUrl,
    ): array {
        $hasActiveMembership = $business->memberships()
            ->where('status', 'active')
            ->exists();

        if (! $hasActiveMembership) {
            throw ValidationException::withMessages([
                'membership' => 'An active business membership is required before purchasing add-ons or products.',
            ]);
        }

        if ($service->status !== 'available' || $service->trashed()) {
            throw ValidationException::withMessages([
                'service_id' => 'This add-on or product is not currently available.',
            ]);
        }

        $unitAmountInCents = Order::amountInCents($service->price);
        if ($unitAmountInCents <= 0) {
            throw ValidationException::withMessages([
                'service_id' => 'Online checkout requires a product price greater than zero.',
            ]);
        }

        $order = DB::transaction(function () use ($business, $user, $service, $quantity, $notes): Order {
            $order = Order::query()->create([
                'order_number' => $this->generateOrderNumber(),
                'business_id' => $business->id,
                'user_id' => $user->id,
                'status' => 'submitted',
                'payment_status' => 'unpaid',
                'subtotal' => '0.00',
                'total' => '0.00',
                'currency' => strtoupper((string) ($service->currency ?: 'USD')),
                'notes' => $notes,
                'submitted_at' => now(),
            ]);

            OrderItem::createFromService($order, $service, $quantity);

            return $order->fresh('items');
        });

        $customerId = $this->ensureCustomer($business, $user);
        $currency = strtolower((string) ($service->currency ?: 'USD'));

        $lineItem = $service->stripe_price_id
            ? [
                'price' => $service->stripe_price_id,
                'quantity' => $quantity,
            ]
            : [
                'price_data' => [
                    'currency' => $currency,
                    'unit_amount' => $unitAmountInCents,
                    'product_data' => [
                        'name' => $service->name,
                        ...($service->description ? ['description' => $service->description] : []),
                    ],
                ],
                'quantity' => $quantity,
            ];

        $metadata = [
            'checkout_type' => 'addon_order',
            'order_id' => (string) $order->id,
            'order_number' => $order->order_number,
            'business_id' => (string) $business->id,
            'service_id' => (string) $service->id,
            'user_id' => (string) $user->id,
        ];

        $session = $this->client()->checkout->sessions->create([
            'mode' => 'payment',
            'customer' => $customerId,
            'line_items' => [$lineItem],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $metadata,
            'payment_intent_data' => [
                'metadata' => $metadata,
            ],
        ]);

        $order->forceFill(['stripe_checkout_session_id' => $session->id])->save();

        return [
            'id' => $session->id,
            'url' => (string) $session->url,
            'order' => $order->fresh('items'),
        ];
    }

    public function completeOrderCheckoutSession(string $sessionId, ?User $actor = null): Order
    {
        $session = $this->client()->checkout->sessions->retrieve($sessionId);

        if ($session->payment_status !== 'paid') {
            throw ValidationException::withMessages([
                'payment' => 'Your Stripe payment has not been completed yet.',
            ]);
        }

        $metadata = $this->metadataToArray($session->metadata ?? null);
        if (($metadata['checkout_type'] ?? null) !== 'addon_order') {
            throw ValidationException::withMessages([
                'session' => 'This Stripe checkout session is not for an add-on order.',
            ]);
        }

        $orderId = (int) ($metadata['order_id'] ?? 0);
        $paymentIntentId = is_string($session->payment_intent)
            ? $session->payment_intent
            : ($session->payment_intent->id ?? null);
        $reference = $paymentIntentId ?: $sessionId;

        return DB::transaction(function () use ($orderId, $sessionId, $paymentIntentId, $reference, $actor, $session): Order {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);

            $alreadyRecorded = $order->payments()
                ->where('status', 'confirmed')
                ->where('reference', $reference)
                ->exists();

            if (! $alreadyRecorded && $order->payment_status !== 'paid') {
                $order->payments()->create([
                    'amount' => $order->total,
                    'currency' => $order->currency,
                    'payment_date' => now()->toDateString(),
                    'method' => 'stripe',
                    'reference' => $reference,
                    'notes' => 'Paid via Stripe Checkout',
                    'recorded_by' => $actor?->id ?? $order->user_id,
                    'status' => 'confirmed',
                ]);
                $order->synchronizePaymentStatus();
            }

            $order->forceFill([
                'stripe_checkout_session_id' => $sessionId,
                'stripe_payment_intent_id' => $paymentIntentId ?: $order->stripe_payment_intent_id,
                'status' => $order->status === 'draft' ? 'submitted' : $order->status,
            ])->save();

            if (! $alreadyRecorded) {
                AuditLog::record(
                    $actor ?? $order->user,
                    'order.stripe_payment_confirmed',
                    $order,
                    [],
                    [
                        'order_number' => $order->order_number,
                        'amount' => $order->total,
                        'reference' => $reference,
                    ]
                );
            }

            $transaction = $order->transactions()
                ->where('stripe_id', $reference)
                ->where('type', TransactionType::AddonOneTime->value)
                ->first();
            if (! $transaction) {
                $transaction = $order->transactions()->make([
                    'member_id' => $order->business_id,
                    'type' => TransactionType::AddonOneTime,
                    'stripe_id' => $reference,
                ]);
            }
            $transaction->forceFill([
                'member_id' => $order->business_id,
                'amount' => $order->total,
                'currency' => $order->currency,
                'status' => TransactionStatus::Succeeded,
                'paid_at' => now(),
            ])->save();

            $this->transactionSync()->recordLegacyOrderCheckout($order, $session, $sessionId);

            return $order->fresh(['items', 'payments']);
        });
    }

    public function handleWebhook(string $payload, ?string $signatureHeader): void
    {
        $webhookSecret = (string) config('services.stripe.webhook_secret');
        if ($webhookSecret === '') {
            throw ValidationException::withMessages([
                'webhook' => 'Stripe webhook secret is not configured.',
            ]);
        }

        $event = Webhook::constructEvent($payload, (string) $signatureHeader, $webhookSecret);
        $object = $event->data->object;

        match ($event->type) {
            'checkout.session.completed' => $this->handleCheckoutCompletedWebhook($object),
            'checkout.session.async_payment_succeeded' => $this->handleAsyncCheckoutSucceededWebhook($object),
            'checkout.session.async_payment_failed' => $this->handleAsyncCheckoutFailedWebhook($object),
            'checkout.session.expired' => $this->handleCheckoutExpiredWebhook($object),
            'payment_intent.succeeded' => $this->handlePaymentIntentSucceededWebhook($object),
            'payment_intent.payment_failed' => $this->handlePaymentIntentFailedWebhook($object),
            'invoice.paid' => $this->handleInvoiceSucceededWebhook($object),
            'invoice.payment_succeeded' => $this->handleInvoiceSucceededWebhook($object),
            'invoice.payment_failed' => $this->handleInvoiceFailedWebhook($object),
            'charge.refunded' => $this->transactionSync()->handleRefund($object),
            'customer.subscription.updated' => $this->handleSubscriptionUpdatedWebhook($object),
            'customer.subscription.deleted' => $this->handleSubscriptionDeletedWebhook($object),
            default => null,
        };
    }


    private function handlePaymentIntentSucceededWebhook(object $intent): void
    {
        $this->transactionSync()->handleOrderPaymentIntent($intent, true);
        $this->transactionSync()->handlePaymentIntent($intent, true);
    }

    private function handlePaymentIntentFailedWebhook(object $intent): void
    {
        $this->transactionSync()->handleOrderPaymentIntent($intent, false);
        $this->transactionSync()->handlePaymentIntent($intent, false);
    }

    private function handleCheckoutCompletedWebhook(object $session): void
    {
        $metadata = $this->metadataToArray($session->metadata ?? null);
        $type = $metadata['checkout_type'] ?? null;

        if ($type === 'membership' && isset($session->id)
            && in_array($session->payment_status ?? null, ['paid', 'no_payment_required'], true)) {
            $this->completeMembershipCheckoutSession((string) $session->id);
        } elseif ($type === 'addon_order' && isset($session->id)
            && ($session->payment_status ?? null) === 'paid') {
            $this->completeOrderCheckoutSession((string) $session->id);
        } elseif ($type === 'addon_product') {
            $this->transactionSync()->handleOrderCheckoutSession($session);
            $this->transactionSync()->handleCheckoutSession($session);
        }
    }


    private function handleAsyncCheckoutSucceededWebhook(object $session): void
    {
        $metadata = $this->metadataToArray($session->metadata ?? null);
        if (($metadata['checkout_type'] ?? null) === 'membership' && isset($session->id)) {
            $this->completeMembershipCheckoutSession((string) $session->id);

            return;
        }

        if (($metadata['checkout_type'] ?? null) === 'addon_order' && isset($session->id)) {
            $this->completeOrderCheckoutSession((string) $session->id);

            return;
        }

        if (($metadata['checkout_type'] ?? null) === 'addon_product') {
            $this->transactionSync()->handleOrderCheckoutSession($session);
        }
        $this->transactionSync()->handleCheckoutSession($session);
    }

    private function handleAsyncCheckoutFailedWebhook(object $session): void
    {
        $metadata = $this->metadataToArray($session->metadata ?? null);
        if (($metadata['checkout_type'] ?? null) === 'membership') {
            $membership = Membership::query()->find((int) ($metadata['membership_id'] ?? 0));
            if ($membership && $membership->status !== 'active') {
                $membership->forceFill(['payment_status' => 'past_due'])->save();
            }

            return;
        }

        if (in_array(($metadata['checkout_type'] ?? null), ['addon_order', 'addon_product'], true)) {
            $this->transactionSync()->handleOrderCheckoutSession($session, true);
        }
        $this->transactionSync()->handleCheckoutSession($session, true);
    }

    private function handleCheckoutExpiredWebhook(object $session): void
    {
        $metadata = $this->metadataToArray($session->metadata ?? null);
        $type = $metadata['checkout_type'] ?? null;

        if ($type === 'membership') {
            $membership = Membership::query()->find((int) ($metadata['membership_id'] ?? 0));
            if ($membership && $membership->stripe_checkout_session_id === ($session->id ?? null)) {
                $metadata = $membership->metadata;
                if (! is_array($metadata)) {
                    $metadata = json_decode((string) $membership->getRawOriginal('metadata'), true) ?: [];
                }

                unset($metadata['pending_plan_id'], $metadata['pending_billing_interval']);

                $membership->forceFill([
                    'stripe_checkout_session_id' => null,
                    'metadata' => $metadata,
                ])->save();
            }

            return;
        }

        if ($type === 'addon_order') {
            $this->transactionSync()->handleOrderCheckoutSession($session, false, true);

            return;
        }

        if ($type === 'addon_product') {
            $this->transactionSync()->handleOrderCheckoutSession($session, false, true);
            $this->transactionSync()->handleCheckoutSession($session, false, true);
        }
    }

    private function handleInvoiceSucceededWebhook(object $invoice): void
    {
        $this->handleInvoicePaidWebhook($invoice);
        $this->transactionSync()->handleInvoice($invoice, true);
    }

    private function handleInvoicePaidWebhook(object $invoice): void
    {
        $subscriptionId = $invoice->subscription ?? null;
        if (! is_string($subscriptionId) || $subscriptionId === '') {
            return;
        }

        $membership = Membership::query()->where('stripe_subscription_id', $subscriptionId)->first();
        if (! $membership) {
            return;
        }

        $periodEnd = data_get($invoice, 'lines.data.0.period.end');
        $membership->forceFill([
            'status' => $membership->status === 'cancelled' ? 'cancelled' : 'active',
            'payment_status' => 'paid',
            ...($periodEnd ? ['end_date' => Carbon::createFromTimestamp((int) $periodEnd)] : []),
        ])->save();
    }

    private function handleInvoiceFailedWebhook(object $invoice): void
    {
        $this->transactionSync()->handleInvoice($invoice, false);

        $subscriptionId = $invoice->subscription ?? null;
        if (! is_string($subscriptionId) || $subscriptionId === '') {
            return;
        }

        $membership = Membership::query()->where('stripe_subscription_id', $subscriptionId)->first();
        if (! $membership) {
            return;
        }

        $membership->forceFill([
            'status' => $membership->status === 'cancelled' ? 'cancelled' : 'delinquent',
            'payment_status' => 'past_due',
        ])->save();
    }

    private function handleSubscriptionUpdatedWebhook(object $subscription): void
    {
        $subscriptionId = $subscription->id ?? null;
        if (! is_string($subscriptionId) || $subscriptionId === '') {
            return;
        }

        $membership = Membership::query()->where('stripe_subscription_id', $subscriptionId)->first();
        if ($membership) {
            $periodEnd = $this->extractPeriodEnd($subscription);
            $stripeStatus = $subscription->status ?? null;
            $status = match ($stripeStatus) {
                'active', 'trialing' => 'active',
                'past_due', 'unpaid', 'incomplete', 'paused' => 'delinquent',
                'canceled', 'incomplete_expired' => 'cancelled',
                default => $membership->status,
            };
            $paymentStatus = match ($stripeStatus) {
                'active', 'trialing' => 'paid',
                'past_due', 'unpaid', 'incomplete', 'paused' => 'past_due',
                default => $membership->payment_status,
            };

            $membership->forceFill([
                'status' => $membership->status === 'cancelled' ? 'cancelled' : $status,
                'payment_status' => $paymentStatus,
                'cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? false),
                ...($periodEnd ? ['end_date' => Carbon::createFromTimestamp($periodEnd)] : []),
            ])->save();
        }

        $memberAddon = MemberAddon::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->first();
        if ($memberAddon) {
            $memberAddon->forceFill([
                'status' => match ($subscription->status ?? null) {
                    'active', 'trialing' => MemberAddonStatus::Active,
                    'past_due', 'unpaid', 'incomplete', 'paused' => MemberAddonStatus::PendingPayment,
                    'incomplete_expired' => MemberAddonStatus::Cancelled,
                    'canceled' => MemberAddonStatus::Cancelled,
                    default => $memberAddon->status,
                },
                'cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? false),
                'cancelled_at' => ($subscription->status ?? null) === 'canceled'
                    ? ($memberAddon->cancelled_at ?? now())
                    : $memberAddon->cancelled_at,
            ])->save();
        }
    }

    private function handleSubscriptionDeletedWebhook(object $subscription): void
    {
        $subscriptionId = $subscription->id ?? null;
        if (! is_string($subscriptionId) || $subscriptionId === '') {
            return;
        }

        $membership = Membership::query()->where('stripe_subscription_id', $subscriptionId)->first();
        if ($membership) {
            $membership->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => $membership->cancelled_at ?? now(),
                'cancel_at_period_end' => false,
            ])->save();
        }

        $memberAddon = MemberAddon::query()
            ->where('stripe_subscription_id', $subscriptionId)
            ->first();
        if ($memberAddon) {
            $memberAddon->forceFill([
                'status' => MemberAddonStatus::Cancelled,
                'cancel_at_period_end' => false,
                'cancelled_at' => $memberAddon->cancelled_at ?? now(),
            ])->save();
        }
    }

    private function transactionSync(): StripeTransactionSyncService
    {
        return $this->transactionSync ??= app(StripeTransactionSyncService::class);
    }

    private function cancelStripeSubscriptionImmediately(string $subscriptionId): void
    {
        try {
            $this->client()->subscriptions->cancel($subscriptionId);
        } catch (Throwable $exception) {
            Log::warning('Unable to cancel previous Stripe subscription during plan switch.', [
                'subscription_id' => $subscriptionId,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function extractPeriodEnd(?object $subscription): ?int
    {
        if ($subscription === null) {
            return null;
        }

        if (isset($subscription->current_period_end) && is_numeric($subscription->current_period_end)) {
            return (int) $subscription->current_period_end;
        }

        $itemEnd = data_get($subscription, 'items.data.0.period.end')
            ?? data_get($subscription, 'items.data.0.current_period_end');

        return is_numeric($itemEnd) ? (int) $itemEnd : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function metadataToArray(mixed $metadata): array
    {
        if (is_array($metadata)) {
            return $metadata;
        }

        if (is_object($metadata) && method_exists($metadata, 'toArray')) {
            return $metadata->toArray();
        }

        return is_object($metadata) ? (array) $metadata : [];
    }

    private function generateOrderNumber(): string
    {
        do {
            $number = 'ORD-'.now()->format('Ymd').'-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        } while (Order::withTrashed()->where('order_number', $number)->exists());

        return $number;
    }
}
