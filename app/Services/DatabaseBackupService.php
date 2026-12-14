<?php

namespace App\Services;

use App\Models\BackupLog;
use App\Models\CloudBackupConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use ZipArchive;

class DatabaseBackupService
{
    public function getLocalBackupDir(): string
    {
        $dir = storage_path('app/backups/local');
        if (! File::exists($dir)) {
            File::makeDirectory($dir, 0755, true);
        }

        return $dir;
    }

    /**
     * Create a portable, DEFINER-free ZIP backup of the active database (and optionally public/uploads).
     */
    public function createBackup(
        string $type = 'manual',
        ?CloudBackupConnection $connection = null,
        bool $includeUploads = false,
        ?string $pin = null
    ): BackupLog {
        $dir = $this->getLocalBackupDir();
        $timestamp = now()->format('Y-m-d_His');
        $dbName = (string) config('database.connections.' . config('database.default') . '.database', 'erp');
        $safeDb = preg_replace('/[^a-zA-Z0-9_-]+/', '_', $dbName);
        $baseName = "backup_{$timestamp}_{$safeDb}";
        $sqlPath = $dir . DIRECTORY_SEPARATOR . "{$baseName}.sql";
        $zipName = "{$baseName}.zip";
        $zipPath = $dir . DIRECTORY_SEPARATOR . $zipName;

        $this->dumpDatabaseToFile($sqlPath);
        $this->stripDefinersFromFile($sqlPath, $dbName);

        $tablesCount = count(DB::select('SHOW TABLES'));
        $salesCount = DB::getSchemaBuilder()->hasTable('sales') ? (int) DB::table('sales')->count() : 0;
        $customersCount = DB::getSchemaBuilder()->hasTable('customers') ? (int) DB::table('customers')->count() : 0;

        $manifest = [
            'app_name' => config('app.name', 'Laravel'),
            'database' => $dbName,
            'backup_type' => $type,
            'created_at' => now()->toIso8601String(),
            'tables_count' => $tablesCount,
            'sales_count' => $salesCount,
            'customers_count' => $customersCount,
            'include_uploads' => $includeUploads,
            'encrypted' => ! empty($pin),
            'sql_sha256' => hash_file('sha256', $sqlPath),
        ];

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            @unlink($sqlPath);
            throw new \RuntimeException("Unable to create backup archive at {$zipPath}");
        }

        $zip->addFromString('manifest.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $zip->addFile($sqlPath, 'database.sql');

        if (! empty($pin) && defined('ZipArchive::EM_AES_256')) {
            $zip->setPassword($pin);
            $zip->setEncryptionName('database.sql', ZipArchive::EM_AES_256);
        }

        if ($includeUploads && File::exists(public_path('uploads'))) {
            $this->addDirectoryToZip($zip, public_path('uploads'), 'uploads');
        }

        $zip->close();
        @unlink($sqlPath);

        $attrs = [
            'connection_id' => $connection?->id,
            'file_name' => $zipName,
            'backup_type' => $type,
            'storage_location' => 'local_only',
            'local_path' => $zipPath,
            'file_size_bytes' => (int) filesize($zipPath),
            'sha256_checksum' => hash_file('sha256', $zipPath),
            'tables_count' => $tablesCount,
            'sales_count' => $salesCount,
            'customers_count' => $customersCount,
            'status' => 'created_local',
            'created_by' => auth()->id(),
        ];

        if (! DB::getSchemaBuilder()->hasTable('backup_logs')) {
            return new BackupLog($attrs);
        }

        $log = BackupLog::create($attrs);

        $this->pruneLocalBackups($connection?->retention_local_days ?? 7);

        return $log;
    }

    /**
     * Dump database using mysqldump if available, or pure-PHP PDO fallback.
     */
    protected function dumpDatabaseToFile(string $outputPath): void
    {
        $connName = config('database.default');
        $cfg = config("database.connections.{$connName}");

        if (($cfg['driver'] ?? '') === 'mysql') {
            $mysqldump = $this->findMysqldumpBinary();
            if ($mysqldump !== null) {
                $host = escapeshellarg((string) ($cfg['host'] ?? '127.0.0.1'));
                $port = (int) ($cfg['port'] ?? 3306);
                $user = escapeshellarg((string) ($cfg['username'] ?? 'root'));
                $pass = (string) ($cfg['password'] ?? '');
                $db = escapeshellarg((string) ($cfg['database'] ?? ''));

                $passArg = $pass !== '' ? ('--password=' . escapeshellarg($pass)) : '';
                $cmd = sprintf(
                    '%s --host=%s --port=%d --user=%s %s --single-transaction --routines --triggers --skip-lock-tables %s > %s 2>&1',
                    escapeshellarg($mysqldump),
                    $host,
                    $port,
                    $user,
                    $passArg,
                    $db,
                    escapeshellarg($outputPath)
                );

                exec($cmd, $out, $code);
                if ($code === 0 && file_exists($outputPath) && filesize($outputPath) > 0) {
                    return;
                }
            }
        }

        $this->dumpViaPdoFallback($outputPath);
    }

