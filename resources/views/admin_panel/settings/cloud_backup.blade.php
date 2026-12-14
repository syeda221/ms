@extends('admin_panel.layout.app')

@section('content')
<div class="container-fluid py-3">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-0 fw-bold">Google Drive Cloud Backup & Offline Restore</h4>
            <small class="text-muted">Connect your Google account for automatic cloud backups & 1-click recovery on any PC.</small>
        </div>
        <a href="{{ route('settings.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="fas fa-arrow-left me-1"></i> Back to Settings
        </a>
    </div>

    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show">{{ session('success') }}</div>
    @endif
    @if(session('warning'))
        <div class="alert alert-warning alert-dismissible fade show">{{ session('warning') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible fade show">{{ session('error') }}</div>
    @endif
    @if(!empty($driveError))
        <div class="alert alert-warning">Google Drive notice (offline or token issue): {{ $driveError }}</div>
    @endif

    <div class="row g-3 mb-4">
        {{-- Connection Card --}}
        <div class="col-lg-6">
            <div class="card h-100 shadow-sm">
                <div class="card-header bg-white fw-bold">
                    <i class="fab fa-google-drive text-primary me-1"></i> Google Drive Account
                </div>
                <div class="card-body">
                    @if(!$driveConfigured)
                        <div class="alert alert-info mb-3">
                            <strong>Setup Required:</strong> Add <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> in your <code>.env</code> file to enable Google Drive OAuth. Local backups still work 100% offline.
                        </div>
                    @endif

                    @if($connection)
                        <div class="mb-3">
                            <span class="badge bg-success mb-2">Connected</span>
                            <div><strong>Email:</strong> {{ $connection->google_email }}</div>
                            <div><strong>Name:</strong> {{ $connection->google_name ?? '-' }}</div>
                            <div><strong>Last Synced:</strong> {{ $connection->last_synced_at ? $connection->last_synced_at->format('d-M-Y h:i A') : 'Not yet synced' }}</div>
                        </div>
                        <div class="d-flex gap-2 flex-wrap">
                            <a href="{{ route('settings.cloud_backup.connect') }}" class="btn btn-outline-primary btn-sm">
                                Switch Google Account
                            </a>
                            <form action="{{ route('settings.cloud_backup.disconnect') }}" method="POST" onsubmit="return confirm('Disconnect Google Drive? Local backups will remain safe.');">
                                @csrf
                                <button type="submit" class="btn btn-outline-danger btn-sm">Disconnect</button>
                            </form>
                        </div>
                    @else
                        <p class="text-muted">No Google account connected yet. Only the <code>ERP Backups/</code> folder created by this software is accessed — your personal emails and files stay completely private.</p>
                        <form action="{{ route('settings.cloud_backup.connect') }}" method="GET" class="d-flex gap-2 flex-wrap align-items-center">
                            <input type="email" name="email" class="form-control form-control-sm" style="max-width: 260px;" placeholder="Enter Gmail (optional, e.g. shop@gmail.com)">
                            <button type="submit" class="btn btn-primary btn-sm {{ !$driveConfigured ? 'disabled' : '' }}">
                                <i class="fab fa-google me-1"></i> Connect Google Drive
                            </button>
                        </form>
                    @endif

                    <hr>
                    <div class="d-flex gap-2 flex-wrap">
                        <form action="{{ route('settings.cloud_backup.run') }}" method="POST">
                            @csrf
                            <button type="submit" class="btn btn-success btn-sm">
                                <i class="fas fa-cloud-upload-alt me-1"></i> Backup Now
                            </button>
                        </form>
                        <form action="{{ route('settings.cloud_backup.sync') }}" method="POST">
                            @csrf
                            <button type="submit" class="btn btn-outline-info btn-sm">
                                <i class="fas fa-sync me-1"></i> Sync Pending Offline Backups
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        {{-- Auto-Backup Settings --}}
        <div class="col-lg-6">
            <div class="card h-100 shadow-sm">
                <div class="card-header bg-white fw-bold">
                    <i class="fas fa-cog me-1"></i> Auto-Backup & Security Settings
                </div>
                <div class="card-body">
                    <form action="{{ route('settings.cloud_backup.settings') }}" method="POST">
                        @csrf
                        <div class="form-check form-switch mb-3">
                            <input class="form-check-input" type="checkbox" id="autoBackupEnabled" name="auto_backup_enabled" value="1" {{ ($connection->auto_backup_enabled ?? true) ? 'checked' : '' }}>
                            <label class="form-check-label" for="autoBackupEnabled">Enable Automated Scheduled Backups</label>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-md-6">
                                <label class="form-label small fw-bold">Frequency</label>
                                <select name="backup_frequency" class="form-select form-select-sm">
                                    <option value="daily" {{ ($connection->backup_frequency ?? 'daily') === 'daily' ? 'selected' : '' }}>Daily (11:30 PM)</option>
                                    <option value="hourly" {{ ($connection->backup_frequency ?? '') === 'hourly' ? 'selected' : '' }}>Hourly</option>
                                    <option value="on_day_close" {{ ($connection->backup_frequency ?? '') === 'on_day_close' ? 'selected' : '' }}>On Day Close</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Local Days</label>
                                <input type="number" name="retention_local_days" class="form-control form-control-sm" value="{{ $connection->retention_local_days ?? 7 }}" min="1" max="90">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small fw-bold">Drive Copies</label>
                                <input type="number" name="retention_drive_count" class="form-control form-control-sm" value="{{ $connection->retention_drive_count ?? 30 }}" min="1" max="365">
                            </div>
                        </div>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" id="includeUploads" name="include_uploads" value="1" {{ ($connection->include_uploads ?? false) ? 'checked' : '' }}>
                            <label class="form-check-label small" for="includeUploads">Include Product / Logo Images (<code>public/uploads</code>)</label>
                        </div>
                        <div class="mb-3">
                            <label class="form-label small fw-bold">Optional Backup Encryption PIN (4-32 chars)</label>
                            <input type="password" name="backup_pin" class="form-control form-control-sm" placeholder="Leave blank to keep existing">
                        </div>
                        <button type="submit" class="btn btn-primary btn-sm" {{ !$connection ? 'disabled' : '' }}>
                            Save Settings
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    {{-- Google Drive Remote Backups --}}
    @if(!empty($remoteBackups))
    <div class="card shadow-sm mb-4">
        <div class="card-header bg-white fw-bold">
            <i class="fab fa-google-drive text-success me-1"></i> Backups Stored on Your Google Drive
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>File Name</th>
                        <th>Created At</th>
                        <th>Size</th>
                        <th>Data Summary</th>
                        <th class="text-end">Action</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($remoteBackups as $rb)
                    <tr>
                        <td><code>{{ $rb['name'] }}</code></td>
                        <td>{{ \Carbon\Carbon::parse($rb['created_at'])->format('d-M-Y h:i A') }}</td>
                        <td>{{ number_format(($rb['size'] ?? 0) / 1024, 1) }} KB</td>
                        <td class="small text-muted">
                            @if(!empty($rb['meta']))
                                Tables: {{ $rb['meta']['tables'] ?? '-' }}, Sales: {{ $rb['meta']['sales'] ?? '-' }}, Customers: {{ $rb['meta']['customers'] ?? '-' }}
                            @else
                                -
                            @endif
                        </td>
                        <td class="text-end">
                            <form action="{{ route('settings.cloud_backup.restore_drive') }}" method="POST" class="d-inline" onsubmit="return confirm('Restore this Google Drive backup? A safety backup of your current database will be created first.');">
                                @csrf
                                <input type="hidden" name="drive_file_id" value="{{ $rb['drive_file_id'] }}">
                                <button type="submit" class="btn btn-warning btn-sm">Restore</button>
                            </form>
                        </td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
    @endif

    {{-- Local Backup History --}}
    <div class="card shadow-sm">
        <div class="card-header bg-white fw-bold">
            <i class="fas fa-hdd me-1"></i> Local & Sync History
        </div>
        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light">
                    <tr>
                        <th>File</th>
                        <th>Type</th>
                        <th>Size</th>
                        <th>Status</th>
                        <th>Created</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                    <tr>
                        <td><code>{{ $log->file_name }}</code></td>
                        <td><span class="badge bg-light text-dark">{{ $log->backup_type }}</span></td>
                        <td>{{ number_format($log->file_size_bytes / 1024, 1) }} KB</td>
                        <td>
                            @if($log->status === 'uploaded')
                                <span class="badge bg-success">Synced to Drive</span>
                            @elseif($log->status === 'created_local')
                                <span class="badge bg-secondary">Local (Pending Sync)</span>
                            @elseif($log->status === 'restored')
                                <span class="badge bg-info text-dark">Restored</span>
                            @else
                                <span class="badge bg-danger" title="{{ $log->error_message }}">{{ $log->status }}</span>
                            @endif
                        </td>
                        <td>{{ $log->created_at?->format('d-M-Y h:i A') }}</td>
                        <td class="text-end">
                            @if($log->local_path && file_exists($log->local_path))
                                <a href="{{ route('settings.cloud_backup.download', $log->id) }}" class="btn btn-outline-secondary btn-sm">Download</a>
                                <form action="{{ route('settings.cloud_backup.restore_local', $log->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Restore this local backup? A safety snapshot will be created first.');">
                                    @csrf
                                    <button type="submit" class="btn btn-outline-warning btn-sm">Restore</button>
                                </form>
                            @else
                                <span class="text-muted small">Cleaned up</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="6" class="text-center text-muted py-3">No backups yet. Click "Backup Now" to create your first snapshot.</td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
