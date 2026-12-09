<?php

namespace App\Console\Commands;

use App\Services\QuoteService;
use Illuminate\Console\Command;

class ExpireMemberAddonQuotes extends Command
{
    protected $signature = 'addons:expire-quotes';

    protected $description = 'Expire member add-on quotes past their expiration time';

    public function handle(QuoteService $quotes): int
    {
        $count = $quotes->expireQuotes();
        $this->info("Expired {$count} add-on quote(s).");

        return self::SUCCESS;
    }
}
