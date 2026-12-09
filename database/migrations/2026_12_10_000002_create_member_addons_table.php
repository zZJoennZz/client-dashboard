<?php

use App\Enums\AddonPricingType;
use App\Enums\MemberAddonStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_addons', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('clients')->restrictOnDelete();
            $table->foreignId('addon_product_id')->constrained()->restrictOnDelete();
            $table->enum('pricing_type', array_column(AddonPricingType::cases(), 'value'))->nullable();
            $table->unsignedSmallInteger('lock_in_period_months')->nullable();
            $table->decimal('setup_fee', 12, 2)->nullable();
            $table->string('currency', 3)->nullable();
            $table->enum('status', array_column(MemberAddonStatus::cases(), 'value'))->default(MemberAddonStatus::PendingQuote->value);
            $table->text('request_details')->nullable();
            $table->decimal('quoted_price', 12, 2)->nullable();
            $table->timestamp('quote_expires_at')->nullable();
            $table->timestamp('lock_in_until')->nullable();
            $table->boolean('cancel_at_period_end')->default(false);
            $table->string('stripe_subscription_id')->nullable()->index();
            $table->string('stripe_payment_intent_id')->nullable()->index();
            $table->string('stripe_checkout_session_id')->nullable()->index();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['member_id', 'status']);
            $table->index(['addon_product_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_addons');
    }
};
