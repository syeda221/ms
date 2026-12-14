<?php

namespace App\Services;

use App\Models\BackupLog;
use App\Models\CloudBackupConnection;
use Google\Client as GoogleClient;
use Google\Http\MediaFileUpload;
use Google\Service\Drive;
use Google\Service\Drive\DriveFile;
use Google\Service\Oauth2;

class GoogleDriveBackupService
{
    public const FOLDER_NAME = 'ERP Backups';

    public function isConfigured(): bool
    {
        return ! empty(config('services.google_drive.client_id'))
            && ! empty(config('services.google_drive.client_secret'));
    }

    public function makeClient(?string $redirectUri = null): GoogleClient
    {
        $client = new GoogleClient();
        $client->setClientId((string) config('services.google_drive.client_id'));
        $client->setClientSecret((string) config('services.google_drive.client_secret'));
        $client->setRedirectUri($redirectUri ?: (string) (config('services.google_drive.redirect') ?: route('settings.cloud_backup.callback')));
        $client->setScopes([
            Drive::DRIVE_FILE,
            Oauth2::USERINFO_EMAIL,
            Oauth2::USERINFO_PROFILE,
        ]);
        $client->setAccessType('offline');
        $client->setPrompt('consent');

        return $client;
    }

    public function getAuthUrl(?string $loginHint = null): string
    {
        $client = $this->makeClient();
        if (! empty($loginHint)) {
            $client->setLoginHint($loginHint);
        }

        return $client->createAuthUrl();
    }

    public function handleCallback(string $code, ?int $userId = null): CloudBackupConnection
    {
        $client = $this->makeClient();
        $token = $client->fetchAccessTokenWithAuthCode($code);

        if (isset($token['error'])) {
            throw new \RuntimeException('Google OAuth failed: ' . ($token['error_description'] ?? $token['error']));
        }

        $client->setAccessToken($token);
        $oauth2 = new Oauth2($client);
        $userInfo = $oauth2->userinfo->get();

        $existing = CloudBackupConnection::where('provider', 'google_drive')
            ->where('google_sub', $userInfo->id)
            ->first();

        $refreshToken = $token['refresh_token'] ?? $existing?->refresh_token;
        $expiresIn = (int) ($token['expires_in'] ?? 3500);

        CloudBackupConnection::where('provider', 'google_drive')->update(['is_active' => false]);

        $connection = CloudBackupConnection::updateOrCreate(
            ['provider' => 'google_drive', 'google_sub' => $userInfo->id],
            [
                'user_id' => $userId ?? auth()->id(),
                'google_email' => $userInfo->email,
                'google_name' => $userInfo->name,
                'access_token' => json_encode($token),
                'refresh_token' => $refreshToken,
                'token_expires_at' => now()->addSeconds(max(60, $expiresIn - 60)),
                'is_active' => true,
            ]
        );

        $this->ensureAppFolder($connection);

        return $connection->fresh();
    }

    public function getAuthorizedClient(CloudBackupConnection $connection): GoogleClient
    {
        $client = $this->makeClient();
        $tokenData = $connection->access_token ? json_decode($connection->access_token, true) : null;

        if (is_array($tokenData)) {
            $client->setAccessToken($tokenData);
        }

        if ($client->isAccessTokenExpired()) {
            if (empty($connection->refresh_token)) {
                throw new \RuntimeException('Google Drive refresh token missing. Please reconnect your Google account.');
            }
            $newToken = $client->fetchAccessTokenWithRefreshToken($connection->refresh_token);
            if (isset($newToken['error'])) {
                throw new \RuntimeException('Token refresh failed: ' . ($newToken['error_description'] ?? $newToken['error']));
            }
            $connection->access_token = json_encode($client->getAccessToken());
            $connection->token_expires_at = now()->addSeconds(max(60, (int) ($newToken['expires_in'] ?? 3500) - 60));
            $connection->save();
        }

        return $client;
    }

    public function ensureAppFolder(CloudBackupConnection $connection): string
    {
        $client = $this->getAuthorizedClient($connection);
        $drive = new Drive($client);

        if (! empty($connection->drive_folder_id)) {
            try {
                $existing = $drive->files->get($connection->drive_folder_id, ['fields' => 'id,trashed']);
                if ($existing && ! $existing->getTrashed()) {
                    return $connection->drive_folder_id;
                }
            } catch (\Throwable $e) {
                // Folder deleted/inaccessible; recreate below
            }
        }

        $res = $drive->files->listFiles([
            'q' => "mimeType='application/vnd.google-apps.folder' and name='" . self::FOLDER_NAME . "' and trashed=false",
            'fields' => 'files(id, name)',
            'spaces' => 'drive',
        ]);

        $files = $res->getFiles();
        if (! empty($files)) {
            $folderId = $files[0]->getId();
        } else {
            $meta = new DriveFile([
                'name' => self::FOLDER_NAME,
                'mimeType' => 'application/vnd.google-apps.folder',
            ]);
            $folder = $drive->files->create($meta, ['fields' => 'id']);
            $folderId = $folder->getId();
        }

        $connection->drive_folder_id = $folderId;
        $connection->save();

        return $folderId;
    }

