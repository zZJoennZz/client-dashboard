<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('backup_settings') && ! Schema::hasColumn('backup_settings', 'last_scheduled_at')) {
            Schema::table('backup_settings', function (Blueprint $table): void {
                $table->timestamp('last_scheduled_at')->nullable()->after('schedule_anchor_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('backup_settings') && Schema::hasColumn('backup_settings', 'last_scheduled_at')) {
            Schema::table('backup_settings', function (Blueprint $table): void {
                $table->dropColumn('last_scheduled_at');
            });
        }
    }
};
