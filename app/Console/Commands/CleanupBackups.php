<?php

namespace App\Console\Commands;

use App\Services\Backups\BackupService;
use Illuminate\Console\Command;

class CleanupBackups extends Command
{
    protected $signature = 'backups:cleanup';

    protected $description = 'Remove expired database and storage backup archives.';

    public function handle(BackupService $backups): int
    {
        $result = $backups->cleanup();
        $this->info("Deleted {$result['deleted']} expired backup(s); retained {$result['retained']}; recovered or flagged {$result['interrupted']} interrupted operation(s).");

        if ($result['failures'] > 0) {
            $this->error("{$result['failures']} backup archive(s) could not be removed.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
