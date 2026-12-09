<?php

use App\Enums\AddonPricingType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('addon_products', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('base_price', 12, 2)->nullable();
            $table->enum('pricing_type', array_column(AddonPricingType::cases(), 'value'));
            $table->unsignedInteger('lock_in_period_months')->nullable();
            $table->decimal('setup_fee', 12, 2)->nullable();
            $table->string('currency', 3)->default('USD');
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_active', 'pricing_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('addon_products');
    }
};
