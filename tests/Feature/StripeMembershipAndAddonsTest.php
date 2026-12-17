<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Order;
use App\Models\Service;
use App\Models\User;
use App\Services\StripePaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery;
use Stripe\StripeClient;
use Tests\TestCase;

class StripeMembershipAndAddonsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_membership_tiers_with_features_lock_in_and_monthly_yearly_pricing(): void
    {
        $admin = User::factory()->superAdmin()->create();

        $created = $this->actingAs($admin)
            ->postJson(route('super-admin.membership-plans.store'), [
                'name' => 'Growth Tier',
                'description' => 'For growing Argyle businesses.',
                'monthly_price' => '79.00',
                'yearly_price' => '790.00',
                'currency' => 'USD',
                'lock_in_months' => 6,
                'is_active' => true,
                'is_default' => true,
                'sort_order' => 1,
                'features' => [
                    'Priority directory placement',
                    'Monthly social media spotlight',
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('plan.name', 'Growth Tier')
            ->assertJsonPath('plan.monthly_price', '79.00')
            ->assertJsonPath('plan.yearly_price', '790.00')
            ->assertJsonPath('plan.lock_in_months', 6)
            ->assertJsonPath('plan.features.0', 'Priority directory placement')
            ->json('plan');

        $this->putJson(route('super-admin.membership-plans.update', $created['id']), [
            'name' => 'Growth Tier Plus',
            'description' => 'Updated tier description.',
            'monthly_price' => '89.00',
            'yearly_price' => '890.00',
            'currency' => 'USD',
            'lock_in_months' => 12,
            'is_active' => true,
            'is_default' => true,
            'features' => ['Priority directory placement', 'Quarterly video promo'],
        ])
            ->assertOk()
            ->assertJsonPath('plan.name', 'Growth Tier Plus')
            ->assertJsonPath('plan.lock_in_months', 12);

        $this->get(route('pricing'))
            ->assertOk()
            ->assertSee('Growth Tier Plus')
            ->assertSee('89.00')
            ->assertSee('12-month lock-in commitment')
            ->assertSee('Quarterly video promo');

        $this->post(route('logout'))->assertRedirect('/');

        $this->get(route('register'))
            ->assertOk()
            ->assertSee('Growth Tier Plus')
            ->assertSee('12mo lock-in');

        $this->actingAs($admin)
            ->deleteJson(route('super-admin.membership-plans.destroy', $created['id']))
            ->assertNoContent();

        $this->assertDatabaseMissing('membership_plans', ['id' => $created['id']]);
    }

    public function test_registration_with_stripe_configured_redirects_to_checkout_and_activates_on_success(): void
    {
        config([
            'services.stripe.secret' => 'sk_test_fake_12345',
            'services.stripe.key' => 'pk_test_fake_12345',
        ]);

        $plan = MembershipPlan::factory()->create([
            'name' => 'Premier Tier',
            'monthly_price' => '120.00',
            'yearly_price' => '1200.00',
            'lock_in_months' => 6,
            'is_active' => true,
            'is_default' => true,
        ]);

        $stripeClient = $this->mockStripeClient(
            customerId: 'cus_test_reg_1',
            checkoutUrl: 'https://checkout.stripe.test/session/cs_test_reg_1',
            sessionId: 'cs_test_reg_1',
            subscriptionId: 'sub_test_reg_1',
            metadata: fn () => [
                'checkout_type' => 'membership',
                'membership_id' => (string) Membership::query()->latest('id')->value('id'),
                'plan_id' => (string) $plan->id,
                'billing_interval' => 'year',
            ],
        );

        $this->app->instance(StripePaymentService::class, new StripePaymentService($stripeClient));

        $response = $this->post(route('register.store'), [
            'company_name' => 'Argyle Coffee House',
            'first_name' => 'Sam',
            'last_name' => 'Roaster',
            'email' => 'sam@argylecoffee.test',
            'category' => 'Food & drink',
            'plan_id' => $plan->id,
            'billing_interval' => 'year',
            'password' => 'StrongPassword123',
            'password_confirmation' => 'StrongPassword123',
            'terms' => '1',
        ]);

        $response->assertRedirect('https://checkout.stripe.test/session/cs_test_reg_1');

        $membership = Membership::query()->latest('id')->firstOrFail();
        $this->assertSame('pending_activation', $membership->status);
        $this->assertSame('unpaid', $membership->payment_status);
        $this->assertSame('year', $membership->billing_interval);
        $this->assertSame('cs_test_reg_1', $membership->stripe_checkout_session_id);

        $this->get(route('dashboard.billing.membership.success', ['session_id' => 'cs_test_reg_1']))
            ->assertRedirect('/dashboard/membership?checkout=success');

        $membership->refresh();
        $this->assertSame('active', $membership->status);
        $this->assertSame('paid', $membership->payment_status);
        $this->assertSame('sub_test_reg_1', $membership->stripe_subscription_id);
        $this->assertSame(6, $membership->lock_in_months);
        $this->assertNotNull($membership->lock_in_ends_at);
        $this->assertTrue($membership->isLockedIn());
    }



    public function test_membership_subscription_status_mapping_and_invoice_recovery_are_consistent(): void
    {
        $secret = 'whsec_membership_status_test';
        config(['services.stripe.webhook_secret' => $secret]);
        $plan = MembershipPlan::factory()->create();
        $business = Business::factory()->create();
        $membership = Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'payment_status' => 'paid',
            'stripe_subscription_id' => 'sub_membership_status_test',
        ]);

        $postEvent = function (string $type, array $object) use ($secret) {
            $payload = json_encode([
                'id' => 'evt_'.bin2hex(random_bytes(5)),
                'type' => $type,
                'data' => ['object' => $object],
            ], JSON_THROW_ON_ERROR);
            $timestamp = time();
            $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

            return $this->call('POST', route('stripe.webhook'), [], [], [], [
                'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
                'CONTENT_TYPE' => 'application/json',
            ], $payload);
        };

        $postEvent('customer.subscription.updated', [
            'id' => 'sub_membership_status_test',
            'status' => 'past_due',
            'cancel_at_period_end' => false,
        ])->assertOk();
        $this->assertSame('delinquent', $membership->fresh()->status);
        $this->assertSame('past_due', $membership->fresh()->payment_status);

        $postEvent('invoice.payment_succeeded', [
            'id' => 'in_membership_recovered',
            'subscription' => 'sub_membership_status_test',
            'amount_paid' => 12000,
            'currency' => 'usd',
            'status_transitions' => ['paid_at' => time()],
        ])->assertOk();
        $this->assertSame('active', $membership->fresh()->status);
        $this->assertSame('paid', $membership->fresh()->payment_status);

        $postEvent('customer.subscription.updated', [
            'id' => 'sub_membership_status_test',
            'status' => 'canceled',
            'cancel_at_period_end' => false,
        ])->assertOk();
        $this->assertSame('cancelled', $membership->fresh()->status);

        $postEvent('invoice.payment_failed', [
            'id' => 'in_membership_late_failure',
            'subscription' => 'sub_membership_status_test',
            'amount_due' => 12000,
            'currency' => 'usd',
        ])->assertOk();
        $this->assertSame('cancelled', $membership->fresh()->status);
    }

    public function test_completed_checkout_session_without_paid_payment_does_not_activate_membership(): void
    {
        $plan = MembershipPlan::factory()->create();
        $business = Business::factory()->create();
        $membership = Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'pending_activation',
            'payment_status' => 'unpaid',
            'stripe_checkout_session_id' => 'cs_unpaid_membership',
        ]);

        $sessions = Mockery::mock();
        $sessions->shouldReceive('retrieve')->once()->with('cs_unpaid_membership', ['expand' => ['subscription']])
            ->andReturn((object) [
                'id' => 'cs_unpaid_membership',
                'status' => 'complete',
                'payment_status' => 'unpaid',
                'metadata' => [
                    'checkout_type' => 'membership',
                    'membership_id' => (string) $membership->id,
                    'plan_id' => (string) $plan->id,
                    'billing_interval' => 'month',
                ],
            ]);
        $client = Mockery::mock(StripeClient::class);
        $client->checkout = (object) ['sessions' => $sessions];
        $service = new StripePaymentService($client);

        try {
            $service->completeMembershipCheckoutSession('cs_unpaid_membership');
            $this->fail('An unpaid completed Checkout session must not activate a membership.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payment', $exception->errors());
        }

        $this->assertSame('pending_activation', $membership->fresh()->status);
        $this->assertSame('unpaid', $membership->fresh()->payment_status);
    }

    public function test_expired_membership_checkout_clears_only_its_pending_session(): void
    {
        $secret = 'whsec_membership_expired_test';
        config(['services.stripe.webhook_secret' => $secret]);
        $plan = MembershipPlan::factory()->create();
        $business = Business::factory()->create();
        $membership = Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'pending_activation',
            'payment_status' => 'unpaid',
            'stripe_checkout_session_id' => 'cs_membership_expired',
            'metadata' => [
                'pending_plan_id' => $plan->id,
                'pending_billing_interval' => 'month',
                'keep_this' => 'keep_this',
            ],
        ]);

        $payload = json_encode([
            'id' => 'evt_membership_expired',
            'type' => 'checkout.session.expired',
            'data' => ['object' => [
                'id' => 'cs_membership_expired',
                'metadata' => [
                    'checkout_type' => 'membership',
                    'membership_id' => (string) $membership->id,
                ],
            ]],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        $this->call('POST', route('stripe.webhook'), [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertOk();

        $membership->refresh();
        $this->assertNull($membership->stripe_checkout_session_id);
        $this->assertSame('pending_activation', $membership->status);
        $this->assertSame('keep_this', $membership->metadata['keep_this']);
        $this->assertArrayNotHasKey('pending_plan_id', $membership->metadata);
    }

    public function test_lock_in_period_blocks_self_cancellation_and_downgrades_until_expired(): void
    {
        config([
            'services.stripe.secret' => 'sk_test_fake_12345',
            'services.stripe.key' => 'pk_test_fake_12345',
        ]);

        $user = User::factory()->create();
        $business = Business::factory()->create(['stripe_customer_id' => 'cus_lock_1']);
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'access_level' => 'owner',
            'status' => 'active',
            'is_primary' => true,
        ]);

        $lowerPlan = MembershipPlan::factory()->create([
            'name' => 'Basic',
            'monthly_price' => '49.00',
            'yearly_price' => '490.00',
        ]);

        $higherPlan = MembershipPlan::factory()->create([
            'name' => 'Pro',
            'monthly_price' => '99.00',
            'yearly_price' => '990.00',
            'lock_in_months' => 6,
        ]);

        $membership = Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $higherPlan->id,
            'billing_interval' => 'month',
            'status' => 'active',
            'payment_status' => 'paid',
            'lock_in_months' => 6,
            'lock_in_ends_at' => now()->addMonths(4),
            'stripe_customer_id' => 'cus_lock_1',
            'stripe_subscription_id' => 'sub_lock_1',
        ]);

        $this->actingAs($user)
            ->postJson(route('dashboard.billing.membership.cancel'), ['reason' => 'Testing early cancel'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('membership');

        $this->postJson(route('dashboard.billing.membership.checkout'), [
            'plan_id' => $lowerPlan->id,
            'billing_interval' => 'month',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('plan_id');

        $membership->update(['lock_in_ends_at' => now()->subDay()]);

        $stripeClient = $this->mockStripeClient(
            customerId: 'cus_lock_1',
            checkoutUrl: 'https://checkout.stripe.test/unused',
            sessionId: 'cs_unused',
            subscriptionId: 'sub_lock_1',
            metadata: fn () => [],
        );
        $this->app->instance(StripePaymentService::class, new StripePaymentService($stripeClient));

        $this->postJson(route('dashboard.billing.membership.cancel'), ['reason' => 'Lock-in completed'])
            ->assertOk()
            ->assertJsonPath('membership.cancel_at_period_end', true);

        $this->assertTrue($membership->fresh()->cancel_at_period_end);
    }

    public function test_only_active_members_can_purchase_addons_and_checkout_records_paid_order(): void
    {
        config([
            'services.stripe.secret' => 'sk_test_fake_12345',
            'services.stripe.key' => 'pk_test_fake_12345',
        ]);

        $user = User::factory()->create();
        $business = Business::factory()->create(['stripe_customer_id' => 'cus_addon_1']);
        $business->users()->attach($user->id, [
            'role' => 'owner',
            'access_level' => 'owner',
            'status' => 'active',
            'is_primary' => true,
        ]);

        $plan = MembershipPlan::factory()->create();
        $membership = Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'pending_activation',
            'payment_status' => 'unpaid',
        ]);

        $service = Service::factory()->create([
            'name' => 'Sponsored Reel Package',
            'price' => '150.00',
            'currency' => 'USD',
            'status' => 'available',
        ]);

        $this->actingAs($user)
            ->postJson(route('dashboard.addons.checkout'), [
                'service_id' => $service->id,
                'quantity' => 2,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('membership');

        $membership->activate();

        $stripeClient = $this->mockStripeClient(
            customerId: 'cus_addon_1',
            checkoutUrl: 'https://checkout.stripe.test/session/cs_addon_1',
            sessionId: 'cs_addon_1',
            subscriptionId: null,
            metadata: fn () => [
                'checkout_type' => 'addon_order',
                'order_id' => (string) Order::query()->latest('id')->value('id'),
            ],
        );
        $this->app->instance(StripePaymentService::class, new StripePaymentService($stripeClient));

        $checkout = $this->postJson(route('dashboard.addons.checkout'), [
            'service_id' => $service->id,
            'quantity' => 2,
            'notes' => 'Run in January',
        ])
            ->assertOk()
            ->assertJsonPath('url', 'https://checkout.stripe.test/session/cs_addon_1')
            ->json();

        $order = Order::query()->findOrFail($checkout['order_id']);
        $this->assertSame('300.00', $order->total);
        $this->assertSame('unpaid', $order->payment_status);

        $this->get(route('dashboard.addons.success', ['session_id' => 'cs_addon_1']))
            ->assertRedirect('/dashboard/addons?checkout=success&order='.urlencode($order->order_number));

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('submitted', $order->status);
        $this->assertDatabaseHas('order_payments', [
            'order_id' => $order->id,
            'method' => 'stripe',
            'amount' => '300.00',
            'status' => 'confirmed',
        ]);
    }

    public function test_stripe_webhook_rejects_invalid_signature_and_updates_membership_on_valid_event(): void
    {
        $secret = 'whsec_test_secret_123';
        config(['services.stripe.webhook_secret' => $secret]);

        $plan = MembershipPlan::factory()->create();
        $business = Business::factory()->create();
        $membership = Membership::factory()->create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'payment_status' => 'paid',
            'stripe_subscription_id' => 'sub_webhook_1',
        ]);

        $payload = json_encode([
            'id' => 'evt_test_1',
            'type' => 'invoice.payment_failed',
            'data' => [
                'object' => [
                    'id' => 'in_test_1',
                    'subscription' => 'sub_webhook_1',
                ],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->postJson(route('stripe.webhook'), json_decode($payload, true), [
            'Stripe-Signature' => 't=123,v1=invalidsig',
        ])->assertStatus(400);

        $timestamp = time();
        $signedPayload = $timestamp.'.'.$payload;
        $signature = hash_hmac('sha256', $signedPayload, $secret);

        $this->call(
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
        )->assertOk()->assertJsonPath('received', true);

        $membership->refresh();
        $this->assertSame('delinquent', $membership->status);
        $this->assertSame('past_due', $membership->payment_status);
    }

    private function mockStripeClient(
        string $customerId,
        string $checkoutUrl,
        string $sessionId,
        ?string $subscriptionId,
        callable $metadata,
    ): StripeClient {
        $customers = Mockery::mock();
        $customers->shouldReceive('create')->andReturn((object) ['id' => $customerId]);

        $sessions = Mockery::mock();
        $sessions->shouldReceive('create')->andReturn((object) [
            'id' => $sessionId,
            'url' => $checkoutUrl,
        ]);
        $sessions->shouldReceive('retrieve')->andReturnUsing(function () use ($sessionId, $customerId, $subscriptionId, $metadata) {
            return (object) [
                'id' => $sessionId,
                'customer' => $customerId,
                'payment_status' => 'paid',
                'status' => 'complete',
                'payment_intent' => 'pi_test_123',
                'metadata' => $metadata(),
                'subscription' => $subscriptionId ? (object) [
                    'id' => $subscriptionId,
                    'current_period_end' => now()->addMonth()->timestamp,
                ] : null,
            ];
        });

        $subscriptions = Mockery::mock();
        $subscriptions->shouldReceive('update')->andReturn((object) [
            'id' => $subscriptionId,
            'cancel_at_period_end' => true,
        ]);
        $subscriptions->shouldReceive('cancel')->andReturn((object) ['id' => $subscriptionId]);

        $billingPortalSessions = Mockery::mock();
        $billingPortalSessions->shouldReceive('create')->andReturn((object) [
            'url' => 'https://billing.stripe.test/portal/bps_1',
        ]);

        $client = Mockery::mock(StripeClient::class);
        $client->customers = $customers;
        $client->checkout = (object) ['sessions' => $sessions];
        $client->subscriptions = $subscriptions;
        $client->billingPortal = (object) ['sessions' => $billingPortalSessions];

        return $client;
    }
}
