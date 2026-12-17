<?php

namespace Tests\Feature;

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use App\Models\AddonProduct;
use App\Models\Business;
use App\Models\MemberAddon;
use App\Models\Order;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\StripePaymentService;
use App\Services\StripeTransactionSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Stripe\StripeClient;
use Tests\TestCase;

class AddonProductsAndTransactionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_super_admin_can_create_addon_products(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)
            ->postJson(route('super-admin.addon-products.store'), [
                'name' => 'Monthly Spotlight',
                'description' => 'A recurring featured promotion.',
                'pricing_type' => 'monthly_lockin',
                'base_price' => '45.00',
                'lock_in_period_months' => 3,
                'currency' => 'USD',
                'is_active' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('product.pricing_type', 'monthly_lockin');

        $this->assertDatabaseHas('addon_products', [
            'name' => 'Monthly Spotlight',
            'created_by' => $admin->id,
            'lock_in_period_months' => 3,
        ]);

        $member = User::factory()->create();
        $this->actingAs($member)
            ->postJson(route('super-admin.addon-products.store'), [
                'name' => 'Unauthorized product',
                'pricing_type' => 'one_time',
                'base_price' => '10.00',
                'currency' => 'USD',
            ])
            ->assertForbidden();
    }

    public function test_product_purchase_requires_an_active_membership_and_records_pending_payment(): void
    {
        config([
            'services.stripe.secret' => 'sk_test_fake_12345',
            'services.stripe.key' => 'pk_test_fake_12345',
        ]);

        [$user, $business, $product] = $this->createMemberAndProduct();
        $this->actingAs($user)
            ->postJson(route('dashboard.member-addons.purchase', $product), ['business_id' => $business->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('membership');

        $plan = MembershipPlan::factory()->create();
        Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'payment_status' => 'paid',
        ]);

        $sessions = Mockery::mock();
        $sessions->shouldReceive('create')->once()->andReturn((object) [
            'id' => 'cs_addon_pending',
            'url' => 'https://checkout.stripe.test/session/cs_addon_pending',
        ]);
        $client = Mockery::mock(StripeClient::class);
        $client->checkout = (object) ['sessions' => $sessions];
        $this->app->instance(StripePaymentService::class, new StripePaymentService($client));

        $response = $this->postJson(route('dashboard.member-addons.purchase', $product), ['business_id' => $business->id])
            ->assertOk()
            ->assertJsonPath('url', 'https://checkout.stripe.test/session/cs_addon_pending');

        $memberAddonId = $response->json('member_addon_id');
        $this->assertDatabaseHas('member_addons', [
            'id' => $memberAddonId,
            'status' => MemberAddonStatus::PendingPayment->value,
            'stripe_checkout_session_id' => 'cs_addon_pending',
        ]);
        $this->assertDatabaseHas('transactions', [
            'transactionable_id' => $memberAddonId,
            'type' => TransactionType::AddonOneTime->value,
            'stripe_id' => 'cs_addon_pending',
            'status' => TransactionStatus::Pending->value,
        ]);
        $order = Order::query()->where('business_id', $business->id)->latest('id')->firstOrFail();
        $this->assertSame('30.00', $order->total);
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertSame($product->name, $order->items()->firstOrFail()->service_name);
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => Order::class,
            'transactionable_id' => $order->id,
            'stripe_id' => 'cs_addon_pending',
            'type' => TransactionType::AddonOneTime->value,
            'status' => TransactionStatus::Pending->value,
        ]);
    }

    public function test_quote_request_can_be_quoted_and_accepted_by_an_active_member(): void
    {
        config([
            'services.stripe.secret' => 'sk_test_fake_12345',
            'services.stripe.key' => 'pk_test_fake_12345',
        ]);

        [$user, $business, $product] = $this->createMemberAndProduct(AddonPricingType::Rfq);
        $plan = MembershipPlan::factory()->create();
        Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'payment_status' => 'paid',
        ]);

        $request = $this->actingAs($user)
            ->postJson(route('dashboard.member-addons.quote', $product), [
                'business_id' => $business->id,
                'details' => 'Interested in a fall campaign.',
            ])
            ->assertCreated()
            ->assertJsonPath('status', MemberAddonStatus::PendingQuote->value);
        $memberAddonId = $request->json('id');

        $admin = User::query()->where('account_type', User::ACCOUNT_TYPE_SUPER_ADMIN)->firstOrFail();
        $this->actingAs($admin)
            ->putJson(route('super-admin.member-addons.quote', $memberAddonId), ['quoted_price' => '275.00'])
            ->assertOk()
            ->assertJsonPath('status', MemberAddonStatus::Quoted->value);

        $sessions = Mockery::mock();
        $sessions->shouldReceive('create')->twice()->andReturn(
            (object) [
                'id' => 'cs_rfq_accept',
                'url' => 'https://checkout.stripe.test/session/cs_rfq_accept',
            ],
            (object) [
                'id' => 'cs_rfq_retry',
                'url' => 'https://checkout.stripe.test/session/cs_rfq_retry',
            ],
        );
        $client = Mockery::mock(StripeClient::class);
        $client->checkout = (object) ['sessions' => $sessions];
        $this->app->instance(StripePaymentService::class, new StripePaymentService($client));

        $this->actingAs($user)
            ->postJson(route('dashboard.member-addons.accept', $memberAddonId))
            ->assertOk()
            ->assertJsonPath('url', 'https://checkout.stripe.test/session/cs_rfq_accept');

        $quoteOrder = Order::query()->where('business_id', $business->id)->latest('id')->firstOrFail();
        $this->assertSame('275.00', $quoteOrder->total);
        $this->assertSame($product->name, $quoteOrder->items()->firstOrFail()->service_name);

        $this->assertDatabaseHas('member_addons', [
            'id' => $memberAddonId,
            'status' => MemberAddonStatus::Accepted->value,
            'quoted_price' => '275.00',
        ]);

        app(StripeTransactionSyncService::class)->handlePaymentIntent((object) [
            'id' => 'pi_rfq_failed',
            'amount' => 27500,
            'currency' => 'usd',
            'metadata' => ['member_addon_id' => (string) $memberAddonId],
        ], false);
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $memberAddonId,
            'type' => TransactionType::AddonRfq->value,
            'stripe_id' => 'pi_rfq_failed',
            'status' => TransactionStatus::Failed->value,
        ]);
        $this->assertDatabaseHas('member_addons', [
            'id' => $memberAddonId,
            'status' => MemberAddonStatus::Accepted->value,
        ]);

        $this->actingAs($user)
            ->postJson(route('dashboard.member-addons.accept', $memberAddonId))
            ->assertOk()
            ->assertJsonPath('url', 'https://checkout.stripe.test/session/cs_rfq_retry');
    }


    public function test_addon_order_payment_sync_handles_success_failure_and_expiration_idempotently(): void
    {
        $business = Business::factory()->create();
        $user = User::factory()->create();
        $sync = app(StripeTransactionSyncService::class);

        $paidOrder = Order::factory()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'subtotal' => '30.00',
            'total' => '30.00',
            'stripe_checkout_session_id' => 'cs_order_paid',
        ]);
        $paidOrder->transactions()->create([
            'member_id' => $business->id,
            'type' => TransactionType::AddonOneTime,
            'stripe_id' => 'cs_order_paid',
            'amount' => '30.00',
            'currency' => 'USD',
            'status' => TransactionStatus::Pending,
        ]);
        $paidSession = (object) [
            'id' => 'cs_order_paid',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_order_paid',
            'amount_total' => 3000,
            'currency' => 'usd',
            'metadata' => ['order_id' => (string) $paidOrder->id],
        ];
        $sync->handleOrderPaymentIntent((object) [
            'id' => 'pi_order_paid',
            'amount' => 3000,
            'amount_received' => 3000,
            'currency' => 'usd',
            'metadata' => ['order_id' => (string) $paidOrder->id],
        ], true);
        $sync->handleOrderCheckoutSession($paidSession);
        $sync->handleOrderCheckoutSession($paidSession);

        $this->assertSame('paid', $paidOrder->fresh()->payment_status);
        $this->assertSame(1, $paidOrder->payments()->where('reference', 'pi_order_paid')->count());
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => Order::class,
            'transactionable_id' => $paidOrder->id,
            'stripe_id' => 'pi_order_paid',
            'status' => TransactionStatus::Succeeded->value,
        ]);
        $this->assertSame(1, $paidOrder->transactions()->where('status', TransactionStatus::Succeeded->value)->count());

        foreach ([
            ['id' => 'cs_order_failed', 'failed' => true, 'expired' => false],
            ['id' => 'cs_order_expired', 'failed' => false, 'expired' => true],
        ] as $scenario) {
            $order = Order::factory()->create([
                'business_id' => $business->id,
                'user_id' => $user->id,
                'subtotal' => '30.00',
                'total' => '30.00',
                'stripe_checkout_session_id' => $scenario['id'],
            ]);
            $order->transactions()->create([
                'member_id' => $business->id,
                'type' => TransactionType::AddonOneTime,
                'stripe_id' => $scenario['id'],
                'amount' => '30.00',
                'currency' => 'USD',
                'status' => TransactionStatus::Pending,
            ]);

            $sync->handleOrderCheckoutSession((object) [
                'id' => $scenario['id'],
                'payment_status' => 'unpaid',
                'amount_total' => 3000,
                'currency' => 'usd',
                'metadata' => ['order_id' => (string) $order->id],
            ], $scenario['failed'], $scenario['expired']);

            $this->assertDatabaseHas('transactions', [
                'transactionable_type' => Order::class,
                'transactionable_id' => $order->id,
                'stripe_id' => $scenario['id'],
                'status' => TransactionStatus::Failed->value,
            ]);
            $this->assertSame('unpaid', $order->fresh()->payment_status);
        }
    }

    public function test_monthly_addon_cancellation_is_blocked_until_lock_in_expires(): void
    {
        config([
            'services.stripe.secret' => 'sk_test_fake_12345',
            'services.stripe.key' => 'pk_test_fake_12345',
        ]);
        [$user, $business, $product] = $this->createMemberAndProduct(AddonPricingType::MonthlyLockin);
        $memberAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $product->id,
            'status' => MemberAddonStatus::Active,
            'lock_in_until' => now()->addMonth(),
            'stripe_subscription_id' => 'sub_addon_lockin',
        ]);

        $this->actingAs($user)
            ->postJson(route('dashboard.member-addons.cancel', $memberAddon))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('member_addon');

        $memberAddon->update(['lock_in_until' => now()->subSecond()]);
        $subscriptions = Mockery::mock();
        $subscriptions->shouldReceive('update')
            ->once()
            ->with('sub_addon_lockin', ['cancel_at_period_end' => true])
            ->andReturn((object) ['id' => 'sub_addon_lockin', 'cancel_at_period_end' => true]);
        $client = Mockery::mock(StripeClient::class);
        $client->subscriptions = $subscriptions;
        $this->app->instance(StripePaymentService::class, new StripePaymentService($client));

        $this->postJson(route('dashboard.member-addons.cancel', $memberAddon))
            ->assertOk()
            ->assertJsonPath('cancel_at_period_end', true);
    }



    public function test_async_addon_checkout_success_and_failure_update_member_addon_and_ledger(): void
    {
        $secret = 'whsec_addon_async_test';
        config(['services.stripe.webhook_secret' => $secret]);
        [$user, $business, $product] = $this->createMemberAndProduct();

        $failedAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $product->id,
            'status' => MemberAddonStatus::PendingPayment,
            'stripe_checkout_session_id' => 'cs_addon_async_failed',
        ]);
        $failedAddon->transactions()->create([
            'member_id' => $business->id,
            'type' => TransactionType::AddonOneTime,
            'stripe_id' => 'cs_addon_async_failed',
            'amount' => '30.00',
            'currency' => 'USD',
            'status' => TransactionStatus::Pending,
        ]);

        $this->postSignedWebhook('checkout.session.async_payment_failed', [
            'id' => 'cs_addon_async_failed',
            'payment_status' => 'unpaid',
            'payment_intent' => 'pi_addon_async_failed',
            'metadata' => [
                'checkout_type' => 'addon_product',
                'member_addon_id' => (string) $failedAddon->id,
            ],
        ], $secret)->assertOk();

        $this->assertSame(MemberAddonStatus::PendingPayment, $failedAddon->fresh()->status);
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $failedAddon->id,
            'stripe_id' => 'pi_addon_async_failed',
            'status' => TransactionStatus::Failed->value,
        ]);

        $paidAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $product->id,
            'status' => MemberAddonStatus::PendingPayment,
            'stripe_checkout_session_id' => 'cs_addon_async_paid',
        ]);
        $paidAddon->transactions()->create([
            'member_id' => $business->id,
            'type' => TransactionType::AddonOneTime,
            'stripe_id' => 'cs_addon_async_paid',
            'amount' => '30.00',
            'currency' => 'USD',
            'status' => TransactionStatus::Pending,
        ]);

        $this->postSignedWebhook('checkout.session.async_payment_succeeded', [
            'id' => 'cs_addon_async_paid',
            'payment_status' => 'paid',
            'amount_total' => 3000,
            'currency' => 'usd',
            'payment_intent' => 'pi_addon_async_paid',
            'metadata' => [
                'checkout_type' => 'addon_product',
                'member_addon_id' => (string) $paidAddon->id,
            ],
        ], $secret)->assertOk();

        $this->assertSame(MemberAddonStatus::Active, $paidAddon->fresh()->status);
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $paidAddon->id,
            'stripe_id' => 'pi_addon_async_paid',
            'status' => TransactionStatus::Succeeded->value,
        ]);

        $expiredAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $product->id,
            'status' => MemberAddonStatus::PendingPayment,
            'stripe_checkout_session_id' => 'cs_addon_expired',
        ]);
        $expiredAddon->transactions()->create([
            'member_id' => $business->id,
            'type' => TransactionType::AddonOneTime,
            'stripe_id' => 'cs_addon_expired',
            'amount' => '30.00',
            'currency' => 'USD',
            'status' => TransactionStatus::Pending,
        ]);

        $this->postSignedWebhook('checkout.session.expired', [
            'id' => 'cs_addon_expired',
            'payment_status' => 'unpaid',
            'metadata' => [
                'checkout_type' => 'addon_product',
                'member_addon_id' => (string) $expiredAddon->id,
            ],
        ], $secret)->assertOk();

        $this->assertSame(MemberAddonStatus::Expired, $expiredAddon->fresh()->status);
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $expiredAddon->id,
            'stripe_id' => 'cs_addon_expired',
            'status' => TransactionStatus::Failed->value,
        ]);
    }

    public function test_addon_subscription_status_mapping_does_not_reactivate_unpaid_subscriptions(): void
    {
        $secret = 'whsec_addon_status_test';
        config(['services.stripe.webhook_secret' => $secret]);
        [$user, $business, $product] = $this->createMemberAndProduct(AddonPricingType::MonthlyLockin);
        $memberAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $product->id,
            'status' => MemberAddonStatus::Active,
            'stripe_subscription_id' => 'sub_addon_status_test',
        ]);

        $this->postSignedWebhook('customer.subscription.updated', [
            'id' => 'sub_addon_status_test',
            'status' => 'past_due',
            'cancel_at_period_end' => false,
        ], $secret)->assertOk();
        $this->assertSame(MemberAddonStatus::PendingPayment, $memberAddon->fresh()->status);

        $this->postSignedWebhook('customer.subscription.updated', [
            'id' => 'sub_addon_status_test',
            'status' => 'unpaid',
            'cancel_at_period_end' => false,
        ], $secret)->assertOk();
        $this->assertSame(MemberAddonStatus::PendingPayment, $memberAddon->fresh()->status);

        $this->postSignedWebhook('customer.subscription.updated', [
            'id' => 'sub_addon_status_test',
            'status' => 'active',
            'cancel_at_period_end' => false,
        ], $secret)->assertOk();
        $this->assertSame(MemberAddonStatus::Active, $memberAddon->fresh()->status);

        $this->postSignedWebhook('customer.subscription.deleted', [
            'id' => 'sub_addon_status_test',
        ], $secret)->assertOk();
        $this->assertSame(MemberAddonStatus::Cancelled, $memberAddon->fresh()->status);
    }

    public function test_backfill_records_only_attempted_stripe_invoices(): void
    {
        $business = Business::factory()->create();
        $plan = MembershipPlan::factory()->create();
        Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'stripe_subscription_id' => 'sub_backfill_test',
        ]);

        $page = Mockery::mock();
        $page->shouldReceive('autoPagingIterator')->once()->andReturn(new \ArrayIterator([
            (object) [
                'id' => 'in_backfill_paid',
                'paid' => true,
                'amount_paid' => 9500,
                'currency' => 'usd',
                'status_transitions' => ['paid_at' => time()],
            ],
            (object) [
                'id' => 'in_backfill_unattempted',
                'paid' => false,
                'attempted' => false,
                'amount_due' => 9500,
                'currency' => 'usd',
            ],
            (object) [
                'id' => 'in_backfill_failed',
                'paid' => false,
                'attempted' => true,
                'amount_due' => 9500,
                'currency' => 'usd',
            ],
        ]));
        $invoices = Mockery::mock();
        $invoices->shouldReceive('all')
            ->once()
            ->with(['subscription' => 'sub_backfill_test', 'limit' => 100])
            ->andReturn($page);
        $client = Mockery::mock(StripeClient::class);
        $client->invoices = $invoices;
        $this->app->instance(StripePaymentService::class, new StripePaymentService($client));

        $this->artisan('stripe:backfill-transactions', ['--subscription' => 'sub_backfill_test'])
            ->assertExitCode(0);

        $this->assertDatabaseHas('transactions', [
            'stripe_id' => 'in_backfill_paid',
            'type' => TransactionType::SubscriptionRenewal->value,
            'amount' => '95.00',
            'status' => TransactionStatus::Succeeded->value,
        ]);
        $this->assertDatabaseHas('transactions', [
            'stripe_id' => 'in_backfill_failed',
            'type' => TransactionType::SubscriptionRenewal->value,
            'amount' => '95.00',
            'status' => TransactionStatus::Failed->value,
        ]);
        $this->assertDatabaseMissing('transactions', ['stripe_id' => 'in_backfill_unattempted']);
    }

    public function test_signed_invoice_events_record_once_and_refund_updates_the_ledger(): void
    {
        $secret = 'whsec_addon_test_secret';
        config(['services.stripe.webhook_secret' => $secret]);

        $business = Business::factory()->create();
        $plan = MembershipPlan::factory()->create();
        $membership = Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'payment_status' => 'paid',
            'stripe_subscription_id' => 'sub_ledger_test',
        ]);

        $invoice = [
            'id' => 'in_ledger_test',
            'subscription' => 'sub_ledger_test',
            'amount_paid' => 12500,
            'currency' => 'usd',
            'status_transitions' => ['paid_at' => time()],
        ];
        $response = $this->postSignedWebhook('invoice.payment_succeeded', $invoice, $secret);
        $this->assertSame(200, $response->status(), 'Webhook response: '.$response->getContent());
        $this->postSignedWebhook('invoice.paid', $invoice, $secret)->assertOk();

        $this->assertSame(1, Transaction::query()
            ->where('transactionable_type', Membership::class)
            ->where('transactionable_id', $membership->id)
            ->where('stripe_id', 'in_ledger_test')
            ->count());
        $this->assertDatabaseHas('transactions', [
            'member_id' => $business->id,
            'transactionable_type' => Membership::class,
            'transactionable_id' => $membership->id,
            'type' => TransactionType::SubscriptionRenewal->value,
            'amount' => '125.00',
            'status' => TransactionStatus::Succeeded->value,
        ]);

        $creator = User::factory()->create();
        $lockinProduct = AddonProduct::query()->create([
            'name' => 'Monthly support',
            'created_by' => $creator->id,
            'pricing_type' => AddonPricingType::MonthlyLockin,
            'base_price' => '45.00',
            'lock_in_period_months' => 3,
            'currency' => 'USD',
            'is_active' => true,
        ]);
        $lockinAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $lockinProduct->id,
            'status' => MemberAddonStatus::PendingPayment,
            'stripe_subscription_id' => 'sub_monthly_addon',
        ]);
        $monthlyInvoice = [
            'id' => 'in_monthly_addon',
            'subscription' => 'sub_monthly_addon',
            'amount_paid' => 4500,
            'currency' => 'usd',
            'status_transitions' => ['paid_at' => time()],
        ];
        $this->postSignedWebhook('invoice.payment_succeeded', $monthlyInvoice, $secret)->assertOk();
        $this->postSignedWebhook('invoice.paid', $monthlyInvoice, $secret)->assertOk();
        $this->assertSame(1, Transaction::query()
            ->where('transactionable_type', MemberAddon::class)
            ->where('transactionable_id', $lockinAddon->id)
            ->where('stripe_id', 'in_monthly_addon')
            ->count());
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $lockinAddon->id,
            'type' => TransactionType::AddonMonthly->value,
            'amount' => '45.00',
            'status' => TransactionStatus::Succeeded->value,
        ]);
        $this->assertTrue($lockinAddon->fresh()->lock_in_until->isFuture());

        $setupProduct = AddonProduct::query()->create([
            'name' => 'Monthly launch',
            'created_by' => $creator->id,
            'pricing_type' => AddonPricingType::MonthlySetupFee,
            'base_price' => '35.00',
            'setup_fee' => '10.00',
            'currency' => 'USD',
            'is_active' => true,
        ]);
        $setupAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $setupProduct->id,
            'pricing_type' => AddonPricingType::MonthlySetupFee,
            'setup_fee' => '10.00',
            'status' => MemberAddonStatus::Active,
            'stripe_subscription_id' => 'sub_setup_addon',
        ]);
        $setupProduct->update(['setup_fee' => '20.00']);
        $setupInvoice = [
            'id' => 'in_setup_addon',
            'subscription' => 'sub_setup_addon',
            'amount_paid' => 4500,
            'currency' => 'usd',
            'lines' => ['data' => [
                ['amount' => 3500],
                ['amount' => 1000],
            ]],
            'status_transitions' => ['paid_at' => time()],
        ];
        $this->postSignedWebhook('invoice.payment_succeeded', $setupInvoice, $secret)->assertOk();
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $setupAddon->id,
            'type' => TransactionType::AddonSetupFee->value,
            'amount' => '10.00',
        ]);
        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $setupAddon->id,
            'type' => TransactionType::AddonMonthly->value,
            'amount' => '35.00',
        ]);
        $this->postSignedWebhook('charge.refunded', [
            'id' => 'ch_setup_refund',
            'invoice' => 'in_setup_addon',
            'amount_refunded' => 1500,
            'refunded' => false,
        ], $secret)->assertOk();
        $this->assertDatabaseHas('transactions', [
            'transactionable_id' => $setupAddon->id,
            'type' => TransactionType::AddonSetupFee->value,
            'refunded_amount' => '10.00',
            'status' => TransactionStatus::Refunded->value,
        ]);
        $this->assertDatabaseHas('transactions', [
            'transactionable_id' => $setupAddon->id,
            'type' => TransactionType::AddonMonthly->value,
            'refunded_amount' => '5.00',
            'status' => TransactionStatus::Succeeded->value,
        ]);

        $addon = AddonProduct::query()->create([
            'name' => 'PaymentIntent add-on',
            'pricing_type' => AddonPricingType::OneTime,
            'base_price' => '30.00',
            'currency' => 'USD',
            'is_active' => true,
            'created_by' => User::factory()->superAdmin()->create()->id,
        ]);
        $memberAddon = MemberAddon::query()->create([
            'member_id' => $business->id,
            'addon_product_id' => $addon->id,
            'status' => MemberAddonStatus::PendingPayment,
            'stripe_checkout_session_id' => 'cs_ledger_test',
        ]);
        $memberAddon->transactions()->create([
            'member_id' => $business->id,
            'type' => TransactionType::AddonOneTime,
            'stripe_id' => 'cs_ledger_test',
            'amount' => '30.00',
            'currency' => 'USD',
            'status' => TransactionStatus::Pending,
        ]);

        $this->postSignedWebhook('checkout.session.completed', [
            'id' => 'cs_ledger_test',
            'payment_status' => 'paid',
            'payment_intent' => 'pi_ledger_test',
            'metadata' => [
                'checkout_type' => 'addon_product',
                'member_addon_id' => (string) $memberAddon->id,
            ],
        ], $secret)->assertOk();

        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $memberAddon->id,
            'stripe_id' => 'pi_ledger_test',
            'status' => TransactionStatus::Succeeded->value,
        ]);

        $this->postSignedWebhook('charge.refunded', [
            'id' => 'ch_ledger_test',
            'payment_intent' => 'pi_ledger_test',
            'amount_refunded' => 3000,
            'refunded' => true,
        ], $secret)->assertOk();

        $this->assertDatabaseHas('transactions', [
            'transactionable_type' => MemberAddon::class,
            'transactionable_id' => $memberAddon->id,
            'stripe_id' => 'pi_ledger_test',
            'status' => TransactionStatus::Refunded->value,
            'refunded_amount' => '30.00',
        ]);
    }

    /**
     * @return array{User, Business, AddonProduct}
     */
    private function createMemberAndProduct(AddonPricingType $pricingType = AddonPricingType::OneTime): array
    {
        $user = User::factory()->create();
        $business = Business::factory()->create(['stripe_customer_id' => 'cus_addon_test']);
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'access_level' => 'owner',
            'status' => 'active',
            'is_primary' => true,
        ]);
        $admin = User::factory()->superAdmin()->create();
        $product = AddonProduct::query()->create([
            'name' => $pricingType === AddonPricingType::Rfq ? 'Quote request product' : 'Single payment product',
            'pricing_type' => $pricingType,
            'base_price' => $pricingType === AddonPricingType::Rfq ? null : '30.00',
            'lock_in_period_months' => $pricingType === AddonPricingType::MonthlyLockin ? 3 : null,
            'currency' => 'USD',
            'is_active' => true,
            'created_by' => $admin->id,
        ]);

        return [$user, $business, $product];
    }

    private function postSignedWebhook(string $type, array $object, string $secret)
    {
        $payload = json_encode([
            'id' => 'evt_'.$type.'_'.bin2hex(random_bytes(4)),
            'type' => $type,
            'data' => ['object' => $object],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        return $this->call(
            'POST',
            route('stripe.webhook'),
            [],
            [],
            [],
            [
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
                'CONTENT_TYPE' => 'application/json',
            ],
            $payload
        );
    }
}
