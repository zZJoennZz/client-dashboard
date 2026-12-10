<?php

namespace App\Console\Commands;

use App\Models\BackupRun;
use App\Services\Backups\BackupService;
use Illuminate\Console\Command;

class RunScheduledBackups extends Command
{
    protected $signature = 'backups:run-scheduled';

    protected $description = 'Run due automated database and storage backups.';

    public function handle(BackupService $backups): int
    {
        $runs = $backups->runScheduled();
        if ($runs === []) {
            $this->info('No scheduled backup started (not due or another backup is running).');

            return self::SUCCESS;
        }

        foreach ($runs as $run) {
            $this->line($run->type.': '.$run->status.' ('.$run->identifier.')');
        }

        return collect($runs)->contains(fn (BackupRun $run): bool => $run->status !== 'succeeded')
            ? self::FAILURE
            : self::SUCCESS;
    }
}
