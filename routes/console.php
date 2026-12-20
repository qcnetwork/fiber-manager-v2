<?php

use App\Models\ActivityLog;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Drops activity log entries older than ActivityLog::KEEP_MONTHS (needs `php artisan schedule:run` every minute).
Schedule::command('model:prune', ['--model' => [ActivityLog::class]])->daily();

// Database backup: checked every hour, made when the newest is older than BACKUP_INTERVAL_HOURS (default 24),
// so a day the computer was off is caught up as soon as it is on again. See config/backup.php.
Schedule::command('backup:database', ['--if-stale'])->hourly()->withoutOverlapping();

// Customers changed in the Ticketing app (master of name/phone/address). Skipped until TICKETING_API_TOKEN is set.
Schedule::command('ticketing:sinkron', ['--if-configured'])->everyTenMinutes()->withoutOverlapping(30);

// ONU status from the Provolt NMS. Skipped until PROVOLT_API_KEY is set.
Schedule::command('nms:sinkron', ['--if-configured'])->everyTwoMinutes()->withoutOverlapping(10);
