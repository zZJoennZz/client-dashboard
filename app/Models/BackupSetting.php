<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupSetting extends Model
{
    protected $fillable = [
        'enabled',
        'automated_enabled',
        'database_enabled',
        'storage_enabled',
        'frequency',
        'interval',
        'weekday',
        'execution_time',
        'last_scheduled_at',
        'retention_days',
        'retention_count',
        'destination',
        'encryption_enabled',
        'notifications',
        'notification_email',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'automated_enabled' => 'boolean',
            'database_enabled' => 'boolean',
            'storage_enabled' => 'boolean',
            'interval' => 'integer',
            'weekday' => 'integer',
            'schedule_anchor_at' => 'datetime',
            'last_scheduled_at' => 'datetime',
            'retention_days' => 'integer',
            'retention_count' => 'integer',
            'encryption_enabled' => 'boolean',
            'notifications' => 'array',
        ];
    }

    public static function current(): self
    {
        return static::query()->firstOrCreate(['id' => 1], [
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
            'notifications' => [
                'success' => false,
                'failure' => false,
                'destination_failure' => false,
                'cleanup_failure' => false,
            ],
        ]);
    }
}
