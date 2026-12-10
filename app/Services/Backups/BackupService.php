<?php

namespace App\Services\Backups;

use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Models\BackupSetting;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use Symfony\Component\Process\Process;
use Throwable;

class BackupService
{
    public function __construct(
        private readonly BackupArchiveBuilder $archiveBuilder,
        private readonly DatabaseDumpExporter $databaseExporter,
        private readonly BackupRestorer $restorer,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function dashboard(): array
    {
        $settings = BackupSetting::current();
        $latest = BackupRun::query()->latest('started_at')->first();
        $lastSuccessful = BackupRun::query()->where('status', 'succeeded')
            ->latest('completed_at')->first();
        $destination = $this->destinationStatus($settings);
        $latestStored = BackupRun::query()->where('status', 'succeeded')
            ->whereNotNull('file_path')->latest('completed_at')->first();
        $now = CarbonImmutable::now(config('app.timezone'));
        $latestDue = $this->latestScheduledAt($settings, $now);
        $lastClaimed = $settings->last_scheduled_at
            ? CarbonImmutable::instance($settings->last_scheduled_at)
            : null;
        $restoreHistory = AuditLog::query()
            ->whereIn('action', [
                'backup.restoration.started',
                'backup.restoration.succeeded',
                'backup.restoration.failed',
                'backup.restoration.interrupted',
                'backup.restoration.recovered',
                'backup.restoration.rolled_back',
            ])
            ->latest()->limit(20)->get();
        $workspacePath = storage_path('app/private/backups');
        $workspaceAvailable = is_dir($workspacePath)
            ? is_writable($workspacePath)
            : is_writable(dirname($workspacePath));
        $databaseCapability = $this->databaseExporter->capability();
        $phpCli = $this->phpCliCapability();
        $storageRootCapabilities = $this->storageRootCapabilities();
        $storageRestoreAvailable = $workspaceAvailable && $this->storageRestoreAvailable($storageRootCapabilities);
        $databaseRestoreAvailable = $workspaceAvailable
            && class_exists(\ZipArchive::class)
            && ($databaseCapability['restore_available'] ?? false)
            && $destination['available'];

        return [
            'settings' => $this->settingsPayload($settings),
            'capabilities' => [
                'database' => $databaseCapability,
                'process_control' => function_exists('proc_open'),
                'php_cli' => $phpCli,
                'zip' => class_exists(\ZipArchive::class),
                'sqlite3' => class_exists(\SQLite3::class),
                'openssl' => extension_loaded('openssl'),
                'workspace' => [
                    'available' => $workspaceAvailable,
                    'path' => $workspacePath,
                    'message' => $workspaceAvailable
                        ? 'The protected backup workspace is writable.'
                        : 'The protected backup workspace is not writable by PHP.',
                ],
                'runtime' => [
                    'max_execution_time' => ini_get('max_execution_time'),
                    'memory_limit' => ini_get('memory_limit'),
                    'temporary_disk_free_bytes' => disk_free_space(storage_path('app')) ?: null,
                ],
                'restoration' => [
                    'database_available' => $databaseRestoreAvailable,
                    'database_message' => $databaseRestoreAvailable
                        ? 'A database restore utility, protected workspace, and safety-backup destination are available.'
                        : 'Database restore requires ZipArchive, a writable protected workspace, an import utility, and an available safety-backup destination.',
                    'storage_available' => $storageRestoreAvailable,
                ],
                'storage_roots' => $storageRootCapabilities,
                'zip_encryption' => defined('ZipArchive::EM_AES_256')
                    && method_exists(\ZipArchive::class, 'setEncryptionName')
                    && $this->archiveBuilder->encryptionAvailable(),
                's3_adapter' => class_exists(AwsS3V3Adapter::class),
                'notification_email_configured' => (bool) ($settings->notification_email
                    ?: User::query()->whereIn('account_type', [
                        User::ACCOUNT_TYPE_ADMINISTRATOR,
                        User::ACCOUNT_TYPE_SUPER_ADMIN,
                    ])->where('is_active', true)->whereNotNull('email')->exists()),
                'notifications_available' => (bool) ($settings->notification_email
                    ?: User::query()->whereIn('account_type', [
                        User::ACCOUNT_TYPE_ADMINISTRATOR,
                        User::ACCOUNT_TYPE_SUPER_ADMIN,
                    ])->where('is_active', true)->whereNotNull('email')->exists())
                    && ! in_array(config('mail.default'), ['log', 'array'], true),
            ],
            'overview' => [
                'system_enabled' => $settings->enabled,
                'automated_enabled' => $settings->automated_enabled,
                'last_successful_backup' => $lastSuccessful?->completed_at?->toIso8601String(),
                'next_scheduled_backup' => $settings->enabled && $settings->automated_enabled
                    ? $this->nextScheduledAt($settings, $now)?->toIso8601String()
                    : null,
                'missed_scheduled_backup' => $settings->enabled && $settings->automated_enabled
                    && $latestDue !== null
                    && ($lastClaimed === null || $latestDue->greaterThan($lastClaimed)),
                'last_intended_scheduled_backup' => $lastClaimed?->toIso8601String(),
                'last_scheduled_backup_due' => $latestDue?->toIso8601String(),
                'stored_backup_count' => BackupRun::query()->where('status', 'succeeded')
                    ->whereNotNull('file_path')->count(),
                'latest_size_bytes' => $latestStored?->size_bytes,
                'latest_backup_status' => $latest?->status,
                'destination' => $destination,
            ],
            'history' => BackupRun::query()->with('creator:id,email')
                ->latest('started_at')->paginate(25)
                ->through(fn (BackupRun $run): array => $this->runPayload($run)),
            'restoration_history' => $restoreHistory->map(fn (AuditLog $entry): array => [
                'action' => $entry->action,
                'created_at' => $entry->created_at?->toIso8601String(),
                'actor' => $entry->actor?->email,
                'details' => $entry->new_values ?? [],
            ])->values(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateSettings(array $data, User $actor): BackupSetting
    {
        if (($data['encryption_enabled'] ?? false) && ! $this->archiveBuilder->encryptionAvailable()) {
            throw ValidationException::withMessages([
                'encryption_enabled' => 'Configure a BACKUP_ENCRYPTION_KEY of at least 32 characters and PHP Zip AES-256 support before enabling encryption.',
            ]);
        }

        BackupSetting::current();
        $previous = [];
        $settings = DB::transaction(function () use ($data, $actor, &$previous): BackupSetting {
            $settings = BackupSetting::query()->lockForUpdate()->findOrFail(1);
            $previous = $this->settingsPayload($settings);
            $settings->fill($data);
            $scheduleChanged = $settings->isDirty([
                'automated_enabled',
                'enabled',
                'frequency',
                'interval',
                'weekday',
                'execution_time',
            ]);
            if (! $settings->automated_enabled || ! $settings->enabled) {
                $settings->schedule_anchor_at = null;
            } elseif ($scheduleChanged || ! $settings->schedule_anchor_at) {
                $settings->schedule_anchor_at = $this->scheduleAnchor($settings, CarbonImmutable::now(config('app.timezone')));
            }
            if ($scheduleChanged || ! $settings->automated_enabled || ! $settings->enabled) {
                $settings->last_scheduled_at = null;
            }
            $settings->updated_by = $actor->id;
            $settings->save();

            return $settings;
        });

        AuditLog::record($actor, 'backup.settings.updated', $settings, $previous, $this->settingsPayload($settings), [
            'source' => 'backup-management',
        ]);

        return $settings->refresh();
    }

    /**
     * @return list<BackupRun>
     */
    public function runManual(string $type, User $actor): array
    {
        return $this->execute($type, $actor, false);
    }

    /**
     * @return list<BackupRun>
     */
    public function runScheduled(): array
    {
        $lock = Cache::store('file')->lock('backup-management:execution', 86400);
        if (! $lock->get()) {
            return [];
        }

        try {
            $now = CarbonImmutable::now(config('app.timezone'));
            $claim = DB::transaction(function () use ($now): ?array {
                $settings = BackupSetting::query()->lockForUpdate()->find(1);
                if (! $settings || ! $settings->enabled || ! $settings->automated_enabled
                    || $this->enabledTypes($settings) === []) {
                    return null;
                }

                $scheduledAt = $this->latestScheduledAt($settings, $now);
                if ($scheduledAt === null
                    || ($settings->last_scheduled_at
                        && $scheduledAt->lessThanOrEqualTo(CarbonImmutable::instance($settings->last_scheduled_at)))) {
                    return null;
                }

                $settings->last_scheduled_at = $scheduledAt;
                $settings->save();

                return [$settings, $scheduledAt];
            });

            if ($claim === null) {
                return [];
            }

            return $this->execute('scheduled', null, true, $claim[1], true, $claim[0]);
        } finally {
            $lock->release();
        }
    }

    /**
     * @return list<BackupRun>
     */
    private function execute(
        string $type,
        ?User $actor,
        bool $scheduled,
        ?CarbonImmutable $scheduledAt = null,
        bool $lockHeld = false,
        ?BackupSetting $activeSettings = null,
    ): array
    {
        $settings = $activeSettings ?? BackupSetting::current();
        if (! $scheduled && ! $settings->enabled) {
            throw ValidationException::withMessages(['backup' => 'Backups are disabled. Enable backups before running a manual backup.']);
        }

        if (! in_array($type, ['database', 'storage', 'full', 'scheduled'], true)) {
            throw ValidationException::withMessages(['type' => 'Choose a supported backup type.']);
        }

        $types = $type === 'scheduled'
            ? $this->enabledTypes($settings)
            : ($type === 'full' ? $this->enabledTypes($settings) : [$type]);
        if ($types === []) {
            throw ValidationException::withMessages(['backup' => 'Enable at least one backup type before running a backup.']);
        }

        foreach ($types as $backupType) {
            if (! $scheduled && ! $this->typeEnabled($settings, $backupType)) {
                throw ValidationException::withMessages([
                    'type' => 'The selected backup type is disabled in Backup Settings.',
                ]);
            }
        }

        $lock = $lockHeld ? null : Cache::store('file')->lock('backup-management:execution', 86400);
        if ($lock !== null && ! $lock->get()) {
            if ($scheduled) return [];
            throw ValidationException::withMessages(['backup' => 'Another backup or restoration is already running. Try again after it completes.']);
        }

        try {
            return array_map(
                fn (string $backupType): BackupRun => $this->runOne(
                    $backupType,
                    $actor,
                    $settings,
                    $scheduledAt ? [
                        'intended_scheduled_at' => $scheduledAt->toIso8601String(),
                        'actual_execution_at' => CarbonImmutable::now(config('app.timezone'))->toIso8601String(),
                    ] : [],
                ),
                $types,
            );
        } finally {
            $lock?->release();
        }
    }

    private function runOne(string $type, ?User $actor, BackupSetting $settings, array $executionDetails = []): BackupRun
    {
        $identifier = (string) str()->uuid();
        $destinationDisk = $settings->destination === 's3' ? 'backup_s3' : 'backup_local';
        $destinationPath = $identifier.'.zip';
        $run = BackupRun::query()->create([
            'identifier' => $identifier,
            'type' => $type,
            'status' => 'running',
            'disk' => $destinationDisk,
            'file_path' => $destinationPath,
            'created_by' => $actor?->id,
            'started_at' => now(),
            'details' => array_merge(
                ['trigger' => $actor ? 'manual' : 'scheduled'],
                $executionDetails,
            ),
        ]);
        $workspace = storage_path('app/private/backups/.working/'.$run->identifier);
        $archivePath = null;
        $destinationFailure = false;

        try {
            if ($settings->destination === 's3' && ! $this->s3Configured()) {
                $destinationFailure = true;
                throw new BackupException('Remote S3-compatible backup storage is not configured.');
            }

            if (! is_dir($workspace) && ! mkdir($workspace, 0700, true) && ! is_dir($workspace)) {
                throw new BackupException('A protected backup workspace could not be created.');
            }
            $archivePath = $this->archiveBuilder->build($run, $workspace, $settings->encryption_enabled);

            $disk = Storage::disk($destinationDisk);
            $stream = fopen($archivePath, 'rb');
            if ($stream === false) {
                throw new BackupException('The completed backup archive could not be read for storage.');
            }
            try {
                $destinationFailure = true;
                if (! $disk->writeStream($destinationPath, $stream)) {
                    throw new BackupException('The backup archive could not be written to its configured destination.');
                }
            } finally {
                fclose($stream);
            }

            $checksum = hash_file('sha256', $archivePath);
            if (! is_string($checksum)) {
                throw new BackupException('The completed archive checksum could not be calculated.');
            }
            if (! $disk->exists($destinationPath) || ! $this->storedChecksumMatches($disk, $destinationPath, $checksum)) {
                throw new BackupException('The backup archive was not available at its configured destination after upload.');
            }

            $run->update([
                'status' => 'succeeded',
                'disk' => $destinationDisk,
                'file_path' => $destinationPath,
                'size_bytes' => filesize($archivePath),
                'checksum' => $checksum,
                'encrypted' => $settings->encryption_enabled,
                'completed_at' => now(),
                'details' => array_merge($run->details ?? [], [
                    'database_driver' => $type === 'database'
                        ? ($this->databaseExporter->capability()['driver'] ?? null)
                        : null,
                    'destination' => $settings->destination,
                ]),
            ]);
            AuditLog::record($actor, 'backup.created', $run, [], [
                'identifier' => $run->identifier,
                'type' => $type,
                'status' => 'succeeded',
                'destination' => $settings->destination,
            ], ['source' => 'backup-management']);
            $this->notify($run, 'success', $settings);
        } catch (Throwable $exception) {
            $safeMessage = $exception instanceof BackupException
                ? $exception->getMessage()
                : 'The backup operation failed. Check server capabilities and application logs for a redacted diagnostic.';
            Log::warning('Backup operation failed.', [
                'backup_identifier' => $run->identifier,
                'exception' => get_class($exception),
                'message' => $safeMessage,
            ]);
            $partialCleanupFailed = false;
            if ($destinationDisk) {
                try {
                    $disk = Storage::disk($destinationDisk);
                    if ($disk->exists($destinationPath) && ! $disk->delete($destinationPath)) {
                        $partialCleanupFailed = true;
                    }
                } catch (Throwable) {
                    $partialCleanupFailed = true;
                }
                if ($partialCleanupFailed) {
                    Log::warning('An incomplete backup archive could not be removed.', [
                        'backup_identifier' => $run->identifier,
                    ]);
                }
            }
            $run->update([
                'status' => 'failed',
                'disk' => $destinationDisk,
                'file_path' => null,
                'size_bytes' => null,
                'checksum' => null,
                'error_message' => $safeMessage,
                'completed_at' => now(),
                'details' => array_merge($run->details ?? [], [
                    'destination' => $settings->destination,
                    'destination_failure' => $destinationFailure,
                    'partial_cleanup_failure' => $partialCleanupFailed,
                ]),
            ]);
            AuditLog::record($actor, 'backup.failed', $run, [], [
                'identifier' => $run->identifier,
                'type' => $type,
                'status' => 'failed',
            ], ['source' => 'backup-management']);
            $this->notify($run, $destinationFailure ? 'destination_failure' : 'failure', $settings);
        } finally {
            if ($archivePath !== null && is_file($archivePath)) {
                unlink($archivePath);
            }
            $this->removeWorkspace($workspace);
        }

        return $run->refresh();
    }

    /**
     * @return array{deleted: int, retained: int, failures: int, interrupted: int}
     */
    public function cleanup(): array
    {
        $settings = BackupSetting::current();
        $result = ['deleted' => 0, 'retained' => 0, 'failures' => 0, 'interrupted' => 0];
        $result['interrupted'] += $this->recoverInterruptedRestorations();

        $interruptedRuns = BackupRun::query()->where('status', 'running')
            ->where('started_at', '<', now()->subDay())->get();
        foreach ($interruptedRuns as $run) {
            try {
                $this->removeWorkspace(storage_path('app/private/backups/.working/'.$run->identifier));
                if ($run->file_path && $run->disk && Storage::disk($run->disk)->exists($run->file_path)) {
                    if (! Storage::disk($run->disk)->delete($run->file_path)) {
                        throw new BackupException('An interrupted archive could not be removed from its destination.');
                    }
                }
                $run->update([
                    'status' => 'failed',
                    'file_path' => null,
                    'size_bytes' => null,
                    'checksum' => null,
                    'error_message' => 'The backup was interrupted or exceeded the hosting execution limit.',
                    'completed_at' => now(),
                    'details' => array_merge($run->details ?? [], ['interrupted' => true]),
                ]);
                AuditLog::record(null, 'backup.interrupted', $run, [], [
                    'identifier' => $run->identifier,
                    'type' => $run->type,
                ], ['source' => 'backup-cleanup']);
                $result['interrupted']++;
            } catch (Throwable) {
                Log::warning('An interrupted backup could not be recovered.', [
                    'backup_identifier' => $run->identifier,
                ]);
                $run->update([
                    'details' => array_merge($run->details ?? [], [
                        'recovery_error' => 'The interrupted backup could not be fully cleaned up.',
                    ]),
                ]);
                $result['failures']++;
            }
        }

        foreach (['database', 'storage'] as $type) {
            $lock = Cache::lock('backup-management:retention:'.$type, 86400);
            if (! $lock->get()) {
                Log::warning('Backup retention cleanup skipped because another retention operation is active.', [
                    'type' => $type,
                ]);
                $result['failures']++;

                continue;
            }

            try {
                $runs = BackupRun::query()->where('type', $type)->where('status', 'succeeded')
                    ->whereNotNull('file_path')->orderByDesc('completed_at')->get();
                $validRuns = $runs->filter(fn (BackupRun $run): bool => $this->storedFileExists($run))->values();
                $validRunIds = $validRuns->modelKeys();
                $remainingValidRuns = $validRuns->count();

                foreach ($runs as $index => $run) {
                    $withinRetentionPeriod = $run->completed_at?->greaterThanOrEqualTo(now()->subDays($settings->retention_days)) ?? false;
                    $withinRetentionCount = $index < $settings->retention_count;
                    if ($withinRetentionPeriod || $withinRetentionCount || $remainingValidRuns <= 1) {
                        $result['retained']++;

                        continue;
                    }

                    try {
                        if (! Storage::disk($run->disk)->delete($run->file_path)) {
                            throw new BackupException('The expired backup could not be removed from its configured destination.');
                        }
                        $run->update(['status' => 'expired']);
                        AuditLog::record(null, 'backup.cleanup.deleted', $run, [], [
                            'identifier' => $run->identifier,
                            'type' => $type,
                        ], ['source' => 'backup-cleanup']);
                        $result['deleted']++;
                        if (in_array($run->getKey(), $validRunIds, true)) {
                            $remainingValidRuns--;
                        }
                    } catch (Throwable) {
                        Log::warning('Backup retention cleanup failed.', ['backup_identifier' => $run->identifier]);
                        $run->update([
                            'details' => array_merge($run->details ?? [], [
                                'cleanup_error' => 'The expired backup could not be removed from its configured destination.',
                            ]),
                        ]);
                        AuditLog::record(null, 'backup.cleanup.failed', $run, [], [
                            'identifier' => $run->identifier,
                            'type' => $type,
                        ], ['source' => 'backup-cleanup']);
                        $result['failures']++;
                        $this->notify($run, 'cleanup_failure', $settings);
                    }
                }
            } finally {
                $lock->release();
            }
        }

        return $result;
    }

    public function delete(BackupRun $run, User $actor): void
    {
        $lock = Cache::lock('backup-management:retention:'.$run->type, 86400);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['backup' => 'Another retention operation is active. Try again shortly.']);
        }

        try {
            $this->deleteWithRetentionLock($run, $actor);
        } finally {
            $lock->release();
        }
    }

    private function deleteWithRetentionLock(BackupRun $run, User $actor): void
    {
        if ($run->status !== 'succeeded' || ! $run->file_path || ! $run->disk) {
            throw ValidationException::withMessages(['backup' => 'Only successfully stored backup archives can be deleted.']);
        }

        $validBackups = BackupRun::query()->where('type', $run->type)->where('status', 'succeeded')
            ->whereNotNull('file_path')->get()
            ->filter(fn (BackupRun $backup): bool => $this->storedFileExists($backup));
        if (! $validBackups->contains('id', $run->id)) {
            throw ValidationException::withMessages(['backup' => 'This archive is no longer available at its configured destination.']);
        }
        if ($validBackups->count() <= 1) {
            throw ValidationException::withMessages(['backup' => 'The only available backup of this type cannot be deleted.']);
        }

        try {
            $deleted = Storage::disk($run->disk)->delete($run->file_path);
        } catch (Throwable $exception) {
            Log::warning('Backup archive deletion failed.', [
                'backup_identifier' => $run->identifier,
                'exception' => get_class($exception),
            ]);
            throw ValidationException::withMessages(['backup' => 'The archive could not be removed from its configured destination.']);
        }
        if (! $deleted) {
            throw ValidationException::withMessages(['backup' => 'The archive could not be removed from its configured destination.']);
        }
        AuditLog::record($actor, 'backup.deleted', $run, [
            'status' => $run->status,
            'file_path' => $run->file_path,
        ], ['status' => 'deleted'], ['source' => 'backup-management']);
        $run->update(['status' => 'deleted', 'file_path' => null, 'size_bytes' => null, 'checksum' => null]);
    }

    public function download(BackupRun $run): void
    {
        try {
            $available = in_array($run->disk, ['backup_local', 'backup_s3'], true)
                && $run->file_path === $run->identifier.'.zip'
                && Storage::disk($run->disk)->exists($run->file_path);
        } catch (Throwable) {
            $available = false;
        }
        if ($run->status !== 'succeeded' || ! $available) {
            throw ValidationException::withMessages(['backup' => 'This backup archive is not available for download.']);
        }

    }

    public function downloadName(BackupRun $run): string
    {
        return $run->identifier.'.zip';
    }

    /**
     * @return array{integrity: array<string, mixed>, manifest: array<string, mixed>}
     */
    public function inspectRestore(BackupRun $run): array
    {
        $workspace = $this->restoreWorkspace($run);
        try {
            $archivePath = $this->stageVerifiedArchive($run, $workspace);
            try {
                $integrity = $this->restorer->inspect($run, $archivePath);
            } catch (BackupException $exception) {
                throw ValidationException::withMessages(['backup' => $exception->getMessage()]);
            }

            return [
                'integrity' => $integrity,
                'manifest' => [
                    'identifier' => $run->identifier,
                    'type' => $integrity['type'],
                    'database_driver' => $integrity['database_driver'],
                    'encrypted' => $integrity['encrypted'],
                    'file_count' => $integrity['file_count'],
                    'size_bytes' => $run->size_bytes,
                    'checksum' => $run->checksum,
                ],
            ];
        } finally {
            $this->removeWorkspace($workspace);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function restore(BackupRun $run, User $actor, string $confirmation): array
    {
        if ($confirmation !== 'RESTORE '.$run->identifier) {
            throw ValidationException::withMessages([
                'confirmation' => 'Type RESTORE followed by the backup identifier to confirm this destructive operation.',
            ]);
        }
        if ($run->status !== 'succeeded' || ! in_array($run->type, ['database', 'storage'], true)) {
            throw ValidationException::withMessages(['backup' => 'Only successfully stored database or storage archives can be restored.']);
        }
        if ($run->type === 'storage' && ! $this->storageRestoreAvailable()) {
            throw ValidationException::withMessages([
                'restore' => 'Storage restoration is unavailable because ZipArchive, a protected workspace, or a configured upload destination is not ready.',
            ]);
        }
        if ($run->type === 'database'
            && (! class_exists(\ZipArchive::class)
                || ! ($this->databaseExporter->capability()['restore_available'] ?? false)
                || ! $this->backupWorkspaceAvailable()
                || ! $this->destinationStatus(BackupSetting::current())['available'])) {
            throw ValidationException::withMessages([
                'restore' => 'Database restoration is unavailable because a required ZIP, workspace, or database restore capability is missing.',
            ]);
        }

        $lock = Cache::store('file')->lock('backup-management:execution', 86400);
        if (! $lock->get()) {
            throw ValidationException::withMessages(['restore' => 'Another backup or restoration is already running. Try again after it completes.']);
        }

        $workspace = '';
        $preserveWorkspace = false;
        try {
            $workspace = $this->restoreWorkspace($run);
            $archivePath = $this->stageVerifiedArchive($run, $workspace);
            try {
                $this->restorer->inspect($run, $archivePath);
            } catch (BackupException $exception) {
                throw ValidationException::withMessages(['backup' => $exception->getMessage()]);
            }
            $safetyBackup = null;
            if ($run->type === 'database') {
                $safetyBackup = $this->runOne('database', $actor, BackupSetting::current());
                if ($safetyBackup->status !== 'succeeded') {
                    throw ValidationException::withMessages([
                        'restore' => 'The current database safety backup failed. The selected backup was not restored.',
                    ]);
                }
            }

            AuditLog::record($actor, 'backup.restoration.started', $run, [], [
                'identifier' => $run->identifier,
                'type' => $run->type,
                'safety_backup_identifier' => $safetyBackup?->identifier,
            ], ['source' => 'backup-management']);
            try {
                $this->persistRestoreState($workspace, $run, $safetyBackup, $actor);
            } catch (BackupException $exception) {
                throw ValidationException::withMessages(['restore' => $exception->getMessage()]);
            }

            try {
                $result = $this->restorer->restore($run, $archivePath, $workspace);
                if ($safetyBackup !== null) {
                    $attributes = $safetyBackup->getAttributes();
                    unset($attributes['id']);
                    BackupRun::query()->updateOrCreate(
                        ['identifier' => $safetyBackup->identifier],
                        $attributes,
                    );
                    AuditLog::record($actor, 'backup.safety_created', null, [], [
                        'identifier' => $safetyBackup->identifier,
                        'type' => 'database',
                    ], ['source' => 'backup-restoration']);
                }
                AuditLog::record($actor, 'backup.restoration.succeeded', $run, [], [
                    'identifier' => $run->identifier,
                    'type' => $run->type,
                    'restored_files' => $result['restored_files'],
                    'database_driver' => $result['database_driver'],
                    'safety_backup_identifier' => $safetyBackup?->identifier,
                ], ['source' => 'backup-management']);

                return [
                    'status' => 'succeeded',
                    'identifier' => $run->identifier,
                    'type' => $run->type,
                    'restored_files' => $result['restored_files'],
                    'database_driver' => $result['database_driver'],
                    'safety_backup_identifier' => $safetyBackup?->identifier,
                ];
            } catch (Throwable $exception) {
                $failureMessage = $exception->getMessage();
                if ($safetyBackup !== null) {
                    try {
                        $safetyArchive = $this->stageVerifiedArchive($safetyBackup, $workspace);
                        $this->restorer->restore($safetyBackup, $safetyArchive, $workspace);
                        $attributes = $safetyBackup->getAttributes();
                        unset($attributes['id']);
                        BackupRun::query()->updateOrCreate(
                            ['identifier' => $safetyBackup->identifier],
                            $attributes,
                        );
                        AuditLog::record($actor, 'backup.restoration.rolled_back', $run, [], [
                            'identifier' => $run->identifier,
                            'type' => $run->type,
                            'safety_backup_identifier' => $safetyBackup->identifier,
                        ], ['source' => 'backup-management']);
                    } catch (Throwable $rollbackException) {
                        $preserveWorkspace = true;
                        $failureMessage .= ' Safety backup restoration also failed: '.$rollbackException->getMessage();
                        Log::error('Database restore rollback failed; the safety archive was retained for recovery.', [
                            'backup_identifier' => $run->identifier,
                            'safety_backup_identifier' => $safetyBackup->identifier,
                            'exception' => get_class($rollbackException),
                            'message' => $rollbackException->getMessage(),
                        ]);
                    }
                }
                Log::warning('Backup restoration failed.', [
                    'backup_identifier' => $run->identifier,
                    'exception' => get_class($exception),
                    'message' => $failureMessage,
                ]);
                AuditLog::record($actor, 'backup.restoration.failed', $run, [], [
                    'identifier' => $run->identifier,
                    'type' => $run->type,
                    'error' => $failureMessage,
                    'safety_backup_identifier' => $safetyBackup?->identifier,
                    'rollback_failed' => $preserveWorkspace,
                ], ['source' => 'backup-management']);

                throw ValidationException::withMessages(['restore' => $failureMessage]);
            }
        } finally {
            if ($workspace !== '' && ! $preserveWorkspace) {
                $this->removeWorkspace($workspace);
            }
            $lock->release();
        }
    }

    public function nextScheduledAt(
        ?BackupSetting $settings = null,
        ?CarbonImmutable $now = null,
    ): ?CarbonImmutable {
        $settings ??= BackupSetting::current();
        if (! $settings->enabled || ! $settings->automated_enabled || $this->enabledTypes($settings) === []) {
            return null;
        }

        $now ??= CarbonImmutable::now(config('app.timezone'));
        if (in_array($settings->frequency, ['hours', 'days', 'weeks'], true)) {
            $anchor = $settings->schedule_anchor_at
                ? CarbonImmutable::instance($settings->schedule_anchor_at)
                : $this->scheduleAnchor($settings, $now);
            if ($anchor === null) {
                return null;
            }

            $stepSeconds = match ($settings->frequency) {
                'hours' => $settings->interval * 3600,
                'days' => $settings->interval * 86400,
                'weeks' => $settings->interval * 7 * 86400,
            };
            if ($anchor > $now) {
                return $anchor;
            }

            $elapsedSeconds = $now->getTimestamp() - $anchor->getTimestamp();

            return $anchor->addSeconds((intdiv($elapsedSeconds, $stepSeconds) + 1) * $stepSeconds);
        }

        $minute = (int) substr($settings->execution_time, 3, 2);

        for ($offset = 0; $offset <= 366; $offset++) {
            $date = $now->startOfDay()->addDays($offset);
            if (! $this->dateMatchesSchedule($date, $settings)) {
                continue;
            }

            $candidate = $date->setTime(
                (int) substr($settings->execution_time, 0, 2),
                $minute,
            );
            if ($candidate > $now) {
                return $candidate;
            }
        }

        return null;
    }

    public function isDue(?BackupSetting $settings = null, ?CarbonImmutable $now = null): bool
    {
        $settings ??= BackupSetting::current();
        $now ??= CarbonImmutable::now(config('app.timezone'));
        if (! $settings->enabled || ! $settings->automated_enabled || $this->enabledTypes($settings) === []) {
            return false;
        }

        $scheduledAt = $this->latestScheduledAt($settings, $now);
        if ($scheduledAt === null) {
            return false;
        }

        return ! $settings->last_scheduled_at
            || $scheduledAt->greaterThan(CarbonImmutable::instance($settings->last_scheduled_at));
    }

    private function latestScheduledAt(BackupSetting $settings, CarbonImmutable $now): ?CarbonImmutable
    {
        if (in_array($settings->frequency, ['hours', 'days', 'weeks'], true)) {
            $anchor = $settings->schedule_anchor_at
                ? CarbonImmutable::instance($settings->schedule_anchor_at)
                : $this->scheduleAnchor($settings, $now);
            if ($anchor === null || $anchor > $now) {
                return null;
            }

            $stepSeconds = match ($settings->frequency) {
                'hours' => $settings->interval * 3600,
                'days' => $settings->interval * 86400,
                'weeks' => $settings->interval * 7 * 86400,
            };
            $elapsedSeconds = $now->getTimestamp() - $anchor->getTimestamp();

            return $anchor->addSeconds(intdiv($elapsedSeconds, $stepSeconds) * $stepSeconds);
        }

        $anchor = $settings->schedule_anchor_at
            ? CarbonImmutable::instance($settings->schedule_anchor_at)
            : null;
        $hour = (int) substr($settings->execution_time, 0, 2);
        $minute = (int) substr($settings->execution_time, 3, 2);
        for ($offset = 0; $offset <= 3660; $offset++) {
            $date = $now->startOfDay()->subDays($offset);
            if (! $this->dateMatchesSchedule($date, $settings)) {
                continue;
            }

            $candidate = $date->setTime($hour, $minute);
            if ($candidate <= $now && ($anchor === null || $candidate >= $anchor)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function settingsPayload(BackupSetting $settings): array
    {
        return [
            'enabled' => $settings->enabled,
            'automated_enabled' => $settings->automated_enabled,
            'database_enabled' => $settings->database_enabled,
            'storage_enabled' => $settings->storage_enabled,
            'frequency' => $settings->frequency,
            'interval' => $settings->interval,
            'weekday' => $settings->weekday,
            'execution_time' => substr($settings->execution_time, 0, 5),
            'retention_days' => $settings->retention_days,
            'retention_count' => $settings->retention_count,
            'destination' => $settings->destination,
            'encryption_enabled' => $settings->encryption_enabled,
            'notifications' => $settings->notifications ?? [],
            'notification_email' => $settings->notification_email,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function runPayload(BackupRun $run): array
    {
        return [
            'id' => $run->id,
            'identifier' => $run->identifier,
            'type' => $run->type,
            'status' => $run->status,
            'created_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'intended_scheduled_at' => $run->details['intended_scheduled_at'] ?? null,
            'actual_execution_at' => $run->details['actual_execution_at'] ?? $run->started_at?->toIso8601String(),
            'size_bytes' => $run->size_bytes,
            'destination' => $run->details['destination'] ?? ($run->disk === 'backup_s3' ? 's3' : 'local'),
            'disk' => $run->disk,
            'encrypted' => $run->encrypted,
            'checksum' => $run->checksum,
            'details' => $run->details ?? [],
            'error_message' => $run->error_message,
            'created_by' => $run->creator?->email,
            'available' => $this->storedFileExists($run),
        ];
    }

    /**
     * @return array{configured: bool, available: bool, message: string}
     */
    private function destinationStatus(BackupSetting $settings): array
    {
        if ($settings->destination === 'local') {
            $path = config('filesystems.disks.backup_local.root');
            $available = is_dir($path) ? is_writable($path) : is_writable(dirname($path));

            return [
                'configured' => true,
                'available' => $available,
                'message' => $available ? 'Local backup storage is writable.' : 'Local backup storage is not writable.',
            ];
        }

        if (! $this->s3Configured()) {
            return [
                'configured' => false,
                'available' => false,
                'message' => 'Configure the BACKUP_S3_* environment variables and PHP S3 adapter.',
            ];
        }

        $probe = '.health-check/'.str()->uuid();
        try {
            $disk = Storage::disk('backup_s3');
            if (! $disk->put($probe, 'backup destination health check') || ! $disk->delete($probe)) {
                throw new BackupException('Remote backup storage health check did not complete successfully.');
            }

            return ['configured' => true, 'available' => true, 'message' => 'Remote backup storage is reachable.'];
        } catch (Throwable) {
            Log::warning('Backup destination health check failed.');

            return ['configured' => true, 'available' => false, 'message' => 'Remote backup storage is not reachable with the configured settings.'];
        }
    }

    private function s3Configured(): bool
    {
        $s3 = config('backups.s3');
        $endpoint = is_array($s3) ? ($s3['endpoint'] ?? null) : null;
        $secureEndpoint = ! filled($endpoint)
            || strtolower((string) parse_url($endpoint, PHP_URL_SCHEME)) === 'https'
            || app()->environment('local', 'testing');

        return class_exists(AwsS3V3Adapter::class)
            && is_array($s3)
            && $secureEndpoint
            && filled($s3['key'] ?? null)
            && filled($s3['secret'] ?? null)
            && filled($s3['region'] ?? null)
            && filled($s3['bucket'] ?? null);
    }

    private function storedFileExists(BackupRun $run): bool
    {
        if (! in_array($run->disk, ['backup_local', 'backup_s3'], true)
            || $run->file_path !== $run->identifier.'.zip') {
            return false;
        }

        try {
            return Storage::disk($run->disk)->exists($run->file_path);
        } catch (Throwable) {
            return false;
        }
    }

    private function storedChecksumMatches(FilesystemAdapter $disk, string $path, string $expectedChecksum): bool
    {
        $stream = $disk->readStream($path);
        if (! is_resource($stream)) {
            return false;
        }

        $context = hash_init('sha256');
        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 1024 * 1024);
                if ($chunk === false) {
                    return false;
                }
                hash_update($context, $chunk);
            }
        } finally {
            fclose($stream);
        }

        return hash_equals($expectedChecksum, hash_final($context));
    }

    /**
     * @return list<string>
     */
    private function enabledTypes(BackupSetting $settings): array
    {
        return array_values(array_filter(['database', 'storage'], fn (string $type): bool => $this->typeEnabled($settings, $type)));
    }

    private function typeEnabled(BackupSetting $settings, string $type): bool
    {
        return $type === 'database' ? $settings->database_enabled : $settings->storage_enabled;
    }

    private function dateMatchesSchedule(CarbonImmutable $date, BackupSetting $settings): bool
    {
        return match ($settings->frequency) {
            'daily' => true,
            'weekly' => $date->dayOfWeekIso === ($settings->weekday ?: 1),
            'monthly' => $date->day === 1,
            default => false,
        };
    }

    private function scheduleAnchor(BackupSetting $settings, CarbonImmutable $now): ?CarbonImmutable
    {
        $hour = (int) substr($settings->execution_time, 0, 2);
        $minute = (int) substr($settings->execution_time, 3, 2);
        $candidate = $now->setTime($hour, $minute);

        if (in_array($settings->frequency, ['daily', 'weekly', 'monthly'], true)) {
            for ($offset = 0; $offset <= 366; $offset++) {
                $date = $now->startOfDay()->addDays($offset);
                if (! $this->dateMatchesSchedule($date, $settings)) {
                    continue;
                }
                $candidate = $date->setTime($hour, $minute);
                if ($candidate > $now) {
                    return $candidate;
                }
            }

            return null;
        }

        if (! in_array($settings->frequency, ['hours', 'days', 'weeks'], true)) {
            return null;
        }

        if ($settings->frequency === 'hours') {
            if ($candidate > $now) {
                return $candidate;
            }

            $stepSeconds = $settings->interval * 3600;
            $elapsedSeconds = $now->getTimestamp() - $candidate->getTimestamp();

            return $candidate->addSeconds((intdiv($elapsedSeconds, $stepSeconds) + 1) * $stepSeconds);
        }

        if ($settings->frequency === 'days') {
            return $candidate > $now ? $candidate : $candidate->addDay();
        }

        $weekdayOffset = (($settings->weekday ?: 1) - $now->dayOfWeekIso + 7) % 7;
        $candidate = $now->startOfDay()->addDays($weekdayOffset)->setTime($hour, $minute);

        return $candidate > $now ? $candidate : $candidate->addWeek();
    }

    private function notify(BackupRun $run, string $event, BackupSetting $settings): void
    {
        if (! ($settings->notifications[$event] ?? false)) {
            return;
        }

        $recipient = $settings->notification_email
            ?: User::query()->whereIn('account_type', [
                User::ACCOUNT_TYPE_ADMINISTRATOR,
                User::ACCOUNT_TYPE_SUPER_ADMIN,
            ])->where('is_active', true)->whereNotNull('email')->value('email');

        if (! $recipient || in_array(config('mail.default'), ['log', 'array'], true)) {
            $this->appendNotificationStatus($run, 'Notifications are enabled but no deliverable recipient or mail transport is configured.');

            return;
        }

        try {
            Mail::raw(
                "Backup {$run->identifier} ({$run->type}) status: {$run->status}.\n".($run->error_message ?? ''),
                function ($message) use ($recipient, $run, $event): void {
                    $message->to($recipient)->subject('Backup '.$event.': '.$run->identifier);
                },
            );
        } catch (Throwable) {
            Log::warning('Backup notification delivery failed.', ['backup_identifier' => $run->identifier]);
            $this->appendNotificationStatus($run, 'The notification could not be delivered. Check the configured mail transport.');
        }
    }

    private function appendNotificationStatus(BackupRun $run, string $status): void
    {
        $run->update(['details' => array_merge($run->details ?? [], ['notification_status' => $status])]);
    }

    private function restoreWorkspace(BackupRun $run): string
    {
        if (! Str::isUuid($run->identifier)) {
            throw ValidationException::withMessages(['backup' => 'The selected backup identifier is invalid.']);
        }
        $workspace = storage_path('app/private/backups/.working/restore-'.$run->identifier.'-'.str()->uuid());
        if (! is_dir($workspace) && ! mkdir($workspace, 0700, true) && ! is_dir($workspace)) {
            throw ValidationException::withMessages([
                'restore' => 'A protected restoration workspace could not be created.',
            ]);
        }
        if (! @chmod($workspace, 0700)) {
            $this->removeWorkspace($workspace);
            throw ValidationException::withMessages([
                'restore' => 'The protected restoration workspace permissions could not be set.',
            ]);
        }

        return $workspace;
    }

    private function persistRestoreState(
        string $workspace,
        BackupRun $run,
        ?BackupRun $safetyBackup,
        User $actor,
    ): void {
        $state = [
            'version' => 1,
            'status' => 'started',
            'created_at' => now()->toIso8601String(),
            'actor_id' => $actor->id,
            'target' => ['identifier' => $run->identifier, 'type' => $run->type],
            'safety_backup' => $safetyBackup ? [
                'identifier' => $safetyBackup->identifier,
                'type' => $safetyBackup->type,
                'status' => $safetyBackup->status,
                'disk' => $safetyBackup->disk,
                'file_path' => $safetyBackup->file_path,
                'size_bytes' => $safetyBackup->size_bytes,
                'checksum' => $safetyBackup->checksum,
                'encrypted' => $safetyBackup->encrypted,
                'created_by' => $safetyBackup->created_by,
                'details' => $safetyBackup->details,
                'started_at' => $safetyBackup->started_at?->toIso8601String(),
                'completed_at' => $safetyBackup->completed_at?->toIso8601String(),
            ] : null,
        ];
        $path = $workspace.DIRECTORY_SEPARATOR.'restore-state.json';
        if (file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) === false
            || ! @chmod($path, 0600)) {
            throw new BackupException('The protected restoration recovery record could not be written.');
        }
    }

    private function recoverInterruptedRestorations(): int
    {
        $lock = Cache::store('file')->lock('backup-management:execution', 86400);
        if (! $lock->get()) {
            return 0;
        }

        $recovered = 0;
        $workingRoot = storage_path('app/private/backups/.working');
        try {
            if (! is_dir($workingRoot)) {
                return 0;
            }
            $restoreDirectories = glob($workingRoot.DIRECTORY_SEPARATOR.'restore-*', GLOB_ONLYDIR) ?: [];
            foreach ($restoreDirectories as $restoreDirectory) {
                if (! is_dir($restoreDirectory) || is_link($restoreDirectory)
                    || filemtime($restoreDirectory) > now()->subHour()->getTimestamp()) {
                    continue;
                }

                $statePath = $restoreDirectory.DIRECTORY_SEPARATOR.'restore-state.json';
                $stateContents = is_file($statePath) ? file_get_contents($statePath) : false;
                if (! is_string($stateContents)) {
                    continue;
                }
                try {
                    $state = json_decode($stateContents, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $exception) {
                    Log::warning('An interrupted restoration recovery record is invalid.', [
                        'workspace' => basename($restoreDirectory),
                        'message' => $exception->getMessage(),
                    ]);
                    continue;
                }
                if (! is_array($state) || ($state['version'] ?? null) !== 1 || ($state['status'] ?? null) !== 'started') {
                    continue;
                }

                $actor = isset($state['actor_id']) ? User::query()->find($state['actor_id']) : null;
                $targetIdentifier = (string) ($state['target']['identifier'] ?? '');
                $targetType = (string) ($state['target']['type'] ?? 'unknown');
                $safety = $state['safety_backup'] ?? null;
                try {
                    if (is_array($safety)) {
                        $safetyRun = new BackupRun($safety);
                        $archivePath = $this->stageVerifiedArchive($safetyRun, $restoreDirectory);
                        $this->restorer->restore($safetyRun, $archivePath, $restoreDirectory);
                        $safetyAttributes = $safety;
                        BackupRun::query()->updateOrCreate(
                            ['identifier' => $safetyRun->identifier],
                            $safetyAttributes,
                        );
                        AuditLog::record($actor, 'backup.restoration.recovered', null, [], [
                            'identifier' => $targetIdentifier,
                            'type' => $targetType,
                            'safety_backup_identifier' => $safetyRun->identifier,
                        ], ['source' => 'backup-cleanup']);
                        $this->removeWorkspace($restoreDirectory);
                        $recovered++;
                    } else {
                        AuditLog::record($actor, 'backup.restoration.interrupted', null, [], [
                            'identifier' => $targetIdentifier,
                            'type' => $targetType,
                            'recovery_required' => true,
                        ], ['source' => 'backup-cleanup']);
                        $state['status'] = 'interrupted';
                        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
                        $recovered++;
                    }
                } catch (Throwable $exception) {
                    Log::warning('An interrupted restoration could not be automatically recovered.', [
                        'backup_identifier' => $targetIdentifier,
                        'exception' => get_class($exception),
                        'message' => $exception->getMessage(),
                    ]);
                    AuditLog::record($actor, 'backup.restoration.interrupted', null, [], [
                        'identifier' => $targetIdentifier,
                        'type' => $targetType,
                        'recovery_required' => true,
                        'recovery_error' => $exception->getMessage(),
                    ], ['source' => 'backup-cleanup']);
                    $state['status'] = 'recovery_failed';
                    file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
                    $recovered++;
                }
            }
        } finally {
            $lock->release();
        }

        return $recovered;
    }

    private function stageVerifiedArchive(BackupRun $run, string $workspace): string
    {
        if ($run->status !== 'succeeded'
            || ! in_array($run->disk, ['backup_local', 'backup_s3'], true)
            || $run->file_path !== $run->identifier.'.zip'
            || ! is_string($run->checksum) || ! preg_match('/^[a-f0-9]{64}$/i', $run->checksum)) {
            throw ValidationException::withMessages(['backup' => 'The selected backup is incomplete or has no verifiable checksum.']);
        }

        $disk = Storage::disk($run->disk);
        $input = $disk->readStream($run->file_path);
        if (! is_resource($input)) {
            throw ValidationException::withMessages(['backup' => 'The selected backup archive is unavailable.']);
        }
        $archivePath = $workspace.DIRECTORY_SEPARATOR.'archive-'.hash('sha256', $run->identifier).'.zip';
        $output = fopen($archivePath, 'xb');
        if (! is_resource($output)) {
            fclose($input);
            throw ValidationException::withMessages(['backup' => 'The selected backup archive could not be staged securely.']);
        }

        try {
            if (stream_copy_to_stream($input, $output) === false || ! fflush($output)) {
                throw ValidationException::withMessages(['backup' => 'The selected backup archive could not be staged completely.']);
            }
        } finally {
            fclose($input);
            fclose($output);
        }
        if (! chmod($archivePath, 0600)) {
            unlink($archivePath);
            throw ValidationException::withMessages([
                'backup' => 'The staged backup archive could not be protected with private file permissions.',
            ]);
        }

        $checksum = hash_file('sha256', $archivePath);
        if (! is_string($checksum) || ! hash_equals(strtolower($run->checksum), strtolower($checksum))) {
            throw ValidationException::withMessages(['backup' => 'The selected backup checksum does not match its stored record.']);
        }

        return $archivePath;
    }

    /**
     * @return array{available: bool, binary: string, message: string}
     */
    private function phpCliCapability(): array
    {
        if (! function_exists('proc_open') || ! is_file(PHP_BINARY)) {
            return [
                'available' => false,
                'binary' => PHP_BINARY,
                'message' => 'PHP CLI could not be probed because process execution is unavailable.',
            ];
        }

        try {
            $process = new Process([PHP_BINARY, '-r', 'echo PHP_SAPI;']);
            $process->setTimeout(5);
            $process->run();
            $available = $process->isSuccessful() && trim($process->getOutput()) === 'cli';

            return [
                'available' => $available,
                'binary' => PHP_BINARY,
                'message' => $available
                    ? 'A PHP CLI binary is available to the web process.'
                    : 'The PHP binary available to the web process is not a CLI runtime.',
            ];
        } catch (Throwable $exception) {
            return [
                'available' => false,
                'binary' => PHP_BINARY,
                'message' => 'PHP CLI probe failed: '.$exception->getMessage(),
            ];
        }
    }

    /**
     * @return list<array{archive_root: string, path: string, available: bool, message: string}>
     */
    private function storageRootCapabilities(): array
    {
        $roots = [];
        foreach (config('backups.storage_roots', []) as $archiveRoot => $relativeRoot) {
            $path = storage_path($relativeRoot);
            $probe = $path;
            $hasSymlink = false;
            while ($probe !== dirname($probe)) {
                if (is_link($probe)) {
                    $hasSymlink = true;
                    break;
                }
                if (file_exists($probe)) {
                    break;
                }
                $probe = dirname($probe);
            }
            $available = ! $hasSymlink && is_dir($probe) && is_writable($probe);
            $roots[] = [
                'archive_root' => $archiveRoot,
                'path' => $path,
                'available' => $available,
                'message' => $available
                    ? 'The configured storage root is writable or can be created.'
                    : 'The configured storage root is unavailable, unwritable, or contains a symbolic link.',
            ];
        }

        return $roots;
    }

    private function storageRestoreAvailable(?array $rootCapabilities = null): bool
    {
        $rootCapabilities ??= $this->storageRootCapabilities();

        return class_exists(\ZipArchive::class)
            && $this->backupWorkspaceAvailable()
            && $rootCapabilities !== []
            && collect($rootCapabilities)->every(fn (array $root): bool => $root['available']);
    }

    private function backupWorkspaceAvailable(): bool
    {
        $workspacePath = storage_path('app/private/backups');

        return is_dir($workspacePath)
            ? is_writable($workspacePath)
            : is_writable(dirname($workspacePath));
    }

    private function removeWorkspace(string $workspace): void
    {
        if (! is_dir($workspace)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($workspace, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($workspace);
    }
}
