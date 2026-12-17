<?php

namespace App\Services;

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\AddonProduct;
use App\Models\Business;
use App\Models\MemberAddon;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

class PurchaseAddonService
{
    public function __construct(private StripePaymentService $stripe) {}

    /**
     * @return array{url: string, session_id: string, member_addon: MemberAddon}
     */
    public function purchase(
        Business $business,
        User $user,
        AddonProduct $product,
        string $successUrl,
        string $cancelUrl,
    ): array {
        Gate::forUser($user)->authorize('purchase', [$product, $business]);

        if ($product->pricing_type === AddonPricingType::Rfq) {
            throw ValidationException::withMessages([
                'addon_product' => 'Quote-based add-ons must be requested through the quote flow.',
            ]);
        }

        return $this->startCheckout(
            $business,
            $user,
            $product,
            $product->base_price,
            $product->pricing_type,
            $successUrl,
            $cancelUrl,
        );
    }

    /**
     * @return array{url: string, session_id: string, member_addon: MemberAddon}
     */
    public function purchaseAcceptedQuote(
        MemberAddon $memberAddon,
        User $user,
        string $successUrl,
        string $cancelUrl,
    ): array {
        $memberAddon->loadMissing(['member', 'addonProduct']);
        Gate::forUser($user)->authorize('manage', $memberAddon);

        if ($memberAddon->status !== MemberAddonStatus::Accepted || $memberAddon->quoted_price === null) {
            throw ValidationException::withMessages([
                'member_addon' => 'Only accepted quotes with a quoted price can be purchased.',
            ]);
        }

        return $this->startCheckout(
            $memberAddon->member,
            $user,
            $memberAddon->addonProduct,
            $memberAddon->quoted_price,
            AddonPricingType::Rfq,
            $successUrl,
            $cancelUrl,
            $memberAddon,
        );
    }

