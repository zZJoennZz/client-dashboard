<?php

use App\Enums\TransactionStatus;
use App\Enums\TransactionType;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('member_id')->constrained('clients')->restrictOnDelete();
            $table->morphs('transactionable');
            $table->enum('type', array_column(TransactionType::cases(), 'value'));
            $table->string('stripe_id')->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('currency', 3);
            $table->enum('status', array_column(TransactionStatus::cases(), 'value'))->default(TransactionStatus::Pending->value);
            $table->decimal('refunded_amount', 12, 2)->default(0);
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index('stripe_id');
            $table->unique(
                ['stripe_id', 'transactionable_type', 'transactionable_id', 'type'],
                'transactions_stripe_billable_type_unique'
            );
            $table->index(['member_id', 'created_at']);
            $table->index(['status', 'type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