    public function uploadBackup(BackupLog $log, CloudBackupConnection $connection): BackupLog
    {
        if (! $log->local_path || ! file_exists($log->local_path)) {
            throw new \RuntimeException("Local backup file not found: {$log->file_name}");
        }

        $log->status = 'uploading';
        $log->error_message = null;
        $log->save();

        try {
            $client = $this->getAuthorizedClient($connection);
            $folderId = $this->ensureAppFolder($connection);
            $drive = new Drive($client);

            $fileMeta = new DriveFile([
                'name' => $log->file_name,
                'parents' => [$folderId],
                'description' => json_encode([
                    'sha256' => $log->sha256_checksum,
                    'tables' => $log->tables_count,
                    'sales' => $log->sales_count,
                    'customers' => $log->customers_count,
                ]),
            ]);

            $chunkSizeBytes = 5 * 1024 * 1024;
            $client->setDefer(true);
            $request = $drive->files->create($fileMeta, ['fields' => 'id,name,size,createdTime']);

            $media = new MediaFileUpload(
                $client,
                $request,
                'application/zip',
                null,
                true,
                $chunkSizeBytes
            );
            $media->setFileSize(filesize($log->local_path));

            $status = false;
            $handle = fopen($log->local_path, 'rb');
            while (! $status && ! feof($handle)) {
                $chunk = fread($handle, $chunkSizeBytes);
                $status = $media->nextChunk($chunk);
            }
            fclose($handle);
            $client->setDefer(false);

            $log->drive_file_id = $status->getId();
            $log->storage_location = 'drive_synced';
            $log->status = 'uploaded';
            $log->connection_id = $connection->id;
            $log->save();

            $connection->last_synced_at = now();
            $connection->save();

            $this->pruneRemoteBackups($connection, $drive, $folderId);

            return $log;
        } catch (\Throwable $e) {
            $log->status = 'failed';
            $log->error_message = $e->getMessage();
            $log->save();
            throw $e;
        }
    }

    public function listRemoteBackups(CloudBackupConnection $connection): array
    {
        $client = $this->getAuthorizedClient($connection);
        $folderId = $this->ensureAppFolder($connection);
        $drive = new Drive($client);

        $res = $drive->files->listFiles([
            'q' => "'{$folderId}' in parents and trashed=false and mimeType!='application/vnd.google-apps.folder'",
            'orderBy' => 'createdTime desc',
            'pageSize' => 50,
            'fields' => 'files(id,name,size,createdTime,description)',
        ]);

        return array_map(function (DriveFile $f) {
            $meta = json_decode((string) $f->getDescription(), true) ?: [];

            return [
                'drive_file_id' => $f->getId(),
                'name' => $f->getName(),
                'size' => (int) $f->getSize(),
                'created_at' => $f->getCreatedTime(),
                'meta' => $meta,
            ];
        }, $res->getFiles() ?? []);
    }

    public function downloadBackup(CloudBackupConnection $connection, string $driveFileId, string $destPath): string
    {
        $client = $this->getAuthorizedClient($connection);
        $drive = new Drive($client);

        $response = $drive->files->get($driveFileId, ['alt' => 'media']);
        $body = $response->getBody();

        $fh = fopen($destPath, 'wb');
        if (! $fh) {
            throw new \RuntimeException("Unable to write downloaded backup to {$destPath}");
        }
        while (! $body->eof()) {
            fwrite($fh, $body->read(1024 * 1024));
        }
        fclose($fh);

        return $destPath;
    }

    protected function pruneRemoteBackups(CloudBackupConnection $connection, Drive $drive, string $folderId): void
    {
        $keep = (int) ($connection->retention_drive_count ?? 30);
        if ($keep <= 0) {
            return;
        }

        $res = $drive->files->listFiles([
            'q' => "'{$folderId}' in parents and trashed=false",
            'orderBy' => 'createdTime desc',
            'pageSize' => 100,
            'fields' => 'files(id,name)',
        ]);

        $files = $res->getFiles() ?? [];
        foreach (array_slice($files, $keep) as $oldFile) {
            try {
                $drive->files->delete($oldFile->getId());
            } catch (\Throwable $e) {
                // Ignore cleanup failure
            }
        }
    }
}
