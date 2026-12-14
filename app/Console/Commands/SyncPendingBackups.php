<?php

namespace App\Console\Commands;

use App\Models\BackupLog;
use App\Models\CloudBackupConnection;
use App\Services\GoogleDriveBackupService;
use Illuminate\Console\Command;

class SyncPendingBackups extends Command
{
    protected $signature = 'backup:sync-pending';

    protected $description = 'Upload pending offline/local backups to the active Google Drive account';

    public function handle(GoogleDriveBackupService $driveService): int
    {
        $connection = CloudBackupConnection::where('provider', 'google_drive')
            ->where('is_active', true)
            ->first();

        if (! $connection) {
            $this->info('No active Google Drive connection.');

            return self::SUCCESS;
        }

        $pending = BackupLog::whereIn('status', ['created_local', 'failed'])
            ->whereNotNull('local_path')
            ->orderBy('id')
            ->get();

        if ($pending->isEmpty()) {
            $this->info('No pending local backups to sync.');

            return self::SUCCESS;
        }

        $uploaded = 0;
        foreach ($pending as $log) {
            if (! file_exists($log->local_path)) {
                continue;
            }
            try {
                $driveService->uploadBackup($log, $connection);
                $uploaded++;
                $this->info("Synced: {$log->file_name}");
            } catch (\Throwable $e) {
                $this->warn("Failed {$log->file_name}: {$e->getMessage()}");
                break; // Stop early if offline
            }
        }

        $this->info("Synced {$uploaded} backup(s) to Google Drive.");

        return self::SUCCESS;
    }
}
