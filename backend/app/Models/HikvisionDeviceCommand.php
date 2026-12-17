<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HikvisionDeviceCommand extends Model
{
    protected $table = 'hikvision_device_commands';

    protected $fillable = [
        'device_id',
        'employee_no',
        'command_type',
        'uuid',
        'url',
        'data_format',
        'command_data',
        'status',
        'attempts',
        'available_at',
        'sent_at',
        'acked_at',
        'result_status',
        'result_code',
        'result_message',
        'result_data',
        'error',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'sent_at' => 'datetime',
            'acked_at' => 'datetime',
            'result_status' => 'integer',
        ];
    }
}
