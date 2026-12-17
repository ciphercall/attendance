<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ZktecoAccessEvent extends Model
{
    protected $fillable = [
        'event_hash',
        'raw_log_id',
        'device_sn',
        'employee_id',
        'pin',
        'event_time',
        'event_code',
        'event_label',
        'event_category',
        'door_number',
        'in_out_status',
        'in_out_label',
        'verify_type',
        'verify_label',
        'event_index',
        'mask_detected',
        'mask_flag',
        'temperature',
        'source',
        'payload',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'event_time' => 'datetime',
            'recorded_at' => 'datetime',
            'payload' => 'array',
            'mask_detected' => 'boolean',
        ];
    }
}
