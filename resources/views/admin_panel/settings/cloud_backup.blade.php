@extends('admin_panel.layout.app')

@section('content')
<style>
    .cb-wrap {
        max-width: 1180px;
        margin: 0 auto;
        font-family: 'Inter', 'Segoe UI', sans-serif;
    }
    .cb-panel {
        background: #ffffff;
        border: 1px solid #e5e7eb;
        border-radius: 14px;
        box-shadow: 0 6px 24px rgba(15, 23, 42, 0.05);
        overflow: hidden;
        margin-bottom: 24px;
    }
    .cb-blue-header {
        background: linear-gradient(135deg, #1d4ed8 0%, #1e40af 100%);
        color: #ffffff;
        padding: 20px 28px;
        display: flex;
        flex-wrap: wrap;
        justify-content: space-between;
        align-items: center;
        gap: 14px;
    }
    .cb-blue-header h4, .cb-blue-header h5 {
        color: #ffffff;
        margin: 0;
        font-weight: 700;
        letter-spacing: -0.01em;
    }
    .cb-blue-header p {
        color: rgba(255, 255, 255, 0.82);
        margin: 4px 0 0;
        font-size: 13.5px;
    }
    .cb-pill {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 7px 16px;
        border-radius: 999px;
        font-size: 13px;
        font-weight: 600;
    }
    .cb-pill-wait {
        background: #fef3c7;
        color: #92400e;
    }
    .cb-pill-ok {
        background: #dcfce7;
        color: #166534;
    }
    .cb-pill-dot {
        width: 8px;
        height: 8px;
        border-radius: 50%;
        background: currentColor;
        display: inline-block;
    }
    .cb-body {
        padding: 36px 40px;
    }
    .cb-step-list {
        list-style: none;
        padding: 0;
        margin: 0 0 28px 0;
    }
    .cb-step-list li {
        display: flex;
        align-items: flex-start;
        margin-bottom: 18px;
        color: #64748b;
        font-size: 14.5px;
        font-weight: 400;
        line-height: 1.7;
    }
    .cb-step-num {
        width: 26px;
        height: 26px;
        border-radius: 50%;
        background: #1d4ed8;
        color: #ffffff;
        font-size: 12px;
        font-weight: 700;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        flex-shrink: 0;
        margin-top: 2px;
        margin-right: 14px;
    }
    .cb-safe-note {
        background: #f8fafc;
        border: 1px solid #e2e8f0;
        border-radius: 10px;
        padding: 14px 18px;
        color: #64748b;
        font-size: 13.5px;
        line-height: 1.6;
    }
    .cb-action-box {
        background: #f8fafc;
        border: 1px dashed #cbd5e1;
        border-radius: 12px;
        padding: 24px;
    }
    .cb-input, .cb-select {
        height: 44px;
        border-radius: 9px;
        border: 1px solid #cbd5e1;
        padding: 8px 14px;
        font-size: 14px;
        color: #334155;
        background: #ffffff;
    }
    .cb-input:focus, .cb-select:focus {
        border-color: #1d4ed8;
        box-shadow: 0 0 0 3px rgba(29, 78, 216, 0.12);
    }
    .cb-btn {
        height: 42px;
        padding: 0 20px;
        border-radius: 9px;
        font-size: 14px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
    }
    .cb-btn-sm {
        height: 36px;
        padding: 0 14px;
        border-radius: 8px;
        font-size: 13px;
        font-weight: 600;
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .cb-label {
        font-size: 13.5px;
        font-weight: 600;
        color: #475569;
        margin-bottom: 6px;
    }
    .cb-table th {
        background: #f8fafc;
        color: #64748b;
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.04em;
        padding: 14px 20px;
        border-bottom: 1px solid #e2e8f0;
    }
    .cb-table td {
        padding: 15px 20px;
        color: #475569;
        font-size: 14px;
        vertical-align: middle;
        border-bottom: 1px solid #f1f5f9;
    }
</style>

<div class="container-fluid py-4 px-3 px-md-4 cb-wrap">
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

    {{-- Main Google Drive Connection Panel (Matching Clean Blue Header Design) --}}
    <div class="cb-panel">
        <div class="cb-blue-header">
            <div>
                <h4><i class="fab fa-google-drive me-2"></i> Google Drive Cloud Backup &amp; Offline Restore</h4>
                <p>Automatic Encrypted Backups &amp; 1-Click Data Recovery Across Any PC</p>
            </div>
            <div class="d-flex align-items-center gap-3">
                @if($connection)
                    <span class="cb-pill cb-pill-ok">
                        <span class="cb-pill-dot"></span> Connected ({{ $connection->google_email }})
                    </span>
                @else
                    <span class="cb-pill cb-pill-wait">
                        <span class="cb-pill-dot"></span> Waiting for Google Connect
                    </span>
                @endif
                <a href="{{ route('settings.index') }}" class="btn btn-light cb-btn-sm text-primary">
                    <i class="fas fa-arrow-left"></i> Back
                </a>
            </div>
        </div>

        <div class="cb-body">
            <div class="row g-4 align-items-center">
                <div class="col-lg-6">
                    <h5 class="fw-bold text-dark mb-3">
                        <i class="fas fa-cloud text-primary me-2"></i> Connect Google Drive:
                    </h5>
                    <ul class="cb-step-list">
                        <li>
                            <span class="cb-step-num">1</span>
                            <span>Apna <strong>Gmail address</strong> daalein ya seedha <strong>Connect Google Drive</strong> button dabayein.</span>
                        </li>
                        <li>
                            <span class="cb-step-num">2</span>
                            <span>Google screen par apni Gmail select karke <strong>Allow</strong> par click karein.</span>
                        </li>
                        <li>
                            <span class="cb-step-num">3</span>
                            <span>Software automatically aapke Drive mein <code>ERP Backups/</code> folder bana kar data save rakhega.</span>
                        </li>
                        <li>
                            <span class="cb-step-num">4</span>
                            <span>Offline ya naye laptop par jab bhi wohi email login karein ge, <strong>1-click Restore</strong> se saara data wapis aa jayega.</span>
                        </li>
                    </ul>

                    <div class="cb-safe-note">
                        <i class="fas fa-shield-alt text-primary me-1"></i>
                        <strong>Safe &amp; Private:</strong> Software sirf apne banaye hue <code>ERP Backups/</code> folder ko access karta hai — aapke personal emails ya Drive files bilkul private rehte hain.
                    </div>
                </div>

                <div class="col-lg-6">
                    <div class="cb-action-box">
                        @if(!$driveConfigured)
                            <div class="alert alert-info py-2 px-3 mb-3 small">
                                <strong>Setup Required:</strong> Add <code>GOOGLE_CLIENT_ID</code> &amp; <code>GOOGLE_CLIENT_SECRET</code> in <code>.env</code> for Drive sync. Local backups work 100% offline.
                            </div>
                        @endif

                        @if($connection)
                            <div class="mb-3">
                                <div class="text-muted small">Connected Account</div>
                                <div class="fs-6 fw-bold text-dark">{{ $connection->google_email }}</div>
                                <div class="text-muted small">
                                    Last Synced: {{ $connection->last_synced_at ? $connection->last_synced_at->format('d-M-Y h:i A') : 'Not yet synced' }}
                                </div>
                            </div>
                            <div class="d-flex flex-wrap gap-2 mb-3">
                                <a href="{{ route('settings.cloud_backup.connect') }}" class="btn btn-outline-primary cb-btn-sm">
                                    <i class="fas fa-exchange-alt"></i> Switch Email
                                </a>
                                <form action="{{ route('settings.cloud_backup.disconnect') }}" method="POST" onsubmit="return confirm('Disconnect Google Drive? Local backups remain safe.');">
                                    @csrf
                                    <button type="submit" class="btn btn-outline-danger cb-btn-sm">
                                        <i class="fas fa-unlink"></i> Disconnect
                                    </button>
                                </form>
                            </div>
                        @else
                            <form action="{{ route('settings.cloud_backup.connect') }}" method="GET" class="mb-3">
                                <label class="cb-label">Gmail Address (Optional)</label>
                                <input type="email" name="email" class="form-control cb-input mb-3" placeholder="e.g. yourshop@gmail.com">
                                <button type="submit" class="btn btn-primary cb-btn w-100 {{ !$driveConfigured ? 'disabled' : '' }}">
                                    <i class="fab fa-google"></i> Connect Google Drive
                                </button>
                            </form>
                        @endif

                        <hr class="my-3">
                        <div class="d-flex flex-wrap gap-2">
                            <form action="{{ route('settings.cloud_backup.run') }}" method="POST" class="flex-grow-1">
                                @csrf
                                <button type="submit" class="btn btn-success cb-btn w-100">
                                    <i class="fas fa-cloud-upload-alt"></i> Backup Now
                                </button>
                            </form>
                            <form action="{{ route('settings.cloud_backup.sync') }}" method="POST" class="flex-grow-1">
                                @csrf
                                <button type="submit" class="btn btn-outline-primary cb-btn w-100 bg-white">
                                    <i class="fas fa-sync"></i> Sync Pending
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Auto-Backup & Security Settings --}}
    <div class="cb-panel">
        <div class="cb-blue-header" style="padding: 16px 28px;">
            <div>
                <h5><i class="fas fa-sliders-h me-2"></i> Auto-Backup &amp; Security Settings</h5>
            </div>
        </div>
        <div class="cb-body">
            <form action="{{ route('settings.cloud_backup.settings') }}" method="POST">
                @csrf
                <div class="row g-3 align-items-end">
                    <div class="col-md-3">
                        <label class="cb-label">Backup Frequency</label>
                        <select name="backup_frequency" class="form-select cb-select">
                            <option value="daily" {{ ($connection->backup_frequency ?? 'daily') === 'daily' ? 'selected' : '' }}>Daily (11:30 PM)</option>
                            <option value="hourly" {{ ($connection->backup_frequency ?? '') === 'hourly' ? 'selected' : '' }}>Hourly</option>
                            <option value="on_day_close" {{ ($connection->backup_frequency ?? '') === 'on_day_close' ? 'selected' : '' }}>On Day Close</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <label class="cb-label">Local Days</label>
                        <input type="number" name="retention_local_days" class="form-control cb-input" value="{{ $connection->retention_local_days ?? 7 }}" min="1" max="90">
                    </div>
                    <div class="col-md-2">
                        <label class="cb-label">Drive Copies</label>
                        <input type="number" name="retention_drive_count" class="form-control cb-input" value="{{ $connection->retention_drive_count ?? 30 }}" min="1" max="365">
                    </div>
                    <div class="col-md-3">
                        <label class="cb-label">Encryption PIN (Optional)</label>
                        <input type="password" name="backup_pin" class="form-control cb-input" placeholder="4-32 chars (leave blank)">
                    </div>
                    <div class="col-md-2">
                        <button type="submit" class="btn btn-primary cb-btn w-100" {{ !$connection ? 'disabled' : '' }}>
                            <i class="fas fa-save"></i> Save
                        </button>
                    </div>
                </div>
                <div class="d-flex flex-wrap gap-4 mt-3 pt-2">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" id="autoBackupEnabled" name="auto_backup_enabled" value="1" {{ ($connection->auto_backup_enabled ?? true) ? 'checked' : '' }}>
                        <label class="form-check-label text-muted" for="autoBackupEnabled">Enable Automated Scheduled Backups</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="includeUploads" name="include_uploads" value="1" {{ ($connection->include_uploads ?? false) ? 'checked' : '' }}>
                        <label class="form-check-label text-muted" for="includeUploads">Include Images (<code>public/uploads</code>)</label>
                    </div>
                </div>
            </form>
        </div>
    </div>

    {{-- Google Drive Remote Backups --}}
    @if(!empty($remoteBackups))
    <div class="cb-panel">
        <div class="cb-blue-header" style="padding: 16px 28px;">
            <div>
                <h5><i class="fab fa-google-drive me-2"></i> Backups Stored on Your Google Drive</h5>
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
                        <td>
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
                                <button type="submit" class="btn btn-warning cb-btn-sm">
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

    {{-- Local & Sync History --}}
    <div class="cb-panel">
        <div class="cb-blue-header" style="padding: 16px 28px;">
            <div>
                <h5><i class="fas fa-hdd me-2"></i> Local &amp; Sync History</h5>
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
                        <td><code>{{ $log->file_name }}</code></td>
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
                                    <a href="{{ route('settings.cloud_backup.download', $log->id) }}" class="btn btn-outline-secondary cb-btn-sm">
                                        <i class="fas fa-download"></i> Download
                                    </a>
                                    <form action="{{ route('settings.cloud_backup.restore_local', $log->id) }}" method="POST" class="d-inline" onsubmit="return confirm('Restore this local backup? A safety snapshot will be created first.');">
                                        @csrf
                                        <button type="submit" class="btn btn-outline-warning cb-btn-sm">
                                            <i class="fas fa-undo"></i> Restore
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