    protected function findMysqldumpBinary(): ?string
    {
        $candidates = array_filter([
            env('MYSQLDUMP_PATH'),
            'C:\\xampp\\mysql\\bin\\mysqldump.exe',
            'D:\\xampp\\mysql\\bin\\mysqldump.exe',
            '/usr/bin/mysqldump',
            '/usr/local/bin/mysqldump',
        ]);

        foreach ($candidates as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    protected function dumpViaPdoFallback(string $outputPath): void
    {
        $pdo = DB::connection()->getPdo();
        $fh = fopen($outputPath, 'wb');
        if (! $fh) {
            throw new \RuntimeException("Cannot open {$outputPath} for writing.");
        }

        fwrite($fh, "-- Portable PHP PDO Dump\nSET FOREIGN_KEY_CHECKS=0;\nSET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n");

        $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(\PDO::FETCH_NUM);
        $views = [];

        foreach ($tables as [$name, $tableType]) {
            if (strtoupper((string) $tableType) === 'VIEW') {
                $views[] = $name;
                continue;
            }

            $createRow = $pdo->query("SHOW CREATE TABLE `{$name}`")->fetch(\PDO::FETCH_NUM);
            fwrite($fh, "DROP TABLE IF EXISTS `{$name}`;\n{$createRow[1]};\n\n");

            $stmt = $pdo->query("SELECT * FROM `{$name}`");
            $batch = [];
            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $vals = array_map(fn ($v) => $v === null ? 'NULL' : $pdo->quote((string) $v), array_values($row));
                $batch[] = '(' . implode(',', $vals) . ')';
                if (count($batch) >= 250) {
                    $cols = '`' . implode('`,`', array_keys($row)) . '`';
                    fwrite($fh, "INSERT INTO `{$name}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
                    $batch = [];
                }
            }
            if (! empty($batch) && isset($cols)) {
                fwrite($fh, "INSERT INTO `{$name}` ({$cols}) VALUES\n" . implode(",\n", $batch) . ";\n");
            }
            fwrite($fh, "\n");
        }

        foreach ($views as $viewName) {
            $createView = $pdo->query("SHOW CREATE VIEW `{$viewName}`")->fetch(\PDO::FETCH_NUM);
            fwrite($fh, "DROP VIEW IF EXISTS `{$viewName}`;\n{$createView[1]};\n\n");
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
    }

    protected function stripDefinersFromFile(string $sqlPath, string $dbName = ''): void
    {
        $content = file_get_contents($sqlPath);
        if ($content === false) {
            return;
        }
        $cleaned = preg_replace('/\bDEFINER\s*=\s*`[^`]+`@`[^`]+`\s*/i', '', $content);
        if ($cleaned !== null && $dbName !== '') {
            $cleaned = str_ireplace("`{$dbName}`.", '', $cleaned);
        }
        if ($cleaned !== null) {
            file_put_contents($sqlPath, $cleaned);
        }
    }

    protected function addDirectoryToZip(ZipArchive $zip, string $sourceDir, string $zipPrefix): void
    {
        $files = File::allFiles($sourceDir);
        foreach ($files as $file) {
            $relPath = str_replace('\\', '/', $file->getRelativePathname());
            $zip->addFile($file->getRealPath(), "{$zipPrefix}/{$relPath}");
        }
    }

    protected function pruneLocalBackups(int $retentionDays): void
    {
        if ($retentionDays <= 0) {
            return;
        }
        $cutoff = now()->subDays($retentionDays);
        $oldLogs = BackupLog::whereNotNull('local_path')
            ->where('created_at', '<', $cutoff)
            ->get();

        foreach ($oldLogs as $log) {
            if ($log->local_path && file_exists($log->local_path)) {
                @unlink($log->local_path);
            }
            $log->local_path = null;
            $log->save();
        }
    }
}
