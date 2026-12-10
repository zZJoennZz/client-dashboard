<?php

namespace Tests\Feature;

use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Models\User;
use App\Services\Backups\BackupArchiveBuilder;
use App\Services\Backups\BackupService;
use Carbon\Carbon as CarbonClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class BackupManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_backup_management_requires_the_system_backup_module_permission(): void
    {
        $member = User::factory()->create();
        $administrator = User::factory()->administrator()->create();
        $unconfiguredAdministrator = User::factory()->administrator()->create();
        $administrator->dashboardModulePermissions()->create([
            'module' => 'system_backups',
            'can_read' => false,
            'can_write' => false,
        ]);
        $authorizedAdministrator = User::factory()->administrator()->create();
        $authorizedAdministrator->dashboardModulePermissions()->create([
            'module' => 'system_backups',
            'can_read' => true,
            'can_write' => true,
        ]);
        $systemAdministrator = User::factory()->superAdmin()->create();

        $this->actingAs($member)->getJson(route('super-admin.backups.index'))->assertForbidden();
        $this->actingAs($unconfiguredAdministrator)->getJson(route('super-admin.backups.index'))->assertForbidden();
        $this->actingAs($administrator)->getJson(route('super-admin.backups.index'))->assertForbidden();
        $this->actingAs($authorizedAdministrator)->getJson(route('super-admin.backups.index'))->assertOk();
        $this->actingAs($systemAdministrator)->getJson(route('super-admin.backups.index'))
            ->assertOk()
            ->assertJsonMissingPath('capabilities.database.password')
            ->assertJsonPath('settings.automated_enabled', false);
    }

    public function test_settings_reject_invalid_frequency_and_save_a_dynamic_schedule(): void
    {
        $administrator = User::factory()->superAdmin()->create();
        $this->actingAs($administrator)
            ->putJson(route('super-admin.backups.settings.update'), $this->settingsPayload([
                'frequency' => 'hours',
                'interval' => 1,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('interval');

        CarbonClock::setTestNow(CarbonImmutable::parse('1970-01-08 03:00:00', 'UTC'));
        try {
            $this->putJson(route('super-admin.backups.settings.update'), $this->settingsPayload([
                'automated_enabled' => true,
                'frequency' => 'weeks',
                'interval' => 3,
                'weekday' => 4,
                'execution_time' => '04:20',
            ]))->assertOk()->assertJsonPath('settings.frequency', 'weeks');
        } finally {
            CarbonClock::setTestNow();
        }

        $settings = BackupSetting::current();
        $this->assertTrue($settings->automated_enabled);
        $this->assertSame(3, $settings->interval);
        $this->assertSame(4, $settings->weekday);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $administrator->id,
            'action' => 'backup.settings.updated',
        ]);

        $service = app(BackupService::class);
        $this->assertTrue($service->isDue($settings, CarbonImmutable::parse('1970-01-08 04:20:00', 'UTC')));
        $this->assertFalse($service->isDue($settings, CarbonImmutable::parse('1970-01-15 04:20:00', 'UTC')));
        $this->assertSame(
            '1970-01-29 04:20:00',
            $service->nextScheduledAt($settings, CarbonImmutable::parse('1970-01-08 04:21:00', 'UTC'))?->format('Y-m-d H:i:s'),
        );

        CarbonClock::setTestNow(CarbonImmutable::parse('1970-01-08 15:38:00', 'UTC'));
        try {
            $this->putJson(route('super-admin.backups.settings.update'), $this->settingsPayload([
                'automated_enabled' => true,
                'frequency' => 'hours',
                'interval' => 5,
                'execution_time' => '04:20',
            ]))->assertOk();
        } finally {
            CarbonClock::setTestNow();
        }

        $settings = BackupSetting::current();
        $this->assertSame(
            '1970-01-08 19:20:00',
            $service->nextScheduledAt($settings, CarbonImmutable::parse('1970-01-08 15:39:00', 'UTC'))?->format('Y-m-d H:i:s'),
        );
        $this->assertTrue($service->isDue($settings, CarbonImmutable::parse('1970-01-08 19:20:37', 'UTC')));
        $this->assertFalse($service->isDue($settings, CarbonImmutable::parse('1970-01-08 20:20:00', 'UTC')));
    }

    public function test_manual_backup_runs_when_automation_is_off_and_only_the_last_valid_backup_is_protected(): void
    {
        Storage::fake('backup_local');
        $this->mockArchiveBuilder();
        $administrator = User::factory()->superAdmin()->create();
        BackupSetting::current()->update(['automated_enabled' => false]);

        $this->actingAs($administrator)->postJson(route('super-admin.backups.run'), ['type' => 'storage'])
            ->assertOk()
            ->assertJsonPath('runs.0.status', 'succeeded');
        $first = BackupRun::query()->firstOrFail();
        $this->assertTrue(Storage::disk('backup_local')->exists($first->file_path));
        $this->assertSame(strlen('test backup archive'), $first->size_bytes);
        $this->assertSame(hash('sha256', 'test backup archive'), $first->checksum);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.created', 'user_id' => $administrator->id]);
        $this->actingAs($administrator)->get(route('super-admin.backups.download', $first))
            ->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.downloaded', 'user_id' => $administrator->id]);

        $this->deleteJson(route('super-admin.backups.destroy', $first))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('backup');

        $this->postJson(route('super-admin.backups.run'), ['type' => 'storage'])->assertOk();
        $this->deleteJson(route('super-admin.backups.destroy', $first))->assertOk();
        $this->assertDatabaseHas('backup_runs', ['id' => $first->id, 'status' => 'deleted', 'file_path' => null]);
    }

    public function test_complete_manual_backup_creates_separate_database_and_storage_archives(): void
    {
        Storage::fake('backup_local');
        $this->mockArchiveBuilder();
        $administrator = User::factory()->superAdmin()->create();

        $this->actingAs($administrator)->postJson(route('super-admin.backups.run'), ['type' => 'full'])
            ->assertOk()
            ->assertJsonCount(2, 'runs')
            ->assertJsonPath('runs.0.type', 'database')
            ->assertJsonPath('runs.1.type', 'storage');
        $this->assertDatabaseCount('backup_runs', 2);
    }

    public function test_manual_backup_refuses_to_overlap_an_active_backup(): void
    {
        Storage::fake('backup_local');
        $administrator = User::factory()->superAdmin()->create();
        $lock = Cache::lock('backup-management:execution', 60);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($administrator)->postJson(route('super-admin.backups.run'), ['type' => 'storage'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('backup');
            $this->assertDatabaseCount('backup_runs', 0);
        } finally {
            $lock->release();
        }
    }

    public function test_scheduled_backups_use_the_saved_toggle_and_manual_runs_remain_available(): void
    {
        Storage::fake('backup_local');
        $this->mockArchiveBuilder();
        $setting = BackupSetting::current();
        $setting->update([
            'automated_enabled' => true,
            'database_enabled' => false,
            'storage_enabled' => true,
            'frequency' => 'daily',
            'execution_time' => '04:20:00',
        ]);
        CarbonClock::setTestNow(CarbonImmutable::parse('2026-12-10 04:20:00', 'UTC'));

        try {
            $runs = app(BackupService::class)->runScheduled();
            $this->assertCount(1, $runs);
            $this->assertSame('storage', $runs[0]->type);

            $setting->update(['automated_enabled' => false]);
            $this->assertSame([], app(BackupService::class)->runScheduled());

            $administrator = User::factory()->superAdmin()->create();
            $this->actingAs($administrator)->postJson(route('super-admin.backups.run'), ['type' => 'storage'])
                ->assertOk();
        } finally {
            CarbonClock::setTestNow();
        }
    }

    public function test_encryption_cannot_be_enabled_without_a_private_key(): void
    {
        config(['backups.encryption_key' => null]);
        $administrator = User::factory()->superAdmin()->create();

        $this->actingAs($administrator)
            ->putJson(route('super-admin.backups.settings.update'), $this->settingsPayload([
                'encryption_enabled' => true,
            ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('encryption_enabled');
    }

    public function test_unconfigured_remote_destination_records_a_failure_without_credentials(): void
    {
        Storage::fake('backup_s3');
        config(['backups.s3' => [
            'key' => null,
            'secret' => null,
            'region' => null,
            'bucket' => null,
            'endpoint' => null,
        ]]);
        BackupSetting::current()->update(['destination' => 's3']);
        $administrator = User::factory()->superAdmin()->create();

        $this->actingAs($administrator)->postJson(route('super-admin.backups.run'), ['type' => 'storage'])
            ->assertUnprocessable()
            ->assertJsonPath('runs.0.status', 'failed');

        $run = BackupRun::query()->firstOrFail();
        $this->assertTrue($run->details['destination_failure']);
        $this->assertStringNotContainsString('secret', $run->error_message);
    }

    public function test_failed_backup_is_recorded_without_exposing_untrusted_exception_details(): void
    {
        Storage::fake('backup_local');
        $builder = Mockery::mock(BackupArchiveBuilder::class);
        $builder->shouldReceive('build')->once()->andThrow(new \PDOException('sensitive database endpoint and credentials'));
        $this->app->instance(BackupArchiveBuilder::class, $builder);
        $administrator = User::factory()->superAdmin()->create();

        $this->actingAs($administrator)->postJson(route('super-admin.backups.run'), ['type' => 'storage'])
            ->assertUnprocessable()
            ->assertJsonMissing(['message' => 'sensitive database endpoint and credentials']);

        $run = BackupRun::query()->firstOrFail();
        $this->assertSame('failed', $run->status);
        $this->assertSame('The backup operation failed. Check server capabilities and application logs for a redacted diagnostic.', $run->error_message);
        $this->assertNull($run->file_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.failed', 'user_id' => $administrator->id]);
    }

    public function test_cleanup_respects_the_retention_period_and_count(): void
    {
        Storage::fake('backup_local');
        BackupSetting::current()->update(['retention_days' => 30, 'retention_count' => 2]);
        $oldRuns = collect([40, 50, 60])->map(function (int $age): BackupRun {
            $identifier = (string) str()->uuid();
            $path = $identifier.'.zip';
            Storage::disk('backup_local')->put($path, 'archive');

            return BackupRun::query()->create([
                'identifier' => $identifier,
                'type' => 'storage',
                'status' => 'succeeded',
                'disk' => 'backup_local',
                'file_path' => $path,
                'size_bytes' => 7,
                'started_at' => now()->subDays($age),
                'completed_at' => now()->subDays($age),
            ]);
        });

        $result = app(BackupService::class)->cleanup();

        $this->assertSame(['deleted' => 1, 'retained' => 2, 'failures' => 0, 'interrupted' => 0], $result);
        $this->assertSame('expired', $oldRuns->last()->fresh()->status);
        $this->assertTrue(Storage::disk('backup_local')->exists($oldRuns->first()->file_path));
    }

    public function test_cleanup_never_deletes_the_last_available_archive_if_a_newer_record_is_missing(): void
    {
        Storage::fake('backup_local');
        BackupSetting::current()->update(['retention_days' => 30, 'retention_count' => 1]);
        BackupRun::query()->create([
            'identifier' => (string) str()->uuid(),
            'type' => 'storage',
            'status' => 'succeeded',
            'disk' => 'backup_local',
            'file_path' => 'missing.zip',
            'started_at' => now()->subDays(40),
            'completed_at' => now()->subDays(40),
        ]);
        $validRuns = collect([50, 60])->map(function (int $age): BackupRun {
            $identifier = (string) str()->uuid();
            $path = $identifier.'.zip';
            Storage::disk('backup_local')->put($path, 'archive');

            return BackupRun::query()->create([
                'identifier' => $identifier,
                'type' => 'storage',
                'status' => 'succeeded',
                'disk' => 'backup_local',
                'file_path' => $path,
                'started_at' => now()->subDays($age),
                'completed_at' => now()->subDays($age),
            ]);
        });

        app(BackupService::class)->cleanup();

        $this->assertSame('expired', $validRuns->first()->fresh()->status);
        $this->assertSame('succeeded', $validRuns->last()->fresh()->status);
        $this->assertTrue(Storage::disk('backup_local')->exists($validRuns->last()->file_path));
    }

    public function test_cleanup_marks_abandoned_runs_as_failed_and_removes_their_partial_files(): void
    {
        Storage::fake('backup_local');
        $identifier = (string) str()->uuid();
        $path = $identifier.'.zip';
        Storage::disk('backup_local')->put($path, 'partial archive');
        $run = BackupRun::query()->create([
            'identifier' => $identifier,
            'type' => 'storage',
            'status' => 'running',
            'disk' => 'backup_local',
            'file_path' => $path,
            'started_at' => now()->subDays(2),
        ]);

        $result = app(BackupService::class)->cleanup();

        $this->assertSame(1, $result['interrupted']);
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertFalse(Storage::disk('backup_local')->exists($path));
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.interrupted']);
    }

    private function mockArchiveBuilder(): void
    {
        $builder = Mockery::mock(BackupArchiveBuilder::class);
        $builder->shouldReceive('build')->andReturnUsing(function (BackupRun $run, string $workspace): string {
            $path = $workspace.DIRECTORY_SEPARATOR.$run->identifier.'.zip';
            file_put_contents($path, 'test backup archive');

            return $path;
        });
        $this->app->instance(BackupArchiveBuilder::class, $builder);
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'enabled' => true,
            'automated_enabled' => false,
            'database_enabled' => true,
            'storage_enabled' => true,
            'frequency' => 'daily',
            'interval' => 1,
            'weekday' => null,
            'execution_time' => '02:00',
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
            'notification_email' => null,
        ], $overrides);
    }
}
