<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceUserTemplate extends Model
{
    protected $table = 'device_user_templates';

    protected $fillable = [
        'employee_id',
        'vendor',
        'credential_type',
        'finger_id',
        'template',
        'template_format',
        'template_hash',
        'source_device_id',
        'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'finger_id' => 'integer',
            'captured_at' => 'datetime',
        ];
    }
}
