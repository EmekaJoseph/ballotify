<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;

// Housekeeping. Run `php artisan schedule:work` in development, or add one cron
// entry in production: * * * * * cd /path/to/backend && php artisan schedule:run
Schedule::command('sanctum:prune-expired --hours=24')->daily();
Schedule::command('ballotify:purge-voter-contacts')->dailyAt('03:00');
Schedule::command('ballotify:purge-deleted-events')->dailyAt('03:30');
Schedule::command('ballotify:send-reminders')->everyMinute()->withoutOverlapping();
// Organiser accounts: "expires in 3 days" and "has expired" emails. (The lock itself needs no job: it applies the moment the period ends.)
Schedule::command('ballotify:account-expiry')->everyTenMinutes()->withoutOverlapping();

// The platform account log is kept for a year.
Schedule::call(fn () => \App\Models\AccountLog::where('created_at', '<', now()->subYear())->delete())
    ->dailyAt('03:30')
    ->name('prune-account-log');

// Lets the admin health panel tell whether the scheduler is actually running.
Schedule::call(fn () => Cache::forever('ballotify.scheduler_heartbeat', now()->toIso8601String()))
    ->everyMinute()
    ->name('scheduler-heartbeat');
