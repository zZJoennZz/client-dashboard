<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->decimal('gross_amount', 12, 2)->nullable()->after('amount');
            $table->decimal('net_amount', 12, 2)->nullable()->after('gross_amount');
            $table->decimal('fee_amount', 12, 2)->default(0)->after('net_amount');
            $table->string('payment_intent_id')->nullable()->after('stripe_id');
            $table->string('charge_id')->nullable()->after('payment_intent_id');
            $table->string('invoice_id')->nullable()->after('charge_id');
            $table->string('subscription_id')->nullable()->after('invoice_id');
            $table->string('balance_transaction_id')->nullable()->after('subscription_id');
            $table->string('receipt_url')->nullable()->after('balance_transaction_id');
            $table->string('failure_code')->nullable()->after('receipt_url');
            $table->text('failure_message')->nullable()->after('failure_code');
            $table->string('stripe_event_id')->nullable()->after('failure_message');

            $table->index('payment_intent_id');
            $table->index('charge_id');
            $table->index('invoice_id');
            $table->index('subscription_id');
            $table->index('balance_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table): void {
            $table->dropIndex(['payment_intent_id']);
            $table->dropIndex(['charge_id']);
            $table->dropIndex(['invoice_id']);
            $table->dropIndex(['subscription_id']);
            $table->dropIndex(['balance_transaction_id']);
            $table->dropColumn([
                'gross_amount',
                'net_amount',
                'fee_amount',
                'payment_intent_id',
                'charge_id',
                'invoice_id',
                'subscription_id',
                'balance_transaction_id',
                'receipt_url',
                'failure_code',
                'failure_message',
                'stripe_event_id',
            ]);
        });
    }
};
