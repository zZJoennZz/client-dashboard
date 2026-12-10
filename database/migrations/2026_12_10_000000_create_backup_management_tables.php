<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('backup_settings')) {
            Schema::create('backup_settings', function (Blueprint $table): void {
                $table->id();
                $table->boolean('enabled')->default(true);
                $table->boolean('automated_enabled')->default(false);
                $table->boolean('database_enabled')->default(true);
                $table->boolean('storage_enabled')->default(true);
                $table->string('frequency', 16)->default('daily');
                $table->unsignedSmallInteger('interval')->default(1);
                $table->unsignedTinyInteger('weekday')->nullable();
                $table->time('execution_time')->default('02:00:00');
                $table->timestamp('schedule_anchor_at')->nullable();
                $table->unsignedSmallInteger('retention_days')->default(30);
                $table->unsignedSmallInteger('retention_count')->default(30);
                $table->string('destination', 16)->default('local');
                $table->boolean('encryption_enabled')->default(false);
                $table->json('notifications')->nullable();
                $table->string('notification_email')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('backup_runs')) {
            Schema::create('backup_runs', function (Blueprint $table): void {
                $table->id();
                $table->uuid('identifier')->unique();
                $table->string('type', 16);
                $table->string('status', 16)->index();
                $table->string('disk', 32)->nullable();
                $table->string('file_path')->nullable();
                $table->unsignedBigInteger('size_bytes')->nullable();
                $table->string('checksum', 64)->nullable();
                $table->boolean('encrypted')->default(false);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->json('details')->nullable();
                $table->text('error_message')->nullable();
                $table->timestamp('started_at');
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['type', 'status', 'completed_at']);
            });
        }

        if (! DB::table('backup_settings')->where('id', 1)->exists()) {
            DB::table('backup_settings')->insert([
                'id' => 1,
                'enabled' => true,
                'automated_enabled' => false,
                'database_enabled' => true,
                'storage_enabled' => true,
                'frequency' => 'daily',
                'interval' => 1,
                'execution_time' => '02:00:00',
                'retention_days' => 30,
                'retention_count' => 30,
                'destination' => 'local',
                'encryption_enabled' => false,
                'notifications' => json_encode([
                    'success' => false,
                    'failure' => false,
                    'destination_failure' => false,
                    'cleanup_failure' => false,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('backup_runs');
        Schema::dropIfExists('backup_settings');
    }
};
