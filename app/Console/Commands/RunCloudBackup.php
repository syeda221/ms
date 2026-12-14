<?php

namespace App\Console\Commands;

use App\Models\CloudBackupConnection;
use App\Services\DatabaseBackupService;
use App\Services\GoogleDriveBackupService;
use Illuminate\Console\Command;

class RunCloudBackup extends Command
{
    protected $signature = 'backup:run
                            {--drive : Also upload the created backup to connected Google Drive}
                            {--type=scheduled : Backup type (manual|scheduled|day_closing)}';

    protected $description = 'Create a local database backup snapshot and optionally upload it to Google Drive';

    public function handle(DatabaseBackupService $backupService, GoogleDriveBackupService $driveService): int
    {
        $connection = CloudBackupConnection::where('provider', 'google_drive')
            ->where('is_active', true)
            ->first();

        $includeUploads = (bool) ($connection?->include_uploads ?? false);
        $log = $backupService->createBackup((string) $this->option('type'), $connection, $includeUploads);
        $this->info("Local backup created: {$log->file_name} (" . number_format($log->file_size_bytes / 1024, 1) . ' KB)');

        if ($this->option('drive') && $connection && $connection->auto_backup_enabled) {
            try {
                $driveService->uploadBackup($log, $connection);
                $this->info("Uploaded to Google Drive ({$connection->google_email}): {$log->drive_file_id}");
            } catch (\Throwable $e) {
                $this->warn('Drive upload deferred (offline or error): ' . $e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
