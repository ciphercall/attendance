<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ZktecoDeviceStatus extends Model
{
    protected $table = 'zkteco_device_statuses';

    protected $fillable = [
        'status_hash',
        'raw_log_id',
        'device_sn',
        'status_time',
        'sensor',
        'relay',
        'alarm',
        'door',
        'source',
        'payload',
        'recorded_at',
    ];

    protected $casts = [
        'status_time' => 'datetime',
        'recorded_at' => 'datetime',
        'payload' => 'array',
    ];

    public function rawLog()
    {
        return $this->belongsTo(ZktecoRawLog::class, 'raw_log_id');
    }
}