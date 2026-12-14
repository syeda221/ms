<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BackupLog extends Model
{
    protected $guarded = [];

    public function connection()
    {
        return $this->belongsTo(CloudBackupConnection::class, 'connection_id');
    }
}
