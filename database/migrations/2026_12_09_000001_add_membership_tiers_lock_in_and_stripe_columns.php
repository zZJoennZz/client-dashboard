<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table): void {
            $table->json('features')->nullable()->after('description');
            $table->decimal('monthly_price', 10, 2)->nullable()->after('price');
            $table->decimal('yearly_price', 10, 2)->nullable()->after('monthly_price');
            $table->unsignedInteger('lock_in_months')->default(0)->after('trial_days');
            $table->string('stripe_product_id')->nullable()->after('sort_order');
            $table->string('stripe_monthly_price_id')->nullable()->after('stripe_product_id');
            $table->string('stripe_yearly_price_id')->nullable()->after('stripe_monthly_price_id');
        });

        DB::table('membership_plans')->orderBy('id')->get()->each(function (object $plan): void {
            $interval = strtolower((string) $plan->billing_interval);
            $isYearly = in_array($interval, ['year', 'yearly', 'annual'], true);

            DB::table('membership_plans')
                ->where('id', $plan->id)
                ->update([
                    'monthly_price' => $isYearly ? null : $plan->price,
                    'yearly_price' => $isYearly ? $plan->price : null,
                ]);
        });

        Schema::table('memberships', function (Blueprint $table): void {
            $table->string('billing_interval', 20)->default('month')->after('plan_id');
            $table->unsignedInteger('lock_in_months')->default(0)->after('end_date');
            $table->timestamp('lock_in_ends_at')->nullable()->after('lock_in_months');
            $table->boolean('cancel_at_period_end')->default(false)->after('cancelled_at');
            $table->string('stripe_customer_id')->nullable()->after('metadata');
            $table->string('stripe_subscription_id')->nullable()->after('stripe_customer_id');
            $table->string('stripe_checkout_session_id')->nullable()->after('stripe_subscription_id');

            $table->index('stripe_customer_id');
            $table->index('stripe_subscription_id');
            $table->index('stripe_checkout_session_id');
        });

        Schema::table('clients', function (Blueprint $table): void {
            $table->string('stripe_customer_id')->nullable()->after('settings');
            $table->index('stripe_customer_id');
        });

        Schema::table('services', function (Blueprint $table): void {
            $table->string('stripe_product_id')->nullable()->after('sort_order');
            $table->string('stripe_price_id')->nullable()->after('stripe_product_id');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('stripe_checkout_session_id')->nullable()->after('submitted_at');
            $table->string('stripe_payment_intent_id')->nullable()->after('stripe_checkout_session_id');

            $table->index('stripe_checkout_session_id');
            $table->index('stripe_payment_intent_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['stripe_checkout_session_id']);
            $table->dropIndex(['stripe_payment_intent_id']);
            $table->dropColumn(['stripe_checkout_session_id', 'stripe_payment_intent_id']);
        });

        Schema::table('services', function (Blueprint $table): void {
            $table->dropColumn(['stripe_product_id', 'stripe_price_id']);
        });

        Schema::table('clients', function (Blueprint $table): void {
            $table->dropIndex(['stripe_customer_id']);
            $table->dropColumn('stripe_customer_id');
        });

        Schema::table('memberships', function (Blueprint $table): void {
            $table->dropIndex(['stripe_customer_id']);
            $table->dropIndex(['stripe_subscription_id']);
            $table->dropIndex(['stripe_checkout_session_id']);
            $table->dropColumn([
                'billing_interval',
                'lock_in_months',
                'lock_in_ends_at',
                'cancel_at_period_end',
                'stripe_customer_id',
                'stripe_subscription_id',
                'stripe_checkout_session_id',
            ]);
        });

        Schema::table('membership_plans', function (Blueprint $table): void {
            $table->dropColumn([
                'features',
                'monthly_price',
                'yearly_price',
                'lock_in_months',
                'stripe_product_id',
                'stripe_monthly_price_id',
                'stripe_yearly_price_id',
            ]);
        });
    }
};
