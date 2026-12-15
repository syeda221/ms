<?php

namespace App\Http\Controllers;

use App\Models\BackupLog;
use App\Models\CloudBackupConnection;
use App\Services\DatabaseBackupService;
use App\Services\DatabaseRestoreService;
use App\Services\GoogleDriveBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class CloudBackupController extends Controller
{
    public function __construct(
        protected DatabaseBackupService $backupService,
        protected GoogleDriveBackupService $driveService,
        protected DatabaseRestoreService $restoreService
    ) {
    }

    protected function authorizeManage(): void
    {
        if (! auth()->user()?->hasAnyPermission(['settings.view', 'settings.read', 'settings.edit', 'settings.update'])) {
            abort(403, 'Unauthorized access to Cloud Backup & Restore.');
        }
    }

    public function index()
    {
        $this->authorizeManage();

        $connection = CloudBackupConnection::where('provider', 'google_drive')
            ->where('is_active', true)
            ->first();

        $logs = BackupLog::orderByDesc('id')->limit(30)->get();
        $driveConfigured = $this->driveService->isConfigured();
        $remoteBackups = [];
        $driveError = null;

        if ($connection && $driveConfigured) {
            try {
                $remoteBackups = $this->driveService->listRemoteBackups($connection);
            } catch (\Throwable $e) {
                $driveError = $e->getMessage();
            }
        }

        return view('admin_panel.settings.cloud_backup', compact(
            'connection',
            'logs',
            'driveConfigured',
            'remoteBackups',
            'driveError'
        ));
    }

    public function redirectToGoogle(Request $request)
    {
        $this->authorizeManage();

        if (! $this->driveService->isConfigured()) {
            return redirect()->route('settings.cloud_backup.index')
                ->with('error', 'GOOGLE_CLIENT_ID and GOOGLE_CLIENT_SECRET are not configured in .env yet.');
        }

        $loginHint = trim((string) $request->query('email', ''));

        return redirect()->away($this->driveService->getAuthUrl($loginHint !== '' ? $loginHint : null));
    }

    public function handleCallback(Request $request)
    {
        $this->authorizeManage();

        if ($request->filled('error')) {
            return redirect()->route('settings.cloud_backup.index')
                ->with('error', 'Google authorization cancelled: ' . $request->get('error'));
        }

        try {
            $connection = $this->driveService->handleCallback((string) $request->get('code'), auth()->id());

            return redirect()->route('settings.cloud_backup.index')
                ->with('success', "Connected Google Drive ({$connection->google_email}) successfully!");
        } catch (\Throwable $e) {
            return redirect()->route('settings.cloud_backup.index')
                ->with('error', 'Failed to connect Google Drive: ' . $e->getMessage());
        }
    }

    public function disconnect()
    {
        $this->authorizeManage();

        CloudBackupConnection::where('provider', 'google_drive')->update(['is_active' => false]);

        return redirect()->route('settings.cloud_backup.index')
            ->with('success', 'Google Drive disconnected. Local backups remain safe.');
    }

    public function updateSettings(Request $request)
    {
        $this->authorizeManage();

        $data = $request->validate([
            'auto_backup_enabled' => 'nullable|boolean',
            'backup_frequency' => 'required|in:hourly,daily,on_day_close',
            'include_uploads' => 'nullable|boolean',
            'retention_local_days' => 'required|integer|min:1|max:90',
            'retention_drive_count' => 'required|integer|min:1|max:365',
            'backup_pin' => 'nullable|string|min:4|max:32',
        ]);

        $connection = CloudBackupConnection::where('provider', 'google_drive')->where('is_active', true)->first();
        if (! $connection) {
            return redirect()->back()->with('error', 'Please connect a Google Drive account first.');
        }

        $connection->auto_backup_enabled = (bool) ($data['auto_backup_enabled'] ?? false);
        $connection->backup_frequency = $data['backup_frequency'];
        $connection->include_uploads = (bool) ($data['include_uploads'] ?? false);
        $connection->retention_local_days = (int) $data['retention_local_days'];
        $connection->retention_drive_count = (int) $data['retention_drive_count'];
        if (! empty($data['backup_pin'])) {
            $connection->backup_pin_hash = Hash::make($data['backup_pin']);
        }
        $connection->save();

        return redirect()->route('settings.cloud_backup.index')->with('success', 'Backup settings updated.');
    }

    public function backupNow(Request $request)
    {
        $this->authorizeManage();
        @set_time_limit(300);

        $connection = CloudBackupConnection::where('provider', 'google_drive')->where('is_active', true)->first();
        $includeUploads = (bool) ($request->boolean('include_uploads') || ($connection?->include_uploads ?? false));
        $pin = $request->input('backup_pin') ?: null;

        try {
            $log = $this->backupService->createBackup('manual', $connection, $includeUploads, $pin);

            if ($connection && $this->driveService->isConfigured()) {
                try {
                    $this->driveService->uploadBackup($log, $connection);

                    return redirect()->route('settings.cloud_backup.index')
                        ->with('success', "Backup '{$log->file_name}' created & uploaded to Google Drive!");
                } catch (\Throwable $e) {
                    return redirect()->route('settings.cloud_backup.index')
                        ->with('warning', "Local backup '{$log->file_name}' saved, but Drive upload failed (offline?): " . $e->getMessage());
                }
            }

            return redirect()->route('settings.cloud_backup.index')
                ->with('success', "Local backup '{$log->file_name}' created successfully!");
        } catch (\Throwable $e) {
            return redirect()->route('settings.cloud_backup.index')
                ->with('error', 'Backup failed: ' . $e->getMessage());
        }
    }

    public function syncPending()
    {
        $this->authorizeManage();

        \Artisan::call('backup:sync-pending');

        return redirect()->route('settings.cloud_backup.index')
            ->with('success', trim(\Artisan::output()) ?: 'Pending backups sync completed.');
    }

    public function downloadLocal($id)
    {
        $this->authorizeManage();

        $log = BackupLog::findOrFail($id);
        if (! $log->local_path || ! file_exists($log->local_path)) {
            return redirect()->back()->with('error', 'Local backup file no longer exists on disk.');
        }

        return response()->download($log->local_path, $log->file_name);
    }

    public function restoreLocal(Request $request, $id)
    {
        $this->authorizeManage();

        $log = BackupLog::findOrFail($id);
        if (! $log->local_path || ! file_exists($log->local_path)) {
            return redirect()->back()->with('error', 'Local backup file not found.');
        }

        try {
            $res = $this->restoreService->restoreFromZip($log->local_path, $request->input('backup_pin'));

            return redirect()->route('settings.cloud_backup.index')
                ->with('success', "Database restored! Safety snapshot saved as {$res['safety_backup']}.");
        } catch (\Throwable $e) {
            return redirect()->route('settings.cloud_backup.index')
                ->with('error', 'Restore failed: ' . $e->getMessage());
        }
    }

    public function restoreDrive(Request $request)
    {
        $this->authorizeManage();

        $request->validate(['drive_file_id' => 'required|string']);
        $connection = CloudBackupConnection::where('provider', 'google_drive')->where('is_active', true)->first();

        if (! $connection) {
            return redirect()->back()->with('error', 'No active Google Drive connection.');
        }

        try {
            $res = $this->restoreService->restoreFromDrive($connection, $request->input('drive_file_id'), $request->input('backup_pin'));

            return redirect()->route('settings.cloud_backup.index')
                ->with('success', "Restored from Google Drive! Safety snapshot saved as {$res['safety_backup']}.");
        } catch (\Throwable $e) {
            return redirect()->route('settings.cloud_backup.index')
                ->with('error', 'Drive restore failed: ' . $e->getMessage());
        }
    }
}
