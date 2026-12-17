<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HikvisionAccessEvent extends Model
{
    protected $table = 'hikvision_access_events';

    protected $fillable = [
        'raw_log_id',
        'event_hash',
        'device_id',
        'employee_no',
        'employee_id',
        'mapping_source',
        'skip_reason',
        'event_time',
        'major_type',
        'minor_type',
        'event_label',
        'event_category',
        'door_no',
        'card_no',
        'verify_mode',
        'in_out_status',
        'serial_no',
        'payload',
        'recorded_at',
    ];

    protected function casts(): array
    {
        return [
            'event_time' => 'datetime',
            'recorded_at' => 'datetime',
            'major_type' => 'integer',
            'minor_type' => 'integer',
            'door_no' => 'integer',
            'in_out_status' => 'integer',
            'serial_no' => 'integer',
            'payload' => 'array',
        ];
    }
}
