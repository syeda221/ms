@extends('admin_panel.layout.app')

@section('content')
<style>
    .cb-page {
        max-width: 1280px;
        margin: 0 auto;
    }
    .cb-card {
        border: 1px solid #e2e8f0;
        border-radius: 14px;
        box-shadow: 0 4px 18px rgba(15, 23, 42, 0.04);
        background: #ffffff;
        overflow: hidden;
    }
    .cb-card-header {
        padding: 18px 24px;
        border-bottom: 1px solid #f1f5f9;
        background: #f8fafc;
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .cb-icon-badge {
        width: 40px;
        height: 40px;
        border-radius: 10px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        font-size: 18px;
        flex-shrink: 0;
    }
    .cb-card-body {
        padding: 24px;
    }
    .cb-btn {
        padding: 10px 18px;
        font-weight: 600;
        border-radius: 9px;
        display: inline-flex;
        align-items: center;
        gap: 8px;
        font-size: 14px;
        line-height: 1.25;
    }
    .cb-input, .cb-select {
        height: 42px;
        border-radius: 9px;
        border: 1px solid #cbd5e1;
        padding: 8px 14px;
        font-size: 14px;
    }
    .cb-input:focus, .cb-select:focus {
        border-color: #2563eb;
        box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.12);
    }
    .cb-info-box {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 16px 18px;
    }
    .cb-table th {
        font-size: 12px;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        color: #64748b;
        font-weight: 700;
        padding: 14px 18px;
        background: #f8fafc;
        border-bottom: 1px solid #e2e8f0;
    }
    .cb-table td {
        padding: 14px 18px;
        vertical-align: middle;
        font-size: 14px;
        border-bottom: 1px solid #f1f5f9;
    }
</style>

