<?php

namespace Tests\Feature;

use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Models\User;
use App\Services\Backups\BackupArchiveBuilder;
use App\Services\Backups\BackupException;
use App\Services\Backups\BackupRestorer;
use App\Services\Backups\DatabaseDumpExporter;
use App\Services\Backups\BackupService;
use Carbon\Carbon as CarbonClock;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\File;
use Mockery;
use Tests\TestCase;
use ZipArchive;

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
        $this->assertTrue($service->isDue($settings, CarbonImmutable::parse('1970-01-15 04:20:00', 'UTC')));
        $settings->last_scheduled_at = CarbonImmutable::parse('1970-01-15 04:20:00', 'UTC');
        $this->assertFalse($service->isDue($settings, CarbonImmutable::parse('1970-01-15 04:20:12', 'UTC')));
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
        $this->assertTrue($service->isDue($settings, CarbonImmutable::parse('1970-01-08 20:20:00', 'UTC')));
        $settings->last_scheduled_at = CarbonImmutable::parse('1970-01-08 19:20:00', 'UTC');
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

        $this->deleteJson(route('super-admin.backups.destroy', $first), [
            'confirmation' => 'DELETE wrong-identifier',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation');
        $this->deleteJson(route('super-admin.backups.destroy', $first), [
            'confirmation' => 'DELETE '.$first->identifier,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('backup');

        $this->postJson(route('super-admin.backups.run'), ['type' => 'storage'])->assertOk();
        $this->deleteJson(route('super-admin.backups.destroy', $first), [
            'confirmation' => 'DELETE '.$first->identifier,
        ])->assertOk();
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
        $lock = Cache::store('file')->lock('backup-management:execution', 60);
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

    public function test_missed_schedule_runs_once_and_records_intended_and_actual_times(): void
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
            'schedule_anchor_at' => CarbonImmutable::parse('2026-12-10 04:20:00', 'UTC'),
            'last_scheduled_at' => null,
        ]);
        CarbonClock::setTestNow(CarbonImmutable::parse('2026-12-10 06:12:30', 'UTC'));

        try {
            $runs = app(BackupService::class)->runScheduled();
            $this->assertCount(1, $runs);
            $this->assertSame('2026-12-10T04:20:00+00:00', $runs[0]->details['intended_scheduled_at']);
            $this->assertSame('2026-12-10T06:12:30+00:00', $runs[0]->details['actual_execution_at']);
            $this->assertSame([], app(BackupService::class)->runScheduled());
            $this->assertDatabaseCount('backup_runs', 1);
        } finally {
            CarbonClock::setTestNow();
        }
    }

    public function test_changing_schedule_does_not_run_an_old_due_slot_or_duplicate_a_claimed_slot(): void
    {
        Storage::fake('backup_local');
        $this->mockArchiveBuilder();
        $administrator = User::factory()->superAdmin()->create();
        CarbonClock::setTestNow(CarbonImmutable::parse('2026-12-10 06:00:00', 'UTC'));
        try {
            $this->actingAs($administrator)
                ->putJson(route('super-admin.backups.settings.update'), $this->settingsPayload([
                    'automated_enabled' => true,
                    'database_enabled' => false,
                    'storage_enabled' => true,
                    'execution_time' => '07:00',
                ]))->assertOk();

            $setting = BackupSetting::current()->fresh();
            $this->assertSame('2026-12-10 07:00:00', $setting->schedule_anchor_at?->format('Y-m-d H:i:s'));
            $this->assertSame([], app(BackupService::class)->runScheduled());
            $this->assertSame([], app(BackupService::class)->runScheduled());
            $this->assertDatabaseCount('backup_runs', 0);

            CarbonClock::setTestNow(CarbonImmutable::parse('2026-12-10 07:01:00', 'UTC'));
            $runs = app(BackupService::class)->runScheduled();
            $this->assertCount(1, $runs);
            $this->assertSame([], app(BackupService::class)->runScheduled());
        } finally {
            CarbonClock::setTestNow();
        }
    }

    public function test_storage_backup_is_inspected_and_restored_to_its_configured_upload_root(): void
    {
        Storage::fake('backup_local');
        config(['backups.storage_roots' => [
            'storage/app/private/businesses' => 'framework/testing/restored-businesses',
        ]]);
        $administrator = User::factory()->superAdmin()->create();
        $backup = $this->storeArchive('storage', [
            'storage/app/private/businesses/42/logo.txt' => 'restored logo',
        ]);

        $this->actingAs($administrator)->getJson(route('super-admin.backups.inspect', $backup))
            ->assertOk()
            ->assertJsonPath('integrity.valid', true)
            ->assertJsonPath('manifest.file_count', 1);
        $this->postJson(route('super-admin.backups.restore', $backup), [
            'confirmation' => 'RESTORE '.$backup->identifier,
        ])->assertOk()
            ->assertJsonPath('restoration.status', 'succeeded')
            ->assertJsonPath('restoration.restored_files', 1);

        $this->assertSame(
            'restored logo',
            file_get_contents(storage_path('framework/testing/restored-businesses/42/logo.txt')),
        );
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.succeeded']);
    }

    public function test_database_restore_creates_and_preserves_a_safety_backup(): void
    {
        Storage::fake('backup_local');
        $administrator = User::factory()->superAdmin()->create();
        $driver = app(DatabaseDumpExporter::class)->capability()['driver'];
        $backup = $this->storeArchive(
            'database',
            [$driver === 'sqlite' ? 'database.sqlite' : 'database.sql' => 'database dump'],
            databaseDriver: $driver,
        );
        $exporter = Mockery::mock(DatabaseDumpExporter::class);
        $exporter->shouldReceive('capability')->atLeast()->once()->andReturn([
            'available' => true,
            'driver' => $driver,
            'utility' => 'test-exporter',
            'restore_available' => true,
            'restore_utility' => 'test-importer',
        ]);
        $exporter->shouldReceive('export')->once()->andReturnUsing(function (string $destination) use ($driver): array {
            file_put_contents($destination, 'current database safety dump');

            return ['file' => $destination, 'driver' => $driver];
        });
        $exporter->shouldReceive('restore')->once()->andReturnUsing(function () use ($backup): void {
            BackupRun::query()->where('identifier', '!=', $backup->identifier)->delete();
        });
        $this->app->instance(DatabaseDumpExporter::class, $exporter);

        $response = $this->actingAs($administrator)->postJson(route('super-admin.backups.restore', $backup), [
            'confirmation' => 'RESTORE '.$backup->identifier,
        ])->assertOk()
            ->assertJsonPath('restoration.status', 'succeeded');
        $safetyIdentifier = $response->json('restoration.safety_backup_identifier');

        $this->assertNotEmpty($safetyIdentifier);
        $this->assertDatabaseHas('backup_runs', [
            'identifier' => $safetyIdentifier,
            'type' => 'database',
            'status' => 'succeeded',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.safety_created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.succeeded']);
    }

    public function test_failed_database_import_rolls_back_from_the_safety_backup(): void
    {
        Storage::fake('backup_local');
        $administrator = User::factory()->superAdmin()->create();
        $driver = app(DatabaseDumpExporter::class)->capability()['driver'];
        $backup = $this->storeArchive(
            'database',
            [$driver === 'sqlite' ? 'database.sqlite' : 'database.sql' => 'target database'],
            databaseDriver: $driver,
        );
        $exporter = Mockery::mock(DatabaseDumpExporter::class);
        $exporter->shouldReceive('capability')->atLeast()->once()->andReturn([
            'available' => true,
            'driver' => $driver,
            'utility' => 'test-exporter',
            'restore_available' => true,
            'restore_utility' => 'test-importer',
        ]);
        $exporter->shouldReceive('export')->once()->andReturnUsing(function (string $destination) use ($driver): array {
            file_put_contents($destination, 'current database safety dump');

            return ['file' => $destination, 'driver' => $driver];
        });
        $importAttempt = 0;
        $exporter->shouldReceive('restore')->twice()->andReturnUsing(function () use (&$importAttempt): void {
            $importAttempt++;
            if ($importAttempt === 1) {
                throw new BackupException('The target database import was interrupted.');
            }
        });
        $this->app->instance(DatabaseDumpExporter::class, $exporter);

        $this->actingAs($administrator)->postJson(route('super-admin.backups.restore', $backup), [
            'confirmation' => 'RESTORE '.$backup->identifier,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('restore')
            ->assertJsonPath('errors.restore.0', 'The target database import was interrupted.');

        $this->assertSame(2, $importAttempt);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.rolled_back']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.failed']);
        $this->assertSame([], glob(storage_path('app/private/backups/.working/restore-'.$backup->identifier.'-*'), GLOB_ONLYDIR));
    }

    public function test_invalid_archives_and_checksum_mismatches_cannot_be_restored(): void
    {
        Storage::fake('backup_local');
        $administrator = User::factory()->superAdmin()->create();
        $backup = $this->storeArchive('storage', [
            'storage/app/private/businesses/logo.txt' => 'content',
        ], checksum: str_repeat('0', 64));

        $this->actingAs($administrator)->getJson(route('super-admin.backups.inspect', $backup))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('backup');
        $this->postJson(route('super-admin.backups.restore', $backup), [
            'confirmation' => 'RESTORE '.$backup->identifier,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('backup');

        $corrupt = $this->storeInvalidArchive();
        $this->getJson(route('super-admin.backups.inspect', $corrupt))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('backup');

        $invalidManifest = $this->storeArchive('storage', [
            'storage/app/private/businesses/logo.txt' => 'content',
        ], manifestOverrides: ['format' => 999]);
        $this->getJson(route('super-admin.backups.inspect', $invalidManifest))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('backup');
    }

    public function test_storage_restore_rejects_archive_path_traversal(): void
    {
        Storage::fake('backup_local');
        config(['backups.storage_roots' => [
            'storage/app/private/businesses' => 'framework/testing/restore-traversal',
        ]]);
        $administrator = User::factory()->superAdmin()->create();
        $backup = $this->storeArchive('storage', [
            'storage/app/private/businesses/../../escaped.txt' => 'not written',
        ]);

        $this->actingAs($administrator)->getJson(route('super-admin.backups.inspect', $backup))
            ->assertUnprocessable();
        $this->assertFileDoesNotExist(storage_path('framework/testing/escaped.txt'));
    }

    public function test_restoration_requires_write_permission_and_typed_confirmation(): void
    {
        Storage::fake('backup_local');
        $backup = $this->storeArchive('storage', [
            'storage/app/private/businesses/logo.txt' => 'content',
        ]);
        $reader = User::factory()->administrator()->create();
        $reader->dashboardModulePermissions()->create([
            'module' => 'system_backups',
            'can_read' => true,
            'can_write' => false,
        ]);

        $this->actingAs($reader)->postJson(route('super-admin.backups.restore', $backup), [
            'confirmation' => 'RESTORE '.$backup->identifier,
        ])->assertForbidden();

        $administrator = User::factory()->superAdmin()->create();
        $this->actingAs($administrator)->postJson(route('super-admin.backups.restore', $backup), [
            'confirmation' => 'restore '.$backup->identifier,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation');
    }

    public function test_interrupted_restoration_is_recorded_in_the_audit_log(): void
    {
        Storage::fake('backup_local');
        $administrator = User::factory()->superAdmin()->create();
        $backup = $this->storeArchive('storage', [
            'storage/app/private/businesses/logo.txt' => 'content',
        ]);
        $restorer = Mockery::mock(BackupRestorer::class);
        $restorer->shouldReceive('inspect')->once()->andReturn([
            'valid' => true,
            'type' => 'storage',
            'file_count' => 1,
            'database_driver' => null,
            'encrypted' => false,
        ]);
        $restorer->shouldReceive('restore')->once()->andThrow(new BackupException('The restore was interrupted.'));
        $this->app->instance(BackupRestorer::class, $restorer);

        $this->actingAs($administrator)->postJson(route('super-admin.backups.restore', $backup), [
            'confirmation' => 'RESTORE '.$backup->identifier,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('restore');

        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.started']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.failed']);
    }

    public function test_cleanup_marks_a_durably_interrupted_storage_restore_for_manual_recovery(): void
    {
        Storage::fake('backup_local');
        $actor = User::factory()->superAdmin()->create();
        $backup = $this->storeArchive('storage', [
            'storage/app/private/businesses/logo.txt' => 'content',
        ]);
        $workspace = storage_path('app/private/backups/.working/restore-crash-'.str()->uuid());
        File::ensureDirectoryExists($workspace);
        file_put_contents($workspace.DIRECTORY_SEPARATOR.'restore-state.json', json_encode([
            'version' => 1,
            'status' => 'started',
            'actor_id' => $actor->id,
            'target' => ['identifier' => $backup->identifier, 'type' => 'storage'],
            'safety_backup' => null,
        ], JSON_THROW_ON_ERROR));
        touch($workspace, now()->subHours(2)->getTimestamp());

        $result = app(BackupService::class)->cleanup();

        $this->assertSame(1, $result['interrupted']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.interrupted']);
        $state = json_decode(file_get_contents($workspace.DIRECTORY_SEPARATOR.'restore-state.json'), true);
        $this->assertSame('interrupted', $state['status']);
        File::deleteDirectory($workspace);
    }

    public function test_cleanup_uses_the_safety_archive_to_recover_an_interrupted_database_restore(): void
    {
        Storage::fake('backup_local');
        $actor = User::factory()->superAdmin()->create();
        $driver = app(DatabaseDumpExporter::class)->capability()['driver'];
        $safetyBackup = $this->storeArchive(
            'database',
            [$driver === 'sqlite' ? 'database.sqlite' : 'database.sql' => 'safety database'],
            databaseDriver: $driver,
        );
        $workspace = storage_path('app/private/backups/.working/restore-crash-'.str()->uuid());
        File::ensureDirectoryExists($workspace);
        $safetyDetails = [
            'identifier' => $safetyBackup->identifier,
            'type' => $safetyBackup->type,
            'status' => $safetyBackup->status,
            'disk' => $safetyBackup->disk,
            'file_path' => $safetyBackup->file_path,
            'size_bytes' => $safetyBackup->size_bytes,
            'checksum' => $safetyBackup->checksum,
            'encrypted' => false,
            'created_by' => $actor->id,
            'details' => ['destination' => 'local'],
            'started_at' => now()->subHours(2)->toIso8601String(),
            'completed_at' => now()->subHours(2)->toIso8601String(),
        ];
        file_put_contents($workspace.DIRECTORY_SEPARATOR.'restore-state.json', json_encode([
            'version' => 1,
            'status' => 'started',
            'actor_id' => $actor->id,
            'target' => ['identifier' => (string) str()->uuid(), 'type' => 'database'],
            'safety_backup' => $safetyDetails,
        ], JSON_THROW_ON_ERROR));
        touch($workspace, now()->subHours(2)->getTimestamp());
        $restorer = Mockery::mock(BackupRestorer::class);
        $restorer->shouldReceive('restore')->once()->andReturn([
            'type' => 'database',
            'restored_files' => 1,
            'database_driver' => $driver,
        ]);
        $this->app->instance(BackupRestorer::class, $restorer);

        $result = app(BackupService::class)->cleanup();

        $this->assertSame(1, $result['interrupted']);
        $this->assertDatabaseHas('backup_runs', [
            'identifier' => $safetyBackup->identifier,
            'status' => 'succeeded',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.recovered']);
        $this->assertDirectoryDoesNotExist($workspace);
    }

    public function test_cleanup_restores_the_safety_archive_after_a_durable_database_restore_interruption(): void
    {
        Storage::fake('backup_local');
        $actor = User::factory()->superAdmin()->create();
        $driver = app(DatabaseDumpExporter::class)->capability()['driver'];
        $safetyBackup = $this->storeArchive(
            'database',
            [$driver === 'sqlite' ? 'database.sqlite' : 'database.sql' => 'safety database'],
            databaseDriver: $driver,
        );
        $workspace = storage_path('app/private/backups/.working/restore-crash-'.str()->uuid());
        File::ensureDirectoryExists($workspace);
        $safetyDetails = [
            'identifier' => $safetyBackup->identifier,
            'type' => $safetyBackup->type,
            'status' => $safetyBackup->status,
            'disk' => $safetyBackup->disk,
            'file_path' => $safetyBackup->file_path,
            'size_bytes' => $safetyBackup->size_bytes,
            'checksum' => $safetyBackup->checksum,
            'encrypted' => $safetyBackup->encrypted,
            'created_by' => $actor->id,
            'details' => ['destination' => 'local'],
            'started_at' => now()->subHours(2)->toIso8601String(),
            'completed_at' => now()->subHours(2)->toIso8601String(),
        ];
        file_put_contents($workspace.DIRECTORY_SEPARATOR.'restore-state.json', json_encode([
            'version' => 1,
            'status' => 'started',
            'actor_id' => $actor->id,
            'target' => ['identifier' => (string) str()->uuid(), 'type' => 'database'],
            'safety_backup' => $safetyDetails,
        ], JSON_THROW_ON_ERROR));
        touch($workspace, now()->subHours(2)->getTimestamp());
        $restorer = Mockery::mock(BackupRestorer::class);
        $restorer->shouldReceive('restore')->once()->andReturn([
            'type' => 'database',
            'restored_files' => 1,
            'database_driver' => $driver,
        ]);
        $this->app->instance(BackupRestorer::class, $restorer);

        $result = app(BackupService::class)->cleanup();

        $this->assertSame(1, $result['interrupted']);
        $this->assertDatabaseHas('backup_runs', [
            'identifier' => $safetyBackup->identifier,
            'status' => 'succeeded',
        ]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'backup.restoration.recovered']);
        $this->assertDirectoryDoesNotExist($workspace);
    }

    public function test_restore_refuses_to_overlap_an_active_backup_operation(): void
    {
        Storage::fake('backup_local');
        $administrator = User::factory()->superAdmin()->create();
        $backup = $this->storeArchive('storage', [
            'storage/app/private/businesses/logo.txt' => 'content',
        ]);
        $lock = Cache::store('file')->lock('backup-management:execution', 60);
        $this->assertTrue($lock->get());

        try {
            $this->actingAs($administrator)->postJson(route('super-admin.backups.restore', $backup), [
                'confirmation' => 'RESTORE '.$backup->identifier,
            ])->assertUnprocessable()
                ->assertJsonValidationErrors('restore');
        } finally {
            $lock->release();
        }
    }

    public function test_dashboard_reports_hosting_capabilities_for_backup_operations(): void
    {
        $administrator = User::factory()->superAdmin()->create();

        $response = $this->actingAs($administrator)->getJson(route('super-admin.backups.index'))->assertOk();
        $response->assertJsonStructure([
            'capabilities' => [
                'php_cli' => ['available', 'binary', 'message'],
                'workspace' => ['available', 'path', 'message'],
                'restoration' => ['database_available', 'storage_available'],
                'runtime' => ['max_execution_time', 'memory_limit', 'temporary_disk_free_bytes'],
            ],
            'overview' => ['missed_scheduled_backup', 'last_intended_scheduled_backup'],
            'restoration_history',
        ]);
        $this->assertIsBool($response->json('capabilities.zip'));
        $this->assertIsString($response->json('capabilities.database.driver'));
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
     * @param  array<string, string>  $entries
     */
    private function storeArchive(
        string $type,
        array $entries,
        ?string $checksum = null,
        ?string $databaseDriver = null,
        array $manifestOverrides = [],
    ): BackupRun {
        $identifier = (string) str()->uuid();
        $workspace = storage_path('framework/testing/backup-fixtures');
        File::ensureDirectoryExists($workspace);
        $archivePath = $workspace.DIRECTORY_SEPARATOR.$identifier.'.zip';
        $zip = new ZipArchive;
        $this->assertSame(true, $zip->open($archivePath, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        foreach ($entries as $entryName => $contents) {
            $this->assertTrue($zip->addFromString($entryName, $contents));
        }
        $manifest = [
            'format' => 1,
            'identifier' => $identifier,
            'type' => $type,
            'created_at' => now()->toIso8601String(),
            'laravel_version' => app()->version(),
            'database_driver' => $databaseDriver,
            'contents' => array_keys($entries),
            'encrypted' => false,
        ];
        $manifest = array_replace($manifest, $manifestOverrides);
        $this->assertTrue($zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        $this->assertTrue($zip->close());
        $archive = file_get_contents($archivePath);
        @unlink($archivePath);
        $this->assertIsString($archive);
        $path = $identifier.'.zip';
        Storage::disk('backup_local')->put($path, $archive);

        return BackupRun::query()->create([
            'identifier' => $identifier,
            'type' => $type,
            'status' => 'succeeded',
            'disk' => 'backup_local',
            'file_path' => $path,
            'size_bytes' => strlen($archive),
            'checksum' => $checksum ?? hash('sha256', $archive),
            'encrypted' => false,
            'started_at' => now(),
            'completed_at' => now(),
        ]);
    }

    private function storeInvalidArchive(): BackupRun
    {
        $identifier = (string) str()->uuid();
        $path = $identifier.'.zip';
        $contents = 'not a zip archive';
        Storage::disk('backup_local')->put($path, $contents);

        return BackupRun::query()->create([
            'identifier' => $identifier,
            'type' => 'storage',
            'status' => 'succeeded',
            'disk' => 'backup_local',
            'file_path' => $path,
            'size_bytes' => strlen($contents),
            'checksum' => hash('sha256', $contents),
            'started_at' => now(),
            'completed_at' => now(),
        ]);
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
