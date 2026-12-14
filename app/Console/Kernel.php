<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Pull attendance from biometric devices hourly
        // Pull attendance from biometric devices hourly
        $schedule->command('attendance:sync-from-device')->hourly();

        // Mark absent employees automatically every night at 11:00 PM
        $schedule->command('attendance:mark-absent')->dailyAt('23:00');

        // Sync device time daily to prevent drift
        $schedule->command('device:sync-time')->dailyAt('04:00');

        // Generate monthly payrolls on the 25th of every month
        $schedule->command('payroll:generate-monthly')->monthlyOn(25, '00:00');

        // Check for overdue customer debts daily at 9 AM
        $schedule->command('debt:check')->dailyAt('09:00');

        // Check for overdue sales invoices daily at 8 AM
        $schedule->command('sales:check-overdue')->dailyAt('08:00');

        // Upload any pending offline/local backups to Google Drive every 15 minutes
        $schedule->command('backup:sync-pending')->everyFifteenMinutes()->withoutOverlapping();

        // Automated daily full database backup to Google Drive at 11:30 PM
        $schedule->command('backup:run --drive --type=scheduled')->dailyAt('23:30')->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
