<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\BackupRun;
use App\Services\Backups\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SuperAdminBackupController extends Controller
{
    public function __construct(private readonly BackupService $backups) {}

    public function index(): JsonResponse
    {
        return response()->json($this->backups->dashboard());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'automated_enabled' => ['required', 'boolean'],
            'database_enabled' => ['required', 'boolean'],
            'storage_enabled' => ['required', 'boolean'],
            'frequency' => ['required', Rule::in(['hours', 'daily', 'days', 'weekly', 'weeks', 'monthly'])],
            'interval' => ['required', 'integer', 'min:1', 'max:365'],
            'weekday' => ['nullable', 'integer', 'between:1,7'],
            'execution_time' => ['required', 'date_format:H:i'],
            'retention_days' => ['required', 'integer', 'between:1,3650'],
            'retention_count' => ['required', 'integer', 'between:1,1000'],
            'destination' => ['required', Rule::in(['local', 's3'])],
            'encryption_enabled' => ['required', 'boolean'],
            'notifications' => ['required', 'array'],
            'notifications.success' => ['required', 'boolean'],
            'notifications.failure' => ['required', 'boolean'],
            'notifications.destination_failure' => ['required', 'boolean'],
            'notifications.cleanup_failure' => ['required', 'boolean'],
            'notification_email' => ['nullable', 'email', 'max:255'],
        ]);

        $frequency = $data['frequency'];
        $interval = (int) $data['interval'];
        $validInterval = match ($frequency) {
            'hours' => $interval >= 2 && $interval <= 24,
            'daily', 'weekly', 'monthly' => $interval === 1,
            'days' => $interval >= 1 && $interval <= 365,
            'weeks' => $interval >= 1 && $interval <= 52,
            default => false,
        };
        if (! $validInterval) {
            throw ValidationException::withMessages([
                'interval' => 'Choose an interval allowed for the selected frequency. Hourly schedules must be at least every 2 hours.',
            ]);
        }
        if ($data['automated_enabled'] && ! $data['database_enabled'] && ! $data['storage_enabled']) {
            throw ValidationException::withMessages([
                'automated_enabled' => 'Enable at least one backup type before turning on automated backups.',
            ]);
        }
        if ($data['automated_enabled'] && ! $data['enabled']) {
            throw ValidationException::withMessages([
                'automated_enabled' => 'Enable the backup system before turning on automated backups.',
            ]);
        }

        if (in_array($frequency, ['weekly', 'weeks'], true) && empty($data['weekday'])) {
            $data['weekday'] = 1;
        }
        if (! in_array($frequency, ['weekly', 'weeks'], true)) {
            $data['weekday'] = null;
        }

        $settings = $this->backups->updateSettings($data, $request->user());

        return response()->json([
            'message' => 'Backup settings saved.',
            'settings' => [
                'enabled' => $settings->enabled,
                'automated_enabled' => $settings->automated_enabled,
                'frequency' => $settings->frequency,
                'interval' => $settings->interval,
                'execution_time' => substr($settings->execution_time, 0, 5),
            ],
        ]);
    }

    public function run(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['database', 'storage', 'full'])],
        ]);
        $runs = $this->backups->runManual($data['type'], $request->user());
        $failed = collect($runs)->contains(fn (BackupRun $run): bool => $run->status !== 'succeeded');

        return response()->json([
            'message' => $failed ? 'One or more backup operations failed.' : 'Backup completed successfully.',
            'runs' => collect($runs)->map(fn (BackupRun $run): array => [
                'identifier' => $run->identifier,
                'type' => $run->type,
                'status' => $run->status,
                'error_message' => $run->error_message,
            ]),
        ], $failed ? 422 : 200);
    }

    public function download(BackupRun $backupRun, Request $request): StreamedResponse
    {
        $this->backups->download($backupRun);
        AuditLog::record($request->user(), 'backup.downloaded', $backupRun, [], [
            'identifier' => $backupRun->identifier,
            'type' => $backupRun->type,
        ], ['source' => 'backup-management']);

        return Storage::disk($backupRun->disk)->download(
            $backupRun->file_path,
            $this->backups->downloadName($backupRun),
            ['Content-Type' => 'application/zip'],
        );
    }

    public function inspect(BackupRun $backupRun): JsonResponse
    {
        return response()->json($this->backups->inspectRestore($backupRun));
    }

    public function restore(BackupRun $backupRun, Request $request): JsonResponse
    {
        $data = $request->validate([
            'confirmation' => ['required', 'string', 'max:255'],
        ]);
        $result = $this->backups->restore($backupRun, $request->user(), $data['confirmation']);

        return response()->json([
            'message' => 'The backup restoration completed successfully.',
            'restoration' => $result,
        ]);
    }

    public function destroy(BackupRun $backupRun, Request $request): JsonResponse
    {
        $data = $request->validate([
            'confirmation' => ['required', 'string', 'max:255'],
        ]);
        if ($data['confirmation'] !== 'DELETE '.$backupRun->identifier) {
            throw ValidationException::withMessages([
                'confirmation' => 'Type DELETE followed by the backup identifier to confirm this destructive operation.',
            ]);
        }
        $this->backups->delete($backupRun, $request->user());

        return response()->json(['message' => 'Backup archive deleted.']);
    }
}
