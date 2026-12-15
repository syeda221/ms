<?php

namespace App\Services;

use App\Models\BackupLog;
use App\Models\CloudBackupConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use ZipArchive;

class DatabaseRestoreService
{
    public function __construct(
        protected DatabaseBackupService $backupService,
        protected GoogleDriveBackupService $driveService
    ) {
    }

    /**
     * Restore database from a local ZIP archive (or downloaded Drive archive),
     * taking a pre-restore safety snapshot and preserving the active OAuth connection.
     */
    public function restoreFromZip(string $zipPath, ?string $pin = null): array
    {
        @set_time_limit(0);

        if (! file_exists($zipPath)) {
            throw new \RuntimeException("Backup file not found: {$zipPath}");
        }

        $extractDir = storage_path('app/backups/restore_tmp_' . uniqid());
        File::makeDirectory($extractDir, 0755, true);

        try {
            $zip = new ZipArchive();
            if ($zip->open($zipPath) !== true) {
                throw new \RuntimeException('Invalid or corrupted backup ZIP file.');
            }

            if (! empty($pin)) {
                $zip->setPassword($pin);
            }

            if (! $zip->extractTo($extractDir)) {
                $zip->close();
                throw new \RuntimeException('Failed to extract backup. Check your Backup PIN if encrypted.');
            }
            $zip->close();

            $sqlPath = $extractDir . DIRECTORY_SEPARATOR . 'database.sql';
            $manifestPath = $extractDir . DIRECTORY_SEPARATOR . 'manifest.json';

            if (! file_exists($sqlPath)) {
                throw new \RuntimeException('Backup archive is missing database.sql.');
            }

            $manifest = file_exists($manifestPath)
                ? (json_decode((string) file_get_contents($manifestPath), true) ?: [])
                : [];

            if (! empty($manifest['sql_sha256'])) {
                $actual = hash_file('sha256', $sqlPath);
                if (! hash_equals((string) $manifest['sql_sha256'], $actual)) {
                    throw new \RuntimeException('Backup checksum verification failed (file may be corrupted).');
                }
            }

            // 1. Pre-restore safety snapshot
            $safetyLog = $this->backupService->createBackup('pre_restore');

            // 2. Preserve current active Google Drive connection so restoring an older DB doesn't break OAuth
            $activeConnectionData = DB::getSchemaBuilder()->hasTable('cloud_backup_connections')
                ? CloudBackupConnection::where('provider', 'google_drive')->where('is_active', true)->first()?->getAttributes()
                : null;

            // 3. Import SQL
            $this->importSqlFile($sqlPath);

            // 4. Restore uploads if included
            $uploadsSrc = $extractDir . DIRECTORY_SEPARATOR . 'uploads';
            if (File::exists($uploadsSrc)) {
                File::copyDirectory($uploadsSrc, public_path('uploads'));
            }

            // 5. Run any pending migrations if app code is newer than the restored backup
            Artisan::call('migrate', ['--force' => true]);

            // 6. Re-apply preserved Google Drive connection
            if ($activeConnectionData) {
                unset($activeConnectionData['id']);
                CloudBackupConnection::where('provider', 'google_drive')->update(['is_active' => false]);
                CloudBackupConnection::updateOrCreate(
                    [
                        'provider' => $activeConnectionData['provider'],
                        'google_sub' => $activeConnectionData['google_sub'],
                    ],
                    $activeConnectionData
                );
            }

            // 7. Record restore log
            BackupLog::create([
                'connection_id' => CloudBackupConnection::where('is_active', true)->value('id'),
                'file_name' => basename($zipPath),
                'backup_type' => 'manual',
                'storage_location' => 'local_only',
                'file_size_bytes' => (int) filesize($zipPath),
                'sha256_checksum' => hash_file('sha256', $zipPath),
                'tables_count' => (int) ($manifest['tables_count'] ?? 0),
                'sales_count' => (int) ($manifest['sales_count'] ?? 0),
                'customers_count' => (int) ($manifest['customers_count'] ?? 0),
                'status' => 'restored',
                'created_by' => auth()->id(),
            ]);

            Artisan::call('view:clear');
            Artisan::call('cache:clear');

            return [
                'safety_backup' => $safetyLog->file_name,
                'manifest' => $manifest,
            ];
        } finally {
            File::deleteDirectory($extractDir);
        }
    }

    public function restoreFromDrive(CloudBackupConnection $connection, string $driveFileId, ?string $pin = null): array
    {
        $tmpZip = storage_path('app/backups/drive_download_' . uniqid() . '.zip');
        try {
            $this->driveService->downloadBackup($connection, $driveFileId, $tmpZip);

            return $this->restoreFromZip($tmpZip, $pin);
        } finally {
            @unlink($tmpZip);
        }
    }

    protected function importSqlFile(string $sqlPath): void
    {
        $connName = config('database.default');
        $cfg = config("database.connections.{$connName}");
        $mysqlBin = $this->findMysqlBinary();

        if (($cfg['driver'] ?? '') === 'mysql' && $mysqlBin !== null) {
            // Release active PHP DB connection so mysql CLI never waits on metadata locks
            DB::disconnect($connName);

            $host = escapeshellarg((string) ($cfg['host'] ?? '127.0.0.1'));
            $port = (int) ($cfg['port'] ?? 3306);
            $user = escapeshellarg((string) ($cfg['username'] ?? 'root'));
            $pass = (string) ($cfg['password'] ?? '');
            $db = escapeshellarg((string) ($cfg['database'] ?? ''));
            $passArg = $pass !== '' ? ('--password=' . escapeshellarg($pass)) : '';

            $cmd = sprintf(
                '%s --host=%s --port=%d --user=%s %s %s --init-command="SET autocommit=0;SET unique_checks=0;SET foreign_key_checks=0;" < %s 2>&1',
                escapeshellarg($mysqlBin),
                $host,
                $port,
                $user,
                $passArg,
                $db,
                escapeshellarg($sqlPath)
            );
            exec($cmd, $out, $code);
            DB::reconnect($connName);
            if ($code === 0) {
                return;
            }
        }

        $pdo = DB::connection()->getPdo();
        $pdo->exec('SET FOREIGN_KEY_CHECKS=0;');

        $handle = fopen($sqlPath, 'rb');
        if (! $handle) {
            throw new \RuntimeException("Unable to read {$sqlPath}");
        }

        $buffer = '';
        $inComment = false;
        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '--')) {
                continue;
            }
            if ($inComment) {
                if (str_contains($trimmed, '*/')) {
                    $inComment = false;
                }
                continue;
            }
            if (str_starts_with($trimmed, '/*') && ! str_starts_with($trimmed, '/*!')) {
                if (! str_contains($trimmed, '*/')) {
                    $inComment = true;
                }
                continue;
            }

            $buffer .= $line;
            if (str_ends_with($trimmed, ';')) {
                $pdo->exec($buffer);
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $pdo->exec($buffer);
        }

        fclose($handle);
        $pdo->exec('SET FOREIGN_KEY_CHECKS=1;');
    }

    protected function findMysqlBinary(): ?string
    {
        $candidates = array_filter([
            env('MYSQL_PATH'),
            'C:\\xampp\\mysql\\bin\\mysql.exe',
            'D:\\xampp\\mysql\\bin\\mysql.exe',
            '/usr/bin/mysql',
            '/usr/local/bin/mysql',
        ]);

        foreach ($candidates as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }
}
