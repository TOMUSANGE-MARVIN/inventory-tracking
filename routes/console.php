<?php

declare(strict_types=1);

use App\Console\Commands\BackupCommand;
use App\Enums\BackupSchedule;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

// if (settings()->backup_schedule === BackupSchedule::DAILY) {
//     Schedule::command('backup:monitor')->dailyAt('17:00');
//     Schedule::command(BackupCommand::class)->dailyAt('17:00');
// } elseif (settings()->backup_schedule === BackupSchedule::WEEKLY) {
//     Schedule::command('backup:monitor')->weeklyOn(1, '17:00');
//     Schedule::command(BackupCommand::class)->weeklyOn(1, '17:00');
// } elseif (settings()->backup_schedule === BackupSchedule::MONTHLY) {
//     Schedule::command('backup:monitor')->monthlyOn(1, '17:00');
//     Schedule::command(BackupCommand::class)->monthlyOn(1, '17:00');
// }

// The existing system: copy its reference data, and send it the module's postings.
if (config('existing_system.enabled')) {
    // Documents and stock levels every 5 minutes (recent ones only), the rest hourly, everything nightly.
    Schedule::command('existing-system:sync --frequent --recent')->everyFiveMinutes()->withoutOverlapping();
    Schedule::command('existing-system:sync --reference')->hourlyAt(2)->withoutOverlapping();
    Schedule::command('existing-system:sync')->dailyAt(config('existing_system.sync.full_at', '02:30'))->withoutOverlapping();
    Schedule::command('existing-system:send')->everyMinute()->withoutOverlapping();
}

// Low stock (module-only): checked every few minutes as well as right after each stock change,
// and a daily summary of everything still low. Emails go through the queue.
Schedule::command('stock-alerts:check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('stock-alerts:summary')->dailyAt(config('tracking.low_stock.summary_at', '07:00'));
