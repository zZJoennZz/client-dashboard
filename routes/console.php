<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('addons:expire-quotes')->hourly();
Schedule::command('backups:run-scheduled')->everyMinute()->withoutOverlapping();
Schedule::command('backups:cleanup')->daily()->withoutOverlapping();
