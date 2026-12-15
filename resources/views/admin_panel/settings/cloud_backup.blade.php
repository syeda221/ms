@extends('admin_panel.layout.app')

@section('content')
<link rel="stylesheet" href="{{ asset('css/cloud-backup.css') }}">

<div class="cb-page">
    <div class="cb-stack">
        {{-- Slim Dismissible Alerts --}}
        @if(session('success'))
            <div class="cb-alert cb-alert-success" role="alert">
                <div class="cb-alert-content">
                    <i class="fas fa-check-circle"></i>
                    <span>{{ session('success') }}</span>
                </div>
                <button type="button" class="cb-alert-close" onclick="this.parentElement.remove()" aria-label="Close">&times;</button>
            </div>
        @endif

        @if(session('warning'))
            <div class="cb-alert cb-alert-amber" role="alert">
                <div class="cb-alert-content">
                    <i class="fas fa-exclamation-triangle"></i>
                    <span>{{ session('warning') }}</span>
                </div>
                <button type="button" class="cb-alert-close" onclick="this.parentElement.remove()" aria-label="Close">&times;</button>
            </div>
        @endif

        @if(session('error'))
            <div class="cb-alert cb-alert-danger" role="alert">
                <div class="cb-alert-content">
                    <i class="fas fa-times-circle"></i>
                    <span>{{ session('error') }}</span>
                </div>
                <button type="button" class="cb-alert-close" onclick="this.parentElement.remove()" aria-label="Close">&times;</button>
            </div>
        @endif

        @if(!empty($driveError))
            <div class="cb-alert cb-alert-amber" role="alert">
                <div class="cb-alert-content">
                    <i class="fas fa-exclamation-triangle"></i>
                    <span><strong>Google Drive Notice:</strong> {{ $driveError }}</span>
                </div>
                <div class="cb-alert-actions">
                    <a href="{{ route('settings.cloud_backup.connect') }}" class="cb-btn cb-btn-outline cb-btn-compact">
                        <i class="fas fa-redo"></i> Reconnect
                    </a>
                    <button type="button" class="cb-alert-close" onclick="this.closest('.cb-alert').remove()" aria-label="Close">&times;</button>
                </div>
            </div>
        @endif

        {{-- Header & Connection Card --}}
        <div class="cb-card">
            <div class="cb-card-header cb-card-header-primary">
                <div>
                    <h1 class="cb-title">Google Drive Cloud Backup</h1>
                    <p class="cb-subtitle">Automatic encrypted backups and 1-click recovery across any PC.</p>
                </div>
                <div class="cb-header-actions">
                    @if($connection)
                        <span class="cb-badge cb-badge-success">
                            <span class="cb-dot"></span> Connected
                        </span>
                    @else
                        <span class="cb-badge cb-badge-neutral">
                            <span class="cb-dot"></span> Not Connected
                        </span>
                    @endif
                    <a href="{{ route('settings.index') }}" class="cb-btn cb-btn-header">
                        <i class="fas fa-arrow-left"></i> Back
                    </a>
                </div>
            </div>

            <div class="cb-card-body">
                @if(!$driveConfigured)
                    <div class="cb-alert cb-alert-info cb-field-full mb-4" role="status">
                        <div class="cb-alert-content">
                            <i class="fas fa-info-circle"></i>
                            <span>Add <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> in <code>.env</code> to enable Google Drive sync. Local backups work offline.</span>
                        </div>
                    </div>
                @endif

                <div class="cb-connect-grid">
                    {{-- Left: How It Works --}}
                    <div>
                        <h2 class="cb-section-title">How it works</h2>
                        <ul class="cb-steps">
                            <li>
                                <span class="cb-step-num">1</span>
                                <span>Connect your Gmail account using Google OAuth.</span>
                            </li>
                            <li>
                                <span class="cb-step-num">2</span>
                                <span>Select the Drive permission checkbox and click Allow.</span>
                            </li>
                            <li>
                                <span class="cb-step-num">3</span>
                                <span>Backups are saved automatically in your <code>ERP Backups/</code> folder.</span>
                            </li>
                            <li>
                                <span class="cb-step-num">4</span>
                                <span>Log in with the same email on any PC to restore your data in one click.</span>
                            </li>
                        </ul>
                        <div class="cb-privacy-note">
                            <i class="fas fa-shield-alt"></i>
                            <strong>Private &amp; Secure:</strong> This app only accesses its own <code>ERP Backups/</code> folder and never reads your personal emails or files.
                        </div>
                    </div>

                    {{-- Right: Connected Account Card --}}
                    <div class="cb-account-box">
                        @if($connection)
                            <div>
                                <div class="cb-account-email">{{ $connection->google_email }}</div>
                                <div class="cb-account-meta">
                                    Last synced: {{ $connection->last_synced_at ? $connection->last_synced_at->format('d M Y, h:i A') : 'Not synced yet' }}
                                </div>
                            </div>

                            <div class="cb-btn-group">
                                <form action="{{ route('settings.cloud_backup.run') }}" method="POST" class="js-cb-loading-form">
                                    @csrf
                                    <button type="submit" class="cb-btn cb-btn-primary">
                                        <span class="cb-spinner"></span>
                                        <i class="fas fa-cloud-upload-alt cb-btn-icon"></i>
                                        Backup Now
                                    </button>
                                </form>
                                <form action="{{ route('settings.cloud_backup.sync') }}" method="POST" class="js-cb-loading-form">
                                    @csrf
                                    <button type="submit" class="cb-btn cb-btn-outline">
                                        <span class="cb-spinner"></span>
                                        <i class="fas fa-sync cb-btn-icon"></i>
                                        Sync Pending
                                    </button>
                                </form>
                            </div>

                            <hr class="cb-divider">

                            <div class="cb-btn-group">
                                <a href="{{ route('settings.cloud_backup.connect') }}" class="cb-btn cb-btn-outline">
                                    <i class="fas fa-exchange-alt"></i> Switch Email
                                </a>
                                <form action="{{ route('settings.cloud_backup.disconnect') }}" method="POST" onsubmit="return confirm('Disconnect Google Drive? Local backups will remain safe.');">
                                    @csrf
                                    <button type="submit" class="cb-btn cb-btn-danger-outline">
                                        <i class="fas fa-unlink"></i> Disconnect
                                    </button>
                                </form>
                            </div>
                        @else
                            <form action="{{ route('settings.cloud_backup.connect') }}" method="GET" class="cb-stack">
                                <div class="cb-field">
                                    <label class="cb-label" for="cbGoogleEmail">Gmail Address (Optional)</label>
                                    <input type="email" id="cbGoogleEmail" name="email" class="cb-control" placeholder="e.g. yourshop@gmail.com">
                                    <p class="cb-help">Pre-fills your email on the Google sign-in screen.</p>
                                </div>
                                <button type="submit" class="cb-btn cb-btn-primary {{ !$driveConfigured ? 'is-disabled' : '' }}">
                                    <i class="fab fa-google"></i> Connect Google Drive
                                </button>
                            </form>

                            <hr class="cb-divider">

                            <div class="cb-btn-group">
                                <form action="{{ route('settings.cloud_backup.run') }}" method="POST" class="js-cb-loading-form">
                                    @csrf
                                    <button type="submit" class="cb-btn cb-btn-outline">
                                        <span class="cb-spinner"></span>
                                        <i class="fas fa-hdd cb-btn-icon"></i>
                                        Create Local Backup
                                    </button>
                                </form>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- Auto-Backup & Security Settings --}}
        <div class="cb-card">
            <div class="cb-card-header">
                <div>
                    <h2 class="cb-section-title">Auto-Backup &amp; Security Settings</h2>
                    <p class="cb-subtitle">Configure schedule, retention limits, and optional archive encryption.</p>
                </div>
            </div>
            <div class="cb-card-body">
                <form action="{{ route('settings.cloud_backup.settings') }}" method="POST">
                    @csrf
                    <div class="cb-form-grid">
                        <div class="cb-field">
                            <label class="cb-label" for="cbFrequency">Backup Frequency</label>
                            <select id="cbFrequency" name="backup_frequency" class="cb-control">
                                <option value="daily" {{ ($connection->backup_frequency ?? 'daily') === 'daily' ? 'selected' : '' }}>Daily (11:30 PM)</option>
                                <option value="hourly" {{ ($connection->backup_frequency ?? '') === 'hourly' ? 'selected' : '' }}>Hourly</option>
                                <option value="on_day_close" {{ ($connection->backup_frequency ?? '') === 'on_day_close' ? 'selected' : '' }}>On Day Close</option>
                            </select>
                            <p class="cb-help">How often automated backups are created.</p>
                        </div>

                        <div class="cb-field">
                            <label class="cb-label" for="cbPin">Encryption PIN (Optional)</label>
                            <input type="password" id="cbPin" name="backup_pin" class="cb-control" placeholder="4-32 characters (leave blank to keep)">
                            <p class="cb-help">Protects exported database archives with AES-256.</p>
                        </div>

                        <div class="cb-field">
                            <label class="cb-label" for="cbLocalDays">Local Retention (Days)</label>
                            <input type="number" id="cbLocalDays" name="retention_local_days" class="cb-control" value="{{ $connection->retention_local_days ?? 7 }}" min="1" max="90">
                            <p class="cb-help">Days to keep local snapshots on disk.</p>
                        </div>

                        <div class="cb-field">
                            <label class="cb-label" for="cbDriveCount">Google Drive Retention (Copies)</label>
                            <input type="number" id="cbDriveCount" name="retention_drive_count" class="cb-control" value="{{ $connection->retention_drive_count ?? 30 }}" min="1" max="365">
                            <p class="cb-help">Maximum backup files retained in Drive.</p>
                        </div>

                        <div class="cb-field-full cb-checks">
                            <label class="cb-check-label" for="autoBackupEnabled">
                                <input type="checkbox" id="autoBackupEnabled" name="auto_backup_enabled" value="1" {{ ($connection->auto_backup_enabled ?? true) ? 'checked' : '' }}>
                                <span>Enable automated scheduled backups</span>
                            </label>
                            <label class="cb-check-label" for="includeUploads">
                                <input type="checkbox" id="includeUploads" name="include_uploads" value="1" {{ ($connection->include_uploads ?? false) ? 'checked' : '' }}>
                                <span>Include uploaded images (<code>public/uploads</code>)</span>
                            </label>
                        </div>
                    </div>

                    <div class="cb-form-footer">
                        <button type="submit" class="cb-btn cb-btn-primary" {{ !$connection ? 'disabled' : '' }}>
                            <i class="fas fa-save"></i> Save Settings
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Google Drive Remote Backups --}}
        @if(!empty($remoteBackups))
            <div class="cb-card">
                <div class="cb-card-header">
                    <div>
                        <h2 class="cb-section-title">Backups Stored on Google Drive</h2>
                        <p class="cb-subtitle">Restore your database from any cloud snapshot.</p>
                    </div>
                </div>
                <div class="cb-table-wrap">
                    <table class="cb-table">
                        <thead>
                            <tr>
                                <th>File Name</th>
                                <th>Created At</th>
                                <th>Size</th>
                                <th>Summary</th>
                                <th class="cb-text-right">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($remoteBackups as $rb)
                                <tr>
                                    <td><code>{{ $rb['name'] }}</code></td>
                                    <td>{{ \Carbon\Carbon::parse($rb['created_at'])->format('d M Y, h:i A') }}</td>
                                    <td>{{ number_format(($rb['size'] ?? 0) / 1024, 1) }} KB</td>
                                    <td>
                                        @if(!empty($rb['meta']))
                                            Tables: {{ $rb['meta']['tables'] ?? '-' }} &middot; Sales: {{ $rb['meta']['sales'] ?? '-' }} &middot; Customers: {{ $rb['meta']['customers'] ?? '-' }}
                                        @else
                                            -
                                        @endif
                                    </td>
                                    <td class="cb-text-right">
                                        <form action="{{ route('settings.cloud_backup.restore_drive') }}" method="POST" class="js-cb-loading-form" onsubmit="return confirm('Restore this Google Drive backup? A safety snapshot of your current database will be created first.');">
                                            @csrf
                                            <input type="hidden" name="drive_file_id" value="{{ $rb['drive_file_id'] }}">
                                            <button type="submit" class="cb-btn cb-btn-outline cb-btn-compact">
                                                <span class="cb-spinner"></span>
                                                <i class="fas fa-undo cb-btn-icon"></i>
                                                Restore
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Local & Sync History --}}
        <div class="cb-card">
            <div class="cb-card-header">
                <div>
                    <h2 class="cb-section-title">Local &amp; Sync History</h2>
                    <p class="cb-subtitle">Recent local snapshots and synchronization status.</p>
                </div>
            </div>
            <div class="cb-table-wrap">
                <table class="cb-table">
                    <thead>
                        <tr>
                            <th>File</th>
                            <th>Type</th>
                            <th>Size</th>
                            <th>Status</th>
                            <th>Created</th>
                            <th class="cb-text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($logs as $log)
                            <tr>
                                <td><code>{{ $log->file_name }}</code></td>
                                <td><span class="cb-badge cb-badge-neutral">{{ $log->backup_type }}</span></td>
                                <td>{{ number_format($log->file_size_bytes / 1024, 1) }} KB</td>
                                <td>
                                    @if($log->status === 'uploaded')
                                        <span class="cb-badge cb-badge-success">Synced to Drive</span>
                                    @elseif($log->status === 'created_local')
                                        <span class="cb-badge cb-badge-neutral">Pending Sync</span>
                                    @elseif($log->status === 'restored')
                                        <span class="cb-badge cb-badge-success">Restored</span>
                                    @else
                                        <span class="cb-badge cb-badge-danger" title="{{ $log->error_message }}">{{ $log->status }}</span>
                                    @endif
                                </td>
                                <td>{{ $log->created_at?->format('d M Y, h:i A') }}</td>
                                <td class="cb-text-right">
                                    @if($log->local_path && file_exists($log->local_path))
                                        <div class="cb-header-actions justify-content-end">
                                            <a href="{{ route('settings.cloud_backup.download', $log->id) }}" class="cb-btn cb-btn-outline cb-btn-compact">
                                                <i class="fas fa-download"></i> Download
                                            </a>
                                            <form action="{{ route('settings.cloud_backup.restore_local', $log->id) }}" method="POST" class="js-cb-loading-form" onsubmit="return confirm('Restore this local backup? A safety snapshot will be created first.');">
                                                @csrf
                                                <button type="submit" class="cb-btn cb-btn-outline cb-btn-compact">
                                                    <span class="cb-spinner"></span>
                                                    <i class="fas fa-undo cb-btn-icon"></i>
                                                    Restore
                                                </button>
                                            </form>
                                        </div>
                                    @else
                                        <span class="cb-account-meta">Cleaned up</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="cb-empty">
                                    No backups yet. Click <strong>Backup Now</strong> to create your first snapshot.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
document.querySelectorAll('.js-cb-loading-form').forEach(function (form) {
    form.addEventListener('submit', function () {
        var btn = form.querySelector('button[type="submit"]');
        if (btn) {
            btn.classList.add('is-loading');
            btn.disabled = true;
        }
    });
});
</script>
@endsection