    /**
     * @return array{url: string, session_id: string, member_addon: MemberAddon}
     */
    private function startCheckout(
        Business $business,
        User $user,
        AddonProduct $product,
        string|int|float|null $amount,
        AddonPricingType $pricingType,
        string $successUrl,
        string $cancelUrl,
        ?MemberAddon $existingAddon = null,
    ): array {
        $amountInCents = Order::amountInCents($amount);
        if ($amountInCents <= 0) {
            throw ValidationException::withMessages([
                'base_price' => 'The add-on price must be greater than zero.',
            ]);
        }

        $memberAddon = $existingAddon ?? DB::transaction(fn (): MemberAddon => MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $product->id,
            'pricing_type' => $pricingType,
            'lock_in_period_months' => $product->lock_in_period_months,
            'setup_fee' => $product->setup_fee,
            'currency' => strtoupper($product->currency ?: 'USD'),
            'status' => MemberAddonStatus::PendingPayment,
        ]));

        $transactionType = $this->transactionType($pricingType);
        $order = null;
        $isOneTimePurchase = in_array($pricingType, [AddonPricingType::OneTime, AddonPricingType::Rfq], true);
        if ($isOneTimePurchase) {
            $order = DB::transaction(function () use ($business, $user, $product, $amountInCents, $memberAddon): Order {
                $order = Order::query()->create([
                    'order_number' => $this->generateOrderNumber(),
                    'business_id' => $business->id,
                    'user_id' => $user->id,
                    'status' => 'submitted',
                    'payment_status' => 'unpaid',
                    'subtotal' => '0.00',
                    'total' => '0.00',
                    'currency' => strtoupper($product->currency ?: 'USD'),
                    'notes' => 'Add-on purchase: '.$product->name.' (Member add-on #'.$memberAddon->id.')',
                    'submitted_at' => now(),
                ]);
                $order->items()->create([
                    'service_id' => null,
                    'service_name' => $product->name,
                    'service_description' => $product->description,
                    'unit_price' => Order::formatCents($amountInCents),
                    'quantity' => 1,
                ]);

                return $order->fresh('items');
            });
        }

        try {
            $customerId = $this->stripe->ensureCustomer($business, $user);
            $metadata = [
                'checkout_type' => 'addon_product',
                'member_addon_id' => (string) $memberAddon->id,
                'business_id' => (string) $business->id,
                'addon_product_id' => (string) $product->id,
                'pricing_type' => $pricingType->value,
                ...($order ? ['order_id' => (string) $order->id, 'order_number' => $order->order_number] : []),
            ];
            $lineItems = $this->lineItems($product, $amountInCents, $memberAddon, $pricingType);
            $mode = in_array($pricingType, [AddonPricingType::MonthlyLockin, AddonPricingType::MonthlySetupFee], true)
                ? 'subscription'
                : 'payment';
            $sessionOptions = [
                'mode' => $mode,
                'customer' => $customerId,
                'line_items' => $lineItems,
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'metadata' => $metadata,
            ];

            if ($mode === 'subscription') {
                $sessionOptions['subscription_data'] = ['metadata' => $metadata];
            } else {
                $sessionOptions['payment_intent_data'] = ['metadata' => $metadata];
            }

            $session = $this->stripe->client()->checkout->sessions->create($sessionOptions);
            DB::transaction(function () use ($memberAddon, $session, $transactionType, $amountInCents, $product, $pricingType, $order): void {
                $memberAddon->forceFill([
                    'stripe_checkout_session_id' => $session->id,
                    'pricing_type' => $pricingType,
                    'lock_in_period_months' => $product->lock_in_period_months,
                    'setup_fee' => $product->setup_fee,
                    'currency' => strtoupper($product->currency ?: 'USD'),
                    'status' => $pricingType === AddonPricingType::Rfq
                        ? MemberAddonStatus::Accepted
                        : MemberAddonStatus::PendingPayment,
                ])->save();

                if ($order) {
                    $order->forceFill(['stripe_checkout_session_id' => $session->id])->save();
                    $order->transactions()->create([
                        'member_id' => $order->business_id,
                        'type' => TransactionType::AddonOneTime,
                        'stripe_id' => $session->id,
                        'amount' => Order::formatCents($amountInCents),
                        'currency' => strtoupper($product->currency ?: 'USD'),
                        'status' => TransactionStatus::Pending,
                    ]);
                }

                if ($transactionType !== null && ! in_array($pricingType, [AddonPricingType::MonthlyLockin, AddonPricingType::MonthlySetupFee], true)) {
                    $memberAddon->transactions()->create([
                        'member_id' => $memberAddon->member_id,
                        'type' => $transactionType,
                        'stripe_id' => $session->id,
                        'amount' => Order::formatCents($amountInCents),
                        'currency' => strtoupper($product->currency ?: 'USD'),
                        'status' => TransactionStatus::Pending,
                    ]);
                }
            });

            return [
                'url' => (string) $session->url,
                'session_id' => (string) $session->id,
                'member_addon' => $memberAddon->fresh(['addonProduct']),
            ];
        } catch (Throwable $exception) {
            DB::transaction(function () use ($memberAddon, $pricingType, $amountInCents, $product, $order): void {
                $memberAddon->forceFill([
                    'status' => MemberAddonStatus::Cancelled,
                    'cancelled_at' => now(),
                ])->save();

                if ($order) {
                    $order->forceFill(['status' => 'cancelled'])->save();
                }

                foreach ($this->failedComponents($pricingType, $amountInCents, $product, $memberAddon) as $component) {
                    $memberAddon->transactions()->create([
                        'member_id' => $memberAddon->member_id,
                        'type' => $component['type'],
                        'amount' => Order::formatCents($component['amount']),
                        'currency' => $memberAddon->currency ?: strtoupper($product->currency ?: 'USD'),
                        'status' => TransactionStatus::Failed,
                    ]);
                }
            });

            throw $exception;
        }
    }


    private function generateOrderNumber(): string
    {
        do {
            $number = 'ORD-'.now()->format('Ymd').'-'.strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        } while (Order::withTrashed()->where('order_number', $number)->exists());

        return $number;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function lineItems(
        AddonProduct $product,
        int $amountInCents,
        MemberAddon $memberAddon,
        AddonPricingType $pricingType,
    ): array {
        $monthly = $pricingType === AddonPricingType::MonthlyLockin
            || $pricingType === AddonPricingType::MonthlySetupFee;

        if (! $monthly) {
            return [[
                'price_data' => [
                    'currency' => strtolower($product->currency ?: 'USD'),
                    'unit_amount' => $amountInCents,
                    'product_data' => [
                        'name' => $product->name,
                        'description' => $product->description ?: 'Add-on purchase',
                        'metadata' => [
                            'member_addon_id' => (string) $memberAddon->id,
                            'component' => 'one_time',
                        ],
                    ],
                ],
                'quantity' => 1,
            ]];
        }

        $items = [[
            'price_data' => [
                'currency' => strtolower($product->currency ?: 'USD'),
                'unit_amount' => $amountInCents,
                'recurring' => ['interval' => 'month'],
                'product_data' => [
                    'name' => $product->name,
                    'description' => $product->description ?: 'Monthly add-on',
                    'metadata' => [
                        'member_addon_id' => (string) $memberAddon->id,
                        'component' => 'monthly',
                    ],
                ],
            ],
            'quantity' => 1,
        ]];

        if ($pricingType === AddonPricingType::MonthlySetupFee && Order::amountInCents($product->setup_fee) > 0) {
            $items[] = [
                'price_data' => [
                    'currency' => strtolower($product->currency ?: 'USD'),
                    'unit_amount' => Order::amountInCents($product->setup_fee),
                    'product_data' => [
                        'name' => $product->name.' setup fee',
                        'metadata' => [
                            'member_addon_id' => (string) $memberAddon->id,
                            'component' => 'setup_fee',
                        ],
                    ],
                ],
                'quantity' => 1,
            ];
        }

        return $items;
    }

    private function transactionType(AddonPricingType $pricingType): ?TransactionType
    {
        return match ($pricingType) {
            AddonPricingType::OneTime => TransactionType::AddonOneTime,
            AddonPricingType::Rfq => TransactionType::AddonRfq,
            AddonPricingType::MonthlyLockin => TransactionType::AddonMonthly,
            AddonPricingType::MonthlySetupFee => TransactionType::AddonSetupFee,
        };
    }

    /**
     * @return list<array{type: TransactionType, amount: int}>
     */
    private function failedComponents(
        AddonPricingType $pricingType,
        int $baseAmountInCents,
        AddonProduct $product,
        MemberAddon $memberAddon,
    ): array {
        if ($pricingType === AddonPricingType::MonthlySetupFee) {
            $setupFee = Order::amountInCents($memberAddon->setup_fee ?? $product->setup_fee);

            return array_values(array_filter([
                $setupFee > 0 ? ['type' => TransactionType::AddonSetupFee, 'amount' => $setupFee] : null,
                ['type' => TransactionType::AddonMonthly, 'amount' => $baseAmountInCents],
            ]));
        }

        $type = $this->transactionType($pricingType);

        return $type ? [['type' => $type, 'amount' => $baseAmountInCents]] : [];
    }
}
