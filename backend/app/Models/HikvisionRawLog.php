<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HikvisionRawLog extends Model
{
    protected $table = 'hikvision_raw_logs';

    protected $fillable = [
        'endpoint',
        'http_method',
        'device_id',
        'ip',
        'headers',
        'payload',
        'payload_encrypted',
        'payload_size',
        'response_status',
        'processed_at',
        'body_purged_at',
    ];

    protected function casts(): array
    {
        return [
            'headers' => 'array',
            'payload_encrypted' => 'boolean',
            'payload_size' => 'integer',
            'response_status' => 'integer',
            'processed_at' => 'datetime',
            'body_purged_at' => 'datetime',
        ];
    }
}
