<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CloudBackupConnection extends Model
{
    protected $guarded = [];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'last_synced_at' => 'datetime',
        'auto_backup_enabled' => 'boolean',
        'include_uploads' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function logs()
    {
        return $this->hasMany(BackupLog::class, 'connection_id');
    }
}