<div class="container-fluid py-4 px-3 px-md-4 cb-page">
    {{-- Page Header --}}
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4">
        <div>
            <h3 class="mb-1 fw-bold text-dark">Google Drive Cloud Backup &amp; Offline Restore</h3>
            <p class="mb-0 text-muted">Connect your Google account for automatic cloud backups &amp; 1-click recovery on any PC.</p>
        </div>
        <a href="{{ route('settings.index') }}" class="btn btn-outline-secondary cb-btn">
            <i class="fas fa-arrow-left"></i> Back to Settings
        </a>
    </div>

    @if(session('success'))
        <div class="alert alert-success alert-dismissible fade show py-3 px-4 mb-4 rounded-3">{{ session('success') }}</div>
    @endif
    @if(session('warning'))
        <div class="alert alert-warning alert-dismissible fade show py-3 px-4 mb-4 rounded-3">{{ session('warning') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger alert-dismissible fade show py-3 px-4 mb-4 rounded-3">{{ session('error') }}</div>
    @endif
    @if(!empty($driveError))
        <div class="alert alert-warning py-3 px-4 mb-4 rounded-3">
            <strong>Google Drive Notice:</strong> {{ $driveError }}
        </div>
    @endif

    <div class="row g-4 mb-4">
        {{-- Connection Card --}}
        <div class="col-lg-6">
            <div class="cb-card h-100 d-flex flex-column">
                <div class="cb-card-header">
                    <span class="cb-icon-badge bg-primary bg-opacity-10 text-primary">
                        <i class="fab fa-google-drive"></i>
                    </span>
                    <div>
                        <h5 class="mb-0 fw-bold text-dark">Google Drive Account</h5>
                        <small class="text-muted">Private &amp; encrypted cloud storage</small>
                    </div>
                </div>
                <div class="cb-card-body d-flex flex-column flex-grow-1">
                    @if(!$driveConfigured)
                        <div class="alert alert-info py-3 px-3 mb-4 rounded-3">
                            <strong>Setup Required:</strong> Add <code>GOOGLE_CLIENT_ID</code> and <code>GOOGLE_CLIENT_SECRET</code> in your <code>.env</code> file to enable Google Drive OAuth. Local backups still work 100% offline.
                        </div>
                    @endif

                    @if($connection)
                        <div class="cb-info-box mb-4">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="badge bg-success px-3 py-2 rounded-pill">
                                    <i class="fas fa-check-circle me-1"></i> Connected
                                </span>
                                <small class="text-muted">
                                    Last Synced: {{ $connection->last_synced_at ? $connection->last_synced_at->format('d-M-Y h:i A') : 'Not yet synced' }}
                                </small>
                            </div>
                            <div class="mt-2"><strong>Email:</strong> {{ $connection->google_email }}</div>
                            <div class="text-muted small"><strong>Name:</strong> {{ $connection->google_name ?? '-' }}</div>
                        </div>
                        <div class="d-flex gap-3 flex-wrap mb-4">
                            <a href="{{ route('settings.cloud_backup.connect') }}" class="btn btn-outline-primary cb-btn">
                                <i class="fas fa-exchange-alt"></i> Switch Google Account
                            </a>
                            <form action="{{ route('settings.cloud_backup.disconnect') }}" method="POST" onsubmit="return confirm('Disconnect Google Drive? Local backups will remain safe.');">
                                @csrf
                                <button type="submit" class="btn btn-outline-danger cb-btn">
                                    <i class="fas fa-unlink"></i> Disconnect
                                </button>
                            </form>
                        </div>
                    @else
                        <p class="text-muted mb-3" style="line-height: 1.6;">
                            No Google account connected yet. Only the <code>ERP Backups/</code> folder created by this software is accessed — your personal emails and files stay completely private.
                        </p>
                        <form action="{{ route('settings.cloud_backup.connect') }}" method="GET" class="mb-4">
                            <label class="form-label fw-semibold text-dark mb-2">Google Email Address (Optional)</label>
                            <div class="d-flex gap-2 flex-wrap">
                                <input type="email" name="email" class="form-control cb-input flex-grow-1" placeholder="e.g. yourshop@gmail.com">
                                <button type="submit" class="btn btn-primary cb-btn {{ !$driveConfigured ? 'disabled' : '' }}">
                                    <i class="fab fa-google"></i> Connect Google Drive
                                </button>
                            </div>
                        </form>
                    @endif

                    <div class="mt-auto pt-3 border-top d-flex gap-3 flex-wrap">
                        <form action="{{ route('settings.cloud_backup.run') }}" method="POST">
                            @csrf
                            <button type="submit" class="btn btn-success cb-btn">
                                <i class="fas fa-cloud-upload-alt"></i> Backup Now
                            </button>
                        </form>
                        <form action="{{ route('settings.cloud_backup.sync') }}" method="POST">
                            @csrf
                            <button type="submit" class="btn btn-outline-info cb-btn">
                                <i class="fas fa-sync"></i> Sync Pending Offline Backups
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>

        {{-- Auto-Backup Settings --}}
        <div class="col-lg-6">
            <div class="cb-card h-100">
                <div class="cb-card-header">
                    <span class="cb-icon-badge bg-success bg-opacity-10 text-success">
                        <i class="fas fa-shield-alt"></i>
                    </span>
                    <div>
                        <h5 class="mb-0 fw-bold text-dark">Auto-Backup &amp; Security Settings</h5>
                        <small class="text-muted">Schedule, retention &amp; encryption</small>
                    </div>
                </div>
                <div class="cb-card-body">
                    <form action="{{ route('settings.cloud_backup.settings') }}" method="POST">
                        @csrf
                        <div class="cb-info-box mb-4">
                            <div class="form-check form-switch mb-0">
                                <input class="form-check-input" type="checkbox" id="autoBackupEnabled" name="auto_backup_enabled" value="1" {{ ($connection->auto_backup_enabled ?? true) ? 'checked' : '' }} style="width: 44px; height: 22px; cursor: pointer;">
                                <label class="form-check-label fw-semibold ms-2" for="autoBackupEnabled" style="cursor: pointer; padding-top: 2px;">
                                    Enable Automated Scheduled Backups
                                </label>
                            </div>
                        </div>

                        <div class="row g-3 mb-4">
                            <div class="col-md-6">
                                <label class="form-label fw-semibold text-dark">Backup Frequency</label>
                                <select name="backup_frequency" class="form-select cb-select">
                                    <option value="daily" {{ ($connection->backup_frequency ?? 'daily') === 'daily' ? 'selected' : '' }}>Daily (11:30 PM)</option>
                                    <option value="hourly" {{ ($connection->backup_frequency ?? '') === 'hourly' ? 'selected' : '' }}>Hourly</option>
                                    <option value="on_day_close" {{ ($connection->backup_frequency ?? '') === 'on_day_close' ? 'selected' : '' }}>On Day Close</option>
                                </select>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold text-dark">Local Days</label>
                                <input type="number" name="retention_local_days" class="form-control cb-input" value="{{ $connection->retention_local_days ?? 7 }}" min="1" max="90">
                            </div>
                            <div class="col-md-3">
                                <label class="form-label fw-semibold text-dark">Drive Copies</label>
                                <input type="number" name="retention_drive_count" class="form-control cb-input" value="{{ $connection->retention_drive_count ?? 30 }}" min="1" max="365">
                            </div>
                        </div>

                        <div class="form-check mb-4">
                            <input class="form-check-input" type="checkbox" id="includeUploads" name="include_uploads" value="1" {{ ($connection->include_uploads ?? false) ? 'checked' : '' }}>
                            <label class="form-check-label text-dark" for="includeUploads">
                                Include Product / Logo Images (<code>public/uploads</code>)
                            </label>
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-semibold text-dark">Optional Backup Encryption PIN (4-32 chars)</label>
                            <input type="password" name="backup_pin" class="form-control cb-input" placeholder="Leave blank to keep existing PIN">
                        </div>

                        <button type="submit" class="btn btn-primary cb-btn" {{ !$connection ? 'disabled' : '' }}>
                            <i class="fas fa-save"></i> Save Settings
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>

    {{-- Google Drive Remote Backups --}}
    @if(!empty($remoteBackups))
    <div class="cb-card mb-4">
        <div class="cb-card-header">
            <span class="cb-icon-badge bg-success bg-opacity-10 text-success">
                <i class="fab fa-google-drive"></i>
            </span>
            <div>
                <h5 class="mb-0 fw-bold text-dark">Backups Stored on Your Google Drive</h5>
                <small class="text-muted">Restore your shop data from any saved cloud snapshot</small>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table cb-table table-hover mb-0">
                <thead>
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
                        <td><code class="text-primary">{{ $rb['name'] }}</code></td>
                        <td>{{ \Carbon\Carbon::parse($rb['created_at'])->format('d-M-Y h:i A') }}</td>
                        <td>{{ number_format(($rb['size'] ?? 0) / 1024, 1) }} KB</td>
                        <td class="text-muted">
                            @if(!empty($rb['meta']))
                                Tables: {{ $rb['meta']['tables'] ?? '-' }} &bull; Sales: {{ $rb['meta']['sales'] ?? '-' }} &bull; Customers: {{ $rb['meta']['customers'] ?? '-' }}
                            @else
                                -
                            @endif
                        </td>
                        <td class="text-end">
                            <form action="{{ route('settings.cloud_backup.restore_drive') }}" method="POST" class="d-inline" onsubmit="return confirm('Restore this Google Drive backup? A safety backup of your current database will be created first.');">
                                @csrf
                                <input type="hidden" name="drive_file_id" value="{{ $rb['drive_file_id'] }}">
                                <button type="submit" class="btn btn-warning cb-btn py-2 px-3">
                                    <i class="fas fa-undo"></i> Restore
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

    {{-- Local Backup History --}}
    <div class="cb-card">
        <div class="cb-card-header">
            <span class="cb-icon-badge bg-secondary bg-opacity-10 text-secondary">
                <i class="fas fa-hdd"></i>
            </span>
            <div>
                <h5 class="mb-0 fw-bold text-dark">Local &amp; Sync History</h5>
                <small class="text-muted">Offline snapshots &amp; sync status</small>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table cb-table table-hover mb-0">
                <thead>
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
                        <td><code class="text-dark">{{ $log->file_name }}</code></td>
                        <td><span class="badge bg-light text-dark border px-2 py-1">{{ $log->backup_type }}</span></td>
                        <td>{{ number_format($log->file_size_bytes / 1024, 1) }} KB</td>
                        <td>
                            @if($log->status === 'uploaded')
                                <span class="badge bg-success px-3 py-2 rounded-pill">Synced to Drive</span>
                            @elseif($log->status === 'created_local')
                                <span class="badge bg-secondary px-3 py-2 rounded-pill">Local (Pending Sync)</span>
                            @elseif($log->status === 'restored')
                                <span class="badge bg-info text-dark px-3 py-2 rounded-pill">Restored</span>
                            @else
                                <span class="badge bg-danger px-3 py-2 rounded-pill" title="{{ $log->error_message }}">{{ $log->status }}</span>
                            @endif
                        </td>
                        <td>{{ $log->created_at?->format('d-M-Y h:i A') }}</td>
                        <td class="text-end">
                            @if($log->local_path && file_exists($log->local_path))
                                <div class="d-inline-flex gap-2">
                                    <a href="{{ route('settings.cloud_backup.download', $log->id) }}" class="btn btn-outline-secondary btn-sm px-3 py-2">
                                        <i class="fas fa-download me-1"></i> Download
                                    </a>
                                    <form action="{{ route('settings.cloud_backup.restore_local', $log->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Restore this local backup? A safety snapshot will be created first.');">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-warning btn-sm px-3 py-2">
                                            <i class="fas fa-undo me-1"></i> Restore
                                        </button>
                                    </form>
                                </div>
                            @else
                                <span class="text-muted small">Cleaned up</span>
                            @endif
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="6" class="text-center text-muted py-5">
                            No backups yet. Click <strong>Backup Now</strong> to create your first snapshot.
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
